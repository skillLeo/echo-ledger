<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Storage\RecordingFiles;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * "Teach Madad" (docs/MADAD_API.md, MM-15): the calls, voice notes, documents and pasted texts of one file, each with
 * whether it was read, and pasted text as one more of them.
 *
 * Pasted text is what somebody wrote, often the other side. It is kept as a document of the file and never as the person's
 * instructions, so it makes no rule, no deal and nothing the AI is told to do; what is read in it later says where it is
 * from and is never "agreed" by itself (security demand D-06).
 *
 * @phpstan-type Source array{id: string, name: string, kind: string, pages: int|null, messages: int|null, at: string|null, ms: int|null, state: string|null}
 */
final readonly class Teach
{
    /** What a person sees of the reading. */
    private const SEEN = ['read' => 'read', 'skipped' => 'read', 'waiting' => 'reading', 'reading' => 'reading', 'failed' => 'unread'];

    /** Letters of the first line that name a pasted text without a name of its own. */
    private const NAME_LETTERS = 60;

    /** The end of a text file's name. Only these: "Dear Mr. Smith" and "Offer v1.2" have a dot too and are no file. */
    private const TEXT_FILE = '/\.(txt|text|md|markdown)$/i';

    private function __construct(private Client $file) {}

    /** The sources of [$file], for its own person only: the caller has checked who asks. */
    public static function of(Client $file): self
    {
        return new self($file);
    }

    /** @return array{sources: list<Source>, total: int} the newest first, and how many there are in all */
    public function sources(): array
    {
        $most = (int) config('madad.MM-15.sources');
        $states = $this->states();
        $calls = $this->calls()->latest('started_at')->latest('id')->limit($most)
            ->with('finalTranscript:id,capture_session_id,status,error_code')->get();
        $files = $this->files()->latest('created_at')->latest('id')->limit($most)
            ->get(['id', 'name', 'mime', 'status', 'pages', 'created_at']);

        return [
            'sources' => array_values(collect([
                ...$calls->map(fn (CaptureSession $call): array => [$call->started_at, self::call($call, array_diff_key($states['transcripts'], array_flip($states['closed'])))]),
                ...$files->map(fn (ClientFile $file): array => [$file->created_at, self::document($file, $states['files'][$file->id] ?? null)]),
            ])->sortByDesc(static fn (array $one): Carbon => $one[0])->take($most)->map(static fn (array $one): array => $one[1])->all()),
            'total' => $this->calls()->count() + $this->files()->count(),
        ];
    }

    /**
     * Keeps [$text] as a source of the file. The same text again within some minutes is the source it made before: its
     * answer was lost, or the button was pressed twice.
     *
     * @return array{source: Source, new: bool}
     */
    public function addText(string $text, ?string $name): array
    {
        $text = self::clean($text);
        // Keyed: what somebody pasted cannot be guessed from the cache.
        $key = 'madad-teach:'.$this->file->id.':'.hash_hmac('sha256', $text, (string) config('app.key'));

        $saving = Cache::lock($key.':lock', 30);
        try {
            $saving->block(10);
        } catch (LockTimeoutException) {
            throw new ApiError(409, 'busy', 'This text is being saved. Try again in a moment.');
        }
        try {
            $made = Cache::get($key);
            $before = is_string($made) ? $this->files()->find($made) : null;
            $file = $before ?? $this->store($text, self::named($name, $text));
            Cache::put($key, $file->id, now()->addMinutes((int) config('madad.MM-15.same_minutes')));

            return ['source' => self::document($file, $before === null ? null : ($this->states()['files'][$file->id] ?? null)), 'new' => $before === null];
        } finally {
            $saving->release();
        }
    }

    /** The words of [$text]: one kind of line end, no control characters. Joiners stay, Urdu and Persian are written with them. */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text)));
    }

    private function store(string $text, string $name): ClientFile
    {
        $plain = RecordingFiles::tempPath('pasted');
        try {
            file_put_contents($plain, $text);

            return app(ClientWorkspace::class)->storeFile($this->file, $plain, $name, 'text/plain', strlen($text), (int) $this->file->user_id)->refresh();
        } finally {
            @unlink($plain);
        }
    }

    /** What the person called it, or its first line. Without the end of a file's name: by that a list knows it was pasted. */
    private static function named(?string $name, string $text): string
    {
        $bare = static fn (string $one): string => trim((string) preg_replace(self::TEXT_FILE, '', trim($one)));
        $name = $bare((string) $name);

        return $name !== '' ? $name : ($bare(Str::limit(trim(Str::before($text, "\n")), self::NAME_LETTERS, '…')) ?: '…');
    }

    /** @return array{transcripts: array<string, string>, files: array<string, string>, closed: list<string>} how far each source is read */
    private function states(): array
    {
        return ProjectFacts::of($this->file->id, (int) $this->file->workspace_id, (int) $this->file->user_id)->sourceStates();
    }

    /** @return Builder<CaptureSession> the calls and voice notes of the file that are over */
    private function calls(): Builder
    {
        return CaptureSession::query()->where($this->own())
            ->where(static fn (Builder $over) => $over->where('status', '!=', SessionStatus::Recording)->orWhereNotNull('ended_at'));
    }

    /** @return Builder<ClientFile> its documents; the person's instructions have no file and are no source */
    private function files(): Builder
    {
        return ClientFile::query()->where($this->own())->whereNotNull('path');
    }

    /** @return array{client_id: string, workspace_id: int, user_id: int} */
    private function own(): array
    {
        return ['client_id' => $this->file->id, 'workspace_id' => (int) $this->file->workspace_id, 'user_id' => (int) $this->file->user_id];
    }

    /**
     * @param  array<string, string>  $read  how far the reading of each transcript is, without one whose language is not open: nobody has begun to read it
     * @return Source
     */
    private static function call(CaptureSession $call, array $read): array
    {
        $words = $call->finalTranscript;

        return [
            'id' => $call->id,
            'name' => $call->displayTitle(),
            'kind' => $call->source_app === SourceApp::VoiceNote ? 'voice_note' : 'call',
            'pages' => null,
            'messages' => null,
            'at' => $call->started_at->toIso8601String(),
            'ms' => $call->duration_ms,
            'state' => match (true) {
                $words?->status === TranscriptStatus::Completed => self::SEEN[$read[$words->id] ?? ''] ?? null,
                $words?->status === TranscriptStatus::Failed, in_array($call->status, [SessionStatus::Failed, SessionStatus::AudioOnly], true) => 'unread',
                $words === null && $call->status === SessionStatus::Completed => 'unread',
                default => 'reading',
            },
        ];
    }

    /** @return Source */
    private static function document(ClientFile $file, ?string $read): array
    {
        return [
            'id' => $file->id,
            'name' => $file->name,
            'kind' => $file->mime === 'text/plain' && preg_match(self::TEXT_FILE, $file->name) !== 1 ? 'text' : 'document',
            'pages' => $file->pages,
            'messages' => null,
            'at' => $file->created_at->toIso8601String(),
            'ms' => null,
            'state' => match (true) {
                $file->status === 'extracting' => 'reading',
                $file->status !== 'ready' => 'unread',
                default => self::SEEN[$read ?? ''] ?? null,
            },
        ];
    }
}

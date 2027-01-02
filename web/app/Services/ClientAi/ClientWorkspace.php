<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Http\Resources\TranscriptResource;
use App\Jobs\ExtractClientFileJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\MakeSuggestedFixesJob;
use App\Jobs\RefreshClientBriefJob;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\Scopes\OwnerScope;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\ConsoleUploads;
use App\Services\CredentialVault;
use App\Services\Deletions\DeletedKinds;
use App\Services\Documents\DocumentText;
use App\Services\Documents\PopplerTool;
use App\Services\Documents\SheetText;
use App\Services\Madad\KeyFacts\NoteCheck;
use App\Services\NumberChecks;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageAccount;
use App\Services\TranscriptEditor;
use App\Services\Usage\AiOff;
use App\Services\Usage\AiPause;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use App\Services\Usage\Deadline;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use App\Services\Views\SaidNumbers;
use App\Services\Views\SureWords;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageChoice;
use App\Stt\SttManager;
use App\Support\LikelyTokens;
use App\Support\NotRead;
use App\Support\PictureMetadata;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Client workspaces (v1.4, P4): files and instructions, the one-page brief, notes after every call, the living memory,
 * Ask, and the "Copy for AI" bundle. Each Claude request is logged per client and checked against the workspace's
 * monthly AI budget ($5 unless changed).
 */
final class ClientWorkspace
{
    public const DEFAULT_BUDGET_USD = 5.0;

    /** Behind a line of the notes, the memory and the brief that somebody has to check. */
    private const VERIFY = '(verify)';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Files the brief and Ask can read; the pictures are photos of a paper. */
    public const FILE_TYPES = [
        'application/pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        self::XLSX => 'xlsx',
        'text/plain' => 'txt',
        'text/markdown' => 'md',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Extensions also taken for a type. */
    private const MORE_EXTENSIONS = ['markdown' => 'text/markdown', 'jpeg' => 'image/jpeg'];

    private const SHEET_BROKEN = 'This Excel file could not be opened.';

    private const SHEET_TOO_LARGE = 'This Excel file is too large to read.';

    /** Why an Excel file is not read, by SheetText's state; any other state says SHEET_BROKEN. */
    private const SHEET_SAYS = [
        SheetText::OLD => 'This is an old Excel file. Save it as .xlsx and add it again.',
        PopplerTool::PASSWORD => 'This Excel file has a password. Save it without one and add it again.',
        SheetText::TOO_LARGE => self::SHEET_TOO_LARGE,
        PopplerTool::TOO_SLOW => self::SHEET_TOO_LARGE,
    ];

    /** The most letters of an Excel file that are kept as its text: about 300 full pages. */
    private const SHEET_LETTERS = 1_000_000;

    /** A sound or film file dropped on a project's documents. */
    public const A_RECORDING = 'This is a recording. Import it as a recording and pick this project: what is said in it is written down there.';

    /** A photo as an iPhone keeps it. Nothing here opens it, so the person is told what to do. */
    public const A_HEIC_PHOTO = "This photo is in Apple's HEIC format. Save it as JPEG or PNG and add it again.";

    public const MAX_FILE_BYTES = 20 * 1024 * 1024;

    /** The most a Word file's body (`word/document.xml`) may unpack to: a small file can otherwise unpack into gigabytes. */
    public const MAX_WORD_BODY_BYTES = DocumentText::MAX_WORD_BODY_BYTES;

    public const WORD_TOO_LARGE = DocumentText::WORD_TOO_LARGE;

    /** A file's `error` when its stored original cannot be read. */
    public const UNREADABLE = 'The file could not be read.';

    /** An upload whose first bytes are not the type its name or its declared type says. */
    public const NOT_WHAT_IT_SAYS = 'This file is not what its name says.';

    /**
     * `409 ai_unavailable`: no AI key on the server. Plain words for whoever reads it in an app (since v1.8.1, D-129);
     * the person who runs the server finds the key on API Credentials.
     */
    public const NOT_SET_UP = 'AI is not set up yet. Try again later.';

    /** How many passages one question carries (about 8 000 tokens). */
    private const PASSAGES = 12;

    /** A recording longer than one reading is read in at most so many parts (about 15 hours), */
    private const MOST_PARTS = 8;

    /** and only while the time lasts. An app waits a minute for an answer: all of an Ask has so many seconds, */
    private const ASK_SECONDS = 50.0;

    /** the reading of a recording so many of them, so that an answer can still be made, */
    private const READING_SECONDS = 28.0;

    /** and a part is begun only when it has so many left. */
    private const PART_SECONDS = 5.0;

    /** How many lines of a project's memory one question carries. */
    private const MEMORY_LINES = 200;

    /** What a project AI request's instructions and answer form take at most, in tokens. */
    private const PROMPT_TOKENS = 3000;

    /** Since 2.0.0-o: how many of a person's latest transcribed recordings Ask across all recordings reads. */
    public const ASK_ALL_RECORDINGS = 100;

    public function __construct(
        private readonly ClientAi $ai,
        private readonly CredentialVault $vault,
        private readonly SettingsRepository $settings,
    ) {}

    // ---- Budget and usage ----------------------------------------------------------------------------------------

    public function configured(): bool
    {
        $key = $this->vault->get('anthropic', 'api_key');

        return is_string($key) && $key !== '';
    }

    /**
     * This month's client AI spend and limit of a workspace: its plan's AI credits (since v1.5), else the server's
     * `client_ai.monthly_usd` (a plan with no credits set, like Personal, keeps the server's limit on what it costs).
     *
     * @return array{spent_usd: float, budget_usd: float}
     */
    public function budget(int $workspaceId): array
    {
        $limit = app(PlanLimits::class)->aiCredits($workspaceId) ?? $this->settings->get('client_ai.monthly_usd', self::DEFAULT_BUDGET_USD);
        $spent = UsageLedgerEntry::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)
            ->where('provider', 'claude')->where('use_case', 'like', 'client_%')
            ->where('occurred_at', '>=', Carbon::now($this->settings->displayTimezone())->startOfMonth()->utc())
            ->sum('cost_usd');

        return ['spent_usd' => round((float) $spent, 4), 'budget_usd' => is_numeric($limit) ? (float) $limit : self::DEFAULT_BUDGET_USD];
    }

    /**
     * Client notes, the brief, memory and Ask (since v1.5 the plan's `ai_notes`, `403 feature_not_in_plan`), then what
     * every Claude request needs. Suggested fixes and reading a PDF are no part of the feature: the plan never switches
     * those off.
     */
    public function assertCanWriteNotes(int $workspaceId): void
    {
        app(PlanLimits::class)->assertFeature($workspaceId, 'ai_notes');
        $this->assertCanSpend($workspaceId);
    }

    /**
     * Refuses a Claude request a workspace cannot have now: no key, or the month's budget used up.
     *
     * @param  bool  $isUnderWay  a further step of a question that was let in and partly paid: the month's money no longer
     *                            stops it, or the person would have paid for no answer. A switch that is off does.
     */
    public function assertCanSpend(int $workspaceId, bool $isUnderWay = false): void
    {
        if (! $this->configured()) {
            throw new ApiError(409, 'ai_unavailable', self::NOT_SET_UP);
        }
        // Since 2.0.0-bv: the admin's off switch (AiOff), `403 turned_off`.
        AiOff::refuse(AiOff::PROJECT_AI);
        // Since launch (2.3): nothing new while the month's AI spend is at its stop (AiPause).
        if (! $isUnderWay && AiPause::on()) {
            throw new ApiError(403, 'ai_budget_reached', __(AiPause::AI));
        }
        AiRest::refuse(AiRest::AI);
        if ($isUnderWay) {
            return;
        }
        $budget = $this->budget($workspaceId);
        if ($budget['spent_usd'] >= $budget['budget_usd']) {
            throw new ApiError(403, 'ai_budget_reached', app(PlanLimits::class)->aiCredits($workspaceId) !== null
                ? "This month's AI credits (:amount) are used up. They come back next month, or with a bigger plan."
                : "This month's AI budget (:amount) is used up. Raise it in Settings → AI.",
                values: ['amount' => sprintf('$%.2f', $budget['budget_usd'])]);
        }
    }

    /**
     * What a project's Claude request is paid by: its maker, its workspace and itself, with the recording [$sessionId]
     * when it is about one.
     *
     * @return array{user: int, workspace: int, client: ?string, session: ?string}
     */
    private static function payer(Client $client, ?string $sessionId = null): array
    {
        return ['user' => (int) $client->user_id, 'workspace' => (int) $client->workspace_id, 'client' => (string) $client->id, 'session' => $sessionId];
    }

    /**
     * One Claude request of [$purpose] for [$payer] (since launch, 2.3): its worst case [$worst] goes in the usage ledger
     * before it is sent, under the workspace's lock and after the budget check, so requests at the same moment each
     * count the others' and only the last one let in can pass the month's budget. The row then takes what the answer
     * used, an answer that cannot be used included; a try lost after it was sent (it may have been billed) stays at its
     * worst case, as its only row; one the provider never worked on goes.
     *
     * @template T of array<string, mixed>
     *
     * @param  array{user: int, workspace: int, client: ?string, session: ?string}  $payer
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $worst
     * @param  Closure(): T  $call
     * @param  (Closure(): void)|null  $may  throws when another limit is reached; asked before it is booked, in the same transaction
     * @param  bool  $isUnderWay  a further step of a question that was let in (assertCanSpend)
     * @return T
     */
    public function spend(array $payer, string $purpose, array $worst, Closure $call, ?Closure $may = null, bool $isUnderWay = false): array
    {
        $row = DB::transaction(function () use ($payer, $purpose, $worst, $may, $isUnderWay): UsageLedgerEntry {
            // One request of a workspace at a time is checked and booked.
            Workspace::query()->whereKey($payer['workspace'])->lockForUpdate()->first();
            $this->assertCanSpend($payer['workspace'], $isUnderWay);
            $may === null ?: $may();

            return $this->charge($payer, $purpose, $worst);
        });
        try {
            $result = PaidCall::booked($call);
        } catch (Throwable $e) {
            if ($e instanceof UnusableAnswer) {
                $this->settle($row, $e->usage);
            } elseif (PaidCall::lostOnTheWay($e)) {
                $this->settle($row, $worst);
            } else {
                $row->delete();
            }

            throw $e;
        }
        $this->settle($row, $result);

        return $result;
    }

    /** What a request sends, as one text, to size its worst case. */
    private static function material(mixed ...$parts): string
    {
        return (string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The most a request may use: about a token for every two characters of what it sends ([$material]) plus its
     * instructions, [$pages] of PDF at most 3 000 tokens each (a page's text and its picture), never more than the
     * model reads in one request (a longer one is refused unread), and [$output]. [$likely]: what a recording is likely to
     * have, when that is known and more (LikelyTokens).
     *
     * @return array{input_tokens: int, output_tokens: int, model: string}
     */
    private static function worst(string $material, int $output, int $pages = 0, string $model = ClaudeClientAi::MODEL, float $likely = 0.0): array
    {
        $input = (int) min(ClaudeClientAi::MAX_INPUT, max(ceil(mb_strlen($material) / 2), ceil($likely * 1.1)) + 3000 * $pages + self::PROMPT_TOKENS);

        return ['input_tokens' => $input, 'output_tokens' => $output, 'model' => $model];
    }

    /** About how many pages a PDF has: its page objects, or one for every 100 KB when they are packed out of sight; 1 to 600. */
    private static function pdfPages(string $pdf): int
    {
        return max(1, min(ClaudeClientAi::MAX_PDF_PAGES, max(preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf), (int) ceil(strlen($pdf) / 100_000))));
    }

    /**
     * One Claude request in the usage ledger, counted against the workspace's AI budget (`client_*`): a project's, or
     * since 2.0.0-o a person's Ask about a recording or across their recordings (no project, or the recording's).
     *
     * @param  array{user: int, workspace: int, client: ?string, session: ?string}  $payer
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $usage
     */
    private function charge(array $payer, string $purpose, array $usage): UsageLedgerEntry
    {
        // Booked without its notices: the limit notices read the row once it holds what the answer used (settle()).
        return UsageLedgerEntry::withoutEvents(fn (): UsageLedgerEntry => UsageLedgerEntry::query()->create([
            'user_id' => $payer['user'],
            'workspace_id' => $payer['workspace'],
            'capture_session_id' => $payer['session'],
            'client_id' => $payer['client'],
            'report_id' => 'client-ai/'.Str::ulid(),
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => 'client_'.$purpose,
            'provider' => 'claude',
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'unit_price_usd' => 0,
            'billable' => true,
            'occurred_at' => now(),
        ] + self::priced($usage)));
    }

    /**
     * A booked request takes what its answer used ([$usage]: its tokens and model).
     *
     * @param  array<string, mixed>  $usage
     */
    private function settle(UsageLedgerEntry $row, array $usage): void
    {
        $model = is_string($usage['model'] ?? null) && $usage['model'] !== '' ? $usage['model'] : (string) $row->model;
        $row->forceFill(self::priced(['input_tokens' => (int) ($usage['input_tokens'] ?? 0), 'output_tokens' => (int) ($usage['output_tokens'] ?? 0), 'model' => $model]))->save();
        // Now it is told as every new row is (the limit notices in Activity, the Call Assistant alerts).
        UsageLedgerEntry::getEventDispatcher()?->dispatch('eloquent.created: '.UsageLedgerEntry::class, $row);
    }

    /**
     * @param  array{input_tokens: int, output_tokens: int, model: string}  $usage
     * @return array{model: string, input_tokens: int, output_tokens: int, cost_usd: float}
     */
    private static function priced(array $usage): array
    {
        [$in, $out] = ClaudeClientAi::price($usage['model'], $usage['input_tokens']);

        return [
            'model' => mb_substr($usage['model'], 0, 64),
            'input_tokens' => $usage['input_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'cost_usd' => round(($usage['input_tokens'] * $in + $usage['output_tokens'] * $out) / 1_000_000, 6),
        ];
    }

    /** This month's spend on one client. */
    public function clientSpend(Client $client): float
    {
        return round((float) UsageLedgerEntry::query()->withoutGlobalScopes()->where('client_id', $client->id)
            ->where('occurred_at', '>=', Carbon::now($this->settings->displayTimezone())->startOfMonth()->utc())->sum('cost_usd'), 4);
    }

    // ---- Call notes and memory -----------------------------------------------------------------------------------

    /**
     * After a final transcript is ready: queues the notes of a recording filed under a client with AI notes on.
     * Never throws (the transcript must not fail because of its notes).
     */
    public function afterTranscript(Transcript $transcript): void
    {
        try {
            if ($transcript->kind !== TranscriptKind::Final || $transcript->status !== TranscriptStatus::Completed || ! $this->configured()) {
                return;
            }
            $session = CaptureSession::query()->withoutGlobalScopes()->find($transcript->capture_session_id);
            $client = $session !== null ? $this->projectOf($session) : null;
            if ($session === null || $client === null || ! $client->ai_notes) {
                return;
            }
            // Since v1.5 a plan may leave the notes out, never the suggested fixes that otherwise come with them.
            if (! app(PlanLimits::class)->allows($session->workspace_id, 'ai_notes', $session->user_id)) {
                MakeSuggestedFixesJob::dispatch($session->id);

                return;
            }
            CallNote::query()->withoutGlobalScopes()->updateOrCreate(
                ['capture_session_id' => $session->id],
                ['workspace_id' => $session->workspace_id, 'client_id' => $client->id, 'status' => 'pending', 'error' => null],
            );
            MakeCallNotesJob::dispatch($session->id);
        } catch (Throwable $e) {
            Log::info('Call notes not started', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /**
     * The project a recording is filed under, when it is its maker's own: since v1.5 nobody's notes or memory lines go
     * into another person's project (null for the Inbox too).
     */
    public function projectOf(CaptureSession $session): ?Client
    {
        return $session->client_id === null ? null
            : Client::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->find($session->client_id);
    }

    /**
     * Writes (or rewrites) the notes of one recording, then updates the client's memory and, without files, its brief.
     * Who has just read its project (projectOf) gives it as [$client].
     */
    public function makeNotes(CaptureSession $session, ?string $language = null, ?Client $client = null): CallNote
    {
        $client ??= Client::query()->withoutGlobalScopes()->where('user_id', $session->user_id)->findOrFail($session->client_id);
        $note = CallNote::query()->withoutGlobalScopes()->firstOrNew(['capture_session_id' => $session->id]);
        $note->fill(['workspace_id' => $session->workspace_id, 'client_id' => $client->id, 'language' => $language ?? $note->language ?? 'en']);
        $transcript = $session->finalTranscript()->first();
        $segments = $transcript?->status === TranscriptStatus::Completed ? ($transcript->segments ?? []) : [];
        if ($segments === []) {
            $note->fill(['status' => 'skipped', 'error' => 'The transcript is not ready yet.'])->save();

            return $note;
        }
        try {
            $this->assertCanWriteNotes($session->workspace_id);
        } catch (ApiError $e) {
            $note->fill(['status' => 'skipped', 'error' => $e->getMessage()])->save();

            return $note;
        }
        $lines = [];
        foreach ($segments as $i => $segment) {
            $speaker = (string) ($segment['speaker'] ?? '');
            $lines[] = [
                'i' => $i,
                't' => self::clock((int) ($segment['start_ms'] ?? 0)),
                'speaker' => in_array($speaker, ['Me', 'me', ''], true) ? 'You' : $speaker,
                'text' => (string) ($segment['text'] ?? ''),
            ];
        }
        $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $client->id)->first();
        $sections = $brief?->toApi()['sections'] ?? [];
        try {
            $result = $this->spend(self::payer($client, $session->id), 'notes',
                self::worst(self::material($sections, $lines), ClaudeClientAi::MAX_OUTPUT['notes']),
                fn () => $this->ai->callNotes($client->name, $sections, $lines, $note->language));
        } catch (ApiError $e) {
            // The budget, used up by another request in the meantime.
            $note->fill(['status' => 'skipped', 'error' => $e->getMessage()])->save();

            return $note;
        } catch (Throwable $e) {
            $note->fill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)])->save();

            return $note;
        }
        $names = [$client->name, ...array_values(array_unique(array_column($lines, 'speaker')))];
        $sections = self::cleanNotes($result['sections'], $segments, LanguageChoice::normalize($transcript->language), $note->language, $names);
        $note->fill(['status' => 'ready', 'error' => null, 'model' => $result['model'], 'sections' => $sections])->save();
        $this->remember($note, $session);
        $this->suggestFixes($transcript, $client);
        if ($brief?->edited !== true && ! self::briefFiles($client->id)->exists()) {
            RefreshClientBriefJob::dispatch($client->id);
        }

        return $note;
    }

    /**
     * Keeps only well-formed items whose lines exist, with the moment of their first line. An item with a number, amount,
     * percent, date or time that none of its lines says, or a currency nobody named in the call, is marked "verify" too,
     * with the reason in `check`; the mark of the model is never taken away and the words are never changed.
     *
     * @param  array<string, mixed>  $sections
     * @param  list<array<string, mixed>>  $segments
     * @param  string|null  $call  the call's language (null = Auto)
     * @param  string  $notes  the language the notes are written in
     * @param  list<string>  $names  the speakers and the project, which may have a number in their name
     * @return array<string, list<array<string, mixed>>>
     */
    public static function cleanNotes(array $sections, array $segments, ?string $call = null, string $notes = 'en', array $names = []): array
    {
        $out = [];
        // The words as the engine kept them, without the signs of a word it was not sure of ("[?fifteen] thousand").
        $words = array_map(fn (array $s): string => preg_replace('/\[\?([^\]]*)\]/u', '$1', TranscriptViews::withoutAlternatives((string) ($s['text'] ?? ''))) ?? '', $segments);
        $numbers = new NoteCheck($words, $call, $notes, $names);
        foreach (array_keys(CallNote::SECTIONS) as $key) {
            $items = [];
            foreach (is_array($sections[$key] ?? null) ? $sections[$key] : [] as $item) {
                $text = is_array($item) && is_string($item['text'] ?? null) ? trim($item['text']) : '';
                $lines = array_values(array_filter(
                    array_map('intval', is_array($item['lines'] ?? null) ? $item['lines'] : []),
                    fn (int $i): bool => isset($segments[$i]),
                ));
                // An item that points at no real line is not in the transcript: it is dropped, never shown.
                if ($text === '' || $lines === []) {
                    continue;
                }
                $clean = [
                    'text' => mb_substr($text, 0, 300),
                    'verify' => (bool) ($item['verify'] ?? false),
                    'lines' => array_slice($lines, 0, 10),
                    'at_ms' => (int) ($segments[$lines[0]]['start_ms'] ?? 0),
                ];
                if ($key === 'changes') {
                    $clean['kind'] = in_array($item['kind'] ?? null, ['add', 'remove', 'modify'], true) ? $item['kind'] : 'modify';
                }
                // All its lines and its whole text: a number cut in half at the end would look like a wrong one.
                $check = self::neverCosts(fn (): array => $numbers->doubts($text, $lines));
                if ($check === null) {
                    // Not checked must not look like right.
                    $clean['verify'] = $clean['verify'] || preg_match('/\p{N}/u', $text) !== 0;
                } elseif ($check !== []) {
                    $clean['verify'] = true;
                    $clean['check'] = $check;
                }
                $items[] = $clean;
            }
            $out[$key] = $items;
        }

        return $out;
    }

    /**
     * What [$check] of the notes' numbers says, or null when it breaks: the notes are paid for by then, and stay.
     *
     * @param  Closure(): list<array{kind: string, shown: string, heard: string|null}>  $check
     * @return list<array{kind: string, shown: string, heard: string|null}>|null
     */
    private static function neverCosts(Closure $check): ?array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            Log::warning('The numbers of a call note were not checked', ['error' => $e::class]); // never its words

            return null;
        }
    }

    /**
     * Puts what the notes of one call say into the memory, in the place of what they added before. A line a person pinned or
     * changed stays.
     */
    private function remember(CallNote $note, CaptureSession $session): void
    {
        DB::transaction(function () use ($note, $session): void {
            // Only shared: the new lines point at the workspace, and so does a recording that starts, which must not wait.
            Workspace::query()->whereKey($note->workspace_id)->sharedLock()->value('id');
            // The notes as they stand in their row: another run may have put its own there since these were saved.
            [$sections, $before] = ClientMemoryItem::heldOf($note);
            [$kept, $old] = $before->partition(fn (ClientMemoryItem $line): bool => $line->isKept());
            if ($old->isNotEmpty()) {
                ClientMemoryItem::query()->withoutGlobalScopes()->whereKey($old->modelKeys())->delete();
            }
            $lines = $this->memoryLines($note, $session, $sections);
            ClientMemoryItem::query()->withoutGlobalScopes()->fillAndInsert($kept->isEmpty() ? $lines : self::notKept($lines, $kept, $old));
        }, attempts: 3);
    }

    /**
     * The memory lines of one call: its decisions, changes and open points, dated and citing their moment.
     *
     * @param  array<string, list<array<string, mixed>>>  $sections
     * @return list<array{workspace_id: int, client_id: string, kind: string, text: string, happened_on: string, source_type: string, source_id: string, at_ms: int|null}>
     */
    private function memoryLines(CallNote $note, CaptureSession $session, array $sections): array
    {
        $day = $session->started_at->copy()->setTimezone($this->settings->displayTimezone())->toDateString();
        $kinds = ['decisions' => 'decision', 'changes' => 'change', 'to_confirm' => 'question'];
        $lines = [];
        foreach ($kinds as $section => $kind) {
            foreach ($sections[$section] ?? [] as $item) {
                $prefix = $kind === 'change' ? ['add' => 'Added: ', 'remove' => 'Removed: ', 'modify' => 'Changed: '][$item['kind'] ?? 'modify'] : '';
                $lines[] = [
                    'workspace_id' => $note->workspace_id,
                    'client_id' => $note->client_id,
                    'kind' => $kind,
                    'text' => mb_substr($prefix.$item['text'].(($item['verify'] ?? false) ? ' '.self::VERIFY : ''), 0, 500),
                    'happened_on' => $day,
                    'source_type' => 'call',
                    'source_id' => $session->id,
                    'at_ms' => $item['at_ms'] ?? null,
                ];
            }
        }

        return $lines;
    }

    /**
     * [$lines], the memory lines of a call's notes, without those that say word for word what a line of their kind says that a
     * person pinned or changed ([$kept]). Whatever differs is added, never left out without a sign: a line too many is a small
     * fault, a lost price is not. What now stands at the same moment as a line a person changed gets the mark "(verify)", so
     * they see which of the two to look at; not what stood there before without one ([$old]). The mark of a line that is left
     * out goes to the one that was only pinned.
     *
     * @param  list<array{workspace_id: int, client_id: string, kind: string, text: string, happened_on: string, source_type: string, source_id: string, at_ms: int|null}>  $lines
     * @param  Collection<int, ClientMemoryItem>  $kept
     * @param  Collection<int, ClientMemoryItem>  $old
     * @return list<array{workspace_id: int, client_id: string, kind: string, text: string, happened_on: string, source_type: string, source_id: string, at_ms: int|null}>
     */
    private static function notKept(array $lines, Collection $kept, Collection $old): array
    {
        $out = [];
        foreach ($lines as $new) {
            $says = fn (ClientMemoryItem $line): bool => $line->kind === $new['kind'] && $line->says($new['text'], $new['at_ms']);
            $isMarked = str_contains($new['text'], self::VERIFY);
            $same = $kept->filter($says);
            if ($same->isNotEmpty()) {
                if ($isMarked) {
                    $same->reject(fn (ClientMemoryItem $line): bool => $line->isReworded())->each(fn (ClientMemoryItem $line) => $line->mark());
                }

                continue;
            }
            $isBeside = $kept->contains(fn (ClientMemoryItem $line): bool => $line->kind === $new['kind'] && $line->isReworded() && $line->isAt($new['at_ms']));
            if ($isBeside && ! $isMarked && ! $old->contains(fn (ClientMemoryItem $line): bool => $says($line) && ! $line->isMarked())) {
                $new['text'] .= ' '.self::VERIFY;
            }
            $out[] = $new;
        }

        return $out;
    }

    // ---- Suggested fixes (P5) ---------------------------------------------------------------------------------------

    /**
     * Flags words the engine likely misheard, using the client's vocabulary and brief terms; stored on the transcript
     * as suggestions (nothing changes until a person accepts one). Skipped without vocabulary or budget. Never throws.
     */
    public function suggestFixes(Transcript $transcript, Client $client): void
    {
        $terms = app(SttManager::class)->keytermsFor($client);
        $segments = $transcript->segments ?? [];
        if ($terms === [] || $segments === []) {
            return;
        }
        try {
            $this->assertCanSpend($client->workspace_id);
            $lines = [];
            foreach ($segments as $i => $segment) {
                $lines[] = ['i' => $i, 'text' => (string) ($segment['text'] ?? '')];
            }
            $terms = array_slice($terms, 0, 200);
            $result = $this->spend(self::payer($client, $transcript->capture_session_id), 'fixes',
                self::worst(self::material($terms, $lines), ClaudeClientAi::MAX_OUTPUT['fixes']),
                fn () => $this->ai->suggestFixes($client->name, $terms, $lines));
        } catch (Throwable $e) {
            Log::info('Suggested fixes skipped', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return;
        }
        $fixes = [];
        foreach ($result['fixes'] as $fix) {
            $line = $fix['line'];
            $from = trim($fix['from']);
            $to = trim($fix['to']);
            // Only a fix whose words really are in that line, and that changes something, is kept.
            if (! isset($segments[$line]) || $from === '' || $to === '' || $from === $to || ! str_contains((string) ($segments[$line]['text'] ?? ''), $from)
                || ! TranscriptEditor::isWholeFix($from, $to)) {
                continue;
            }
            $fixes[] = ['line' => $line, 'from' => $from, 'to' => $to, 'reason' => mb_substr(trim($fix['reason']), 0, 120), 'status' => 'open'];
        }
        // Since v1.5 (Phase 1C) the views add their own ("view_check"): those stay, with their ids; this run's earlier
        // fixes still open are put aside for the new ones.
        $transcript->changeMeta(function (array $meta) use ($fixes): array {
            $suggestions = is_array($meta['suggestions'] ?? null) ? $meta['suggestions'] : [];
            foreach ($suggestions as $n => $s) {
                if (is_array($s) && ($s['reason'] ?? null) !== 'view_check' && ($s['status'] ?? 'open') === 'open') {
                    $suggestions[$n]['status'] = 'stale';
                }
            }

            return [...$meta, 'suggestions' => [...$suggestions, ...array_slice($fixes, 0, 10)]];
        });
    }

    /**
     * Accepts (the words are changed in that line, as an edit) or dismisses one suggestion. One that cannot be made, because
     * its words are gone from the line or it was cut, is put aside instead: it is no longer open. Nor is one of a version that
     * the recording does not show any more, or that was deleted meanwhile: each version counts its own.
     */
    public function decideFix(Transcript $transcript, int $id, bool $accept, ?string $author = null): Transcript
    {
        $gone = static fn (): ApiError => new ApiError(404, 'suggestion_not_found', 'That suggestion is no longer open.');

        return DB::transaction(function () use ($transcript, $id, $accept, $author, $gone): ?Transcript {
            $fixed = [];
            $status = null;
            $transcript->changeMeta(function (array $meta, Transcript $now) use ($id, $accept, $gone, &$fixed, &$status): array {
                $newer = TranscriptEditor::replacedBy($now);
                if ($newer !== null) {
                    throw new ApiError(409, 'transcript_replaced', 'That suggestion is no longer open.', ['transcript' => new TranscriptResource($newer)]);
                }
                $fix = $meta['suggestions'][$id] ?? null;
                if (! is_array($fix) || ($fix['status'] ?? 'open') !== 'open') {
                    throw $gone();
                }
                [$line, $from, $to] = [(int) $fix['line'], (string) $fix['from'], (string) $fix['to']];
                $text = (string) (($now->segments ?? [])[$line]['text'] ?? '');
                $pos = mb_strpos($text, $from);
                if ($accept && $pos !== false && TranscriptEditor::isWholeFix($from, $to)) {
                    $fixed = [$line => mb_substr($text, 0, $pos).$to.mb_substr($text, $pos + mb_strlen($from))];
                }
                $status = $accept ? ($fixed === [] ? 'stale' : 'accepted') : 'dismissed';
                $meta['suggestions'][$id]['status'] = $status;

                return $meta;
            });

            return match ($status) {
                'accepted' => app(TranscriptEditor::class)->edit($transcript, $fixed, $author),
                'dismissed' => $transcript,
                default => null,
            };
        }) ?? throw $gone();
    }

    // ---- Brief -----------------------------------------------------------------------------------------------------

    /**
     * Makes the brief from the client's files, or from its call notes when it has none. An edited brief is kept
     * unless [$force] (the person asked for a new one). Then too, what they save while it is being written stays, and so does
     * their text when there is nothing to write a new one from.
     */
    public function refreshBrief(Client $client, bool $force = false): ClientBrief
    {
        $brief = ClientBrief::query()->withoutGlobalScopes()->firstOrNew(['client_id' => $client->id]);
        $brief->workspace_id = $client->workspace_id;
        // Asked for again, and no longer waiting for it: the person has saved their own text since.
        if ($brief->exists && $brief->edited && (! $force || $brief->status !== 'working')) {
            return $brief;
        }
        $files = self::briefFiles($client->id)->where('status', 'ready')->orderBy('created_at')->get();
        $documents = [];
        foreach ($files as $file) {
            $pdf = $file->mime === 'application/pdf' && $file->path !== null ? $this->original($file) : null;
            $documents[] = $pdf !== null ? ['title' => $file->name, 'pdf' => $pdf] : ['title' => $file->name, 'text' => (string) $file->text];
        }
        $notes = $documents === [] ? $this->recentNotesText($client, 15) : [];
        $was = ClientBrief::clean($brief->sections ?? null);
        if ($documents === [] && $notes === []) {
            $brief->fill([...($brief->edited ? [] : ['sections' => ClientBrief::emptySections()]), 'status' => 'ready', 'error' => null])->save();

            return $brief;
        }
        try {
            $this->assertCanWriteNotes($client->workspace_id);
            $pages = array_sum(array_map(fn (array $d): int => isset($d['pdf']) ? self::pdfPages($d['pdf']) : 0, $documents));
            $texts = array_map(fn (array $d): array => array_diff_key($d, ['pdf' => true]), $documents);
            $result = $this->spend(self::payer($client), 'brief', self::worst(self::material($texts, $notes), ClaudeClientAi::MAX_OUTPUT['brief'], $pages),
                fn () => $this->ai->brief($client->name, $documents, $notes));
        } catch (Throwable $e) {
            $brief->fill(['sections' => $brief->sections ?? ClientBrief::emptySections(), 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)])->save();

            return $brief;
        }

        return DB::transaction(static function () use ($client, $was, $notes, $result): ClientBrief {
            $brief = ClientBrief::query()->withoutGlobalScopes()->lockForUpdate()->firstOrNew(['client_id' => $client->id]);
            if ($brief->edited && ClientBrief::clean($brief->sections ?? null) !== $was) {
                $brief->fill(['status' => 'ready', 'error' => null])->save();

                return $brief;
            }
            $brief->fill([
                'workspace_id' => $client->workspace_id,
                'sections' => $notes === [] || ! NumberChecks::on() ? ClientBrief::clean($result['sections']) : self::signed(ClientBrief::clean($result['sections']), $notes),
                'status' => 'ready',
                'error' => null,
                'edited' => false,
                'model' => $result['model'],
                'generated_at' => now(),
            ])->save();

            return $brief;
        });
    }

    /**
     * A brief made from call notes, with "(verify)" behind each line that comes from a line to check (it is nearer to one
     * than to any sure line), or that has a number no sure line of the notes has: the model dropped the sign, or the
     * number is its own.
     *
     * @param  array<string, mixed>  $sections  as ClientBrief::clean() gives them
     * @param  list<string>  $notes  noteText() of each call
     * @return array<string, mixed>
     */
    private static function signed(array $sections, array $notes): array
    {
        $sure = $unsure = [];
        foreach (explode("\n", implode("\n", $notes)) as $line) {
            if (! str_starts_with($line, '- ')) {
                continue;
            }
            if (str_contains($line, self::VERIFY)) {
                $unsure[] = self::wordsOf(str_replace(self::VERIFY, '', $line));
            } else {
                // Without the moment at the end: "[12:30]" is no time anybody named.
                $sure[] = preg_replace('/ \[\d+(?::\d\d)+\]$/', '', $line) ?? $line;
            }
        }
        $sureWords = array_map(self::wordsOf(...), $sure);
        $toCheck = function (string $line) use ($unsure, $sureWords): bool {
            $near = self::nearest($line, $unsure);

            // A line without a number has to be mostly the same words: two lines that only share "the" are strangers.
            return $near > self::nearest($line, $sureWords) && ($near >= 0.5 || preg_match('/\p{N}/u', $line) === 1);
        };
        // Notes are in English or Roman Urdu (read as Urdu, both are), the brief is in English.
        $sign = fn (string $line): string => str_contains($line, self::VERIFY) || (! $toCheck($line) && SureWords::keepsNumbers($line, $sure, 'ur', 'en')) ? $line
            : mb_substr($line, 0, ClientBrief::MAX_LINE - mb_strlen(self::VERIFY) - 1).' '.self::VERIFY;

        return array_map(fn (mixed $section): mixed => is_array($section) ? array_map($sign, $section) : $sign((string) $section), $sections);
    }

    /**
     * How near [$line] is to the nearest of [$others]: the share of the words of both that both have, 0 to 1.
     *
     * @param  list<array<string, int>>  $others  wordsOf() of each
     */
    private static function nearest(string $line, array $others): float
    {
        $words = self::wordsOf($line);

        return max([0.0, ...array_map(fn (array $of): float => count(array_intersect_key($words, $of)) / max(1, count($words + $of)), $others)]);
    }

    /** @return array<string, int> the words of a line, each once */
    private static function wordsOf(string $line): array
    {
        return array_flip(preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($line), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * The files a brief is made from: all but images without words (those from request links, since v1.5, are not read).
     * A project with only such images keeps its brief from the call notes.
     *
     * @return Builder<ClientFile>
     */
    private static function briefFiles(string $clientId): Builder
    {
        return ClientFile::query()->withoutGlobalScopes()->where('client_id', $clientId)
            ->where(static fn (Builder $read) => $read->where('mime', 'not like', 'image/%')->orWhereNotNull('text'));
    }

    /** @return list<string> the latest ready notes of a client as plain text, oldest first */
    private function recentNotesText(Client $client, int $count): array
    {
        $notes = CallNote::query()->withoutGlobalScopes()->ofProjectMaker($client)->where('status', 'ready')
            ->with('captureSession')->latest()->limit($count)->get()->reverse();

        return array_values($notes->map(fn (CallNote $note): string => $this->noteText($note))->all());
    }

    /** One call's notes as plain text (the bundle, the brief from calls). */
    public function noteText(CallNote $note): string
    {
        $session = $note->captureSession;
        $title = ($session?->displayTitle() ?? 'Call').' · '.($session?->started_at->copy()->setTimezone($this->settings->displayTimezone())->format('M j, Y') ?? '');
        $lines = ["### {$title}"];
        foreach ($note->toApi()['sections'] as $section) {
            $lines[] = $section['heading'].':';
            foreach ($section['items'] as $item) {
                $lines[] = '- '.(isset($item['kind']) ? ucfirst((string) $item['kind']).': ' : '').$item['text']
                    .' ['.self::clock((int) ($item['at_ms'] ?? 0)).']'.(($item['verify'] ?? false) ? ' '.self::VERIFY : '');
            }
        }

        return implode("\n", $lines);
    }

    // ---- Files -----------------------------------------------------------------------------------------------------

    /**
     * Stores an uploaded file encrypted and reads its text on the queue. It is kept as what its own first bytes are
     * (DocumentText::sniff), never only as what the upload says: the console's upload says nothing useful. A Word file
     * whose body would unpack into too much is refused here too, and so are a picture with too many pixels and an Excel
     * file that is old or locked.
     */
    public function addFile(Client $client, UploadedFile $upload, int $userId): ClientFile
    {
        $name = $upload->getClientOriginalName() ?: 'File';
        $declared = self::fileType($upload->getClientMimeType(), $name);
        $path = (string) $upload->getRealPath();
        if ($declared === null) {
            throw self::refusedFile(match (true) {
                ConsoleUploads::storedMime($name, $upload->getClientMimeType()) !== null => self::A_RECORDING,
                self::isHeic($path, $name) => self::A_HEIC_PHOTO,
                strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xls' => self::SHEET_SAYS[SheetText::OLD],
                default => 'Add a PDF, Word (.docx), Excel (.xlsx), text or Markdown file, or a photo.',
            });
        }
        $bytes = (string) file_get_contents($path);
        $mime = $declared === self::XLSX ? self::sheetType($bytes) : DocumentText::sniff($bytes, $declared);
        if ($mime !== null && DocumentText::isImage($mime) && DocumentText::photoPixels($bytes) > DocumentText::MAX_PHOTO_PIXELS) {
            throw self::refusedFile(DocumentText::PHOTO_TOO_LARGE);
        }
        $body = $mime === DocumentText::DOCX ? self::wordFileBodySize($path) : null;
        if ($mime === null || ($mime === DocumentText::DOCX && $body === null)) {
            throw self::refusedFile(self::isHeic($path) ? self::A_HEIC_PHOTO : self::NOT_WHAT_IT_SAYS);
        }
        if ($body !== null && $body > self::MAX_WORD_BODY_BYTES) {
            throw self::refusedFile(self::WORD_TOO_LARGE);
        }

        return $this->storeFile($client, $path, $name, $mime, (int) $upload->getSize(), $userId, readPhoto: true);
    }

    /** Whether [$bytes] are an Excel file: its type, or null. One that nobody can read says why at once. */
    private static function sheetType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            // The box of an old Excel file and of a locked one: looked at from outside only, nothing is unpacked.
            throw self::refusedFile(self::SHEET_SAYS[SheetText::read($bytes)->state] ?? self::SHEET_BROKEN);
        }

        return str_starts_with($bytes, "PK\x03\x04") && str_contains($bytes, 'xl/workbook.xml') ? self::XLSX : null;
    }

    /** Whether the file at [$path] is a HEIC photo, by its [$name] or by its first box: the kind it names, or for a general one what else it can be read as. */
    private static function isHeic(string $path, string $name = ''): bool
    {
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['heic', 'heif'], true)) {
            return true;
        }
        $head = (string) file_get_contents($path, length: 64);
        if (substr($head, 4, 4) !== 'ftyp') {
            return false;
        }
        $kinds = str_split(substr($head, 8, max(0, min(64, (int) hexdec(bin2hex(substr($head, 0, 4)))) - 8)), 4);
        $heic = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx'];

        return in_array($kinds[0] ?? '', $heic, true) || (in_array($kinds[0] ?? '', ['mif1', 'msf1'], true) && array_intersect($kinds, $heic) !== []);
    }

    private static function refusedFile(string $message): ApiError
    {
        return new ApiError(422, 'validation_failed', $message, ['errors' => ['file' => [$message]]]);
    }

    /** How many bytes the Word file at [$path] says its body unpacks to; null when it is no Word file. */
    private static function wordFileBodySize(string $path): ?int
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            return DocumentText::wordBodySize($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * Stores a file already on disk encrypted, and reads its text on the queue. Images (since v1.5, from request
     * links) are kept as they are, and nothing is paid for them; only with [$readPhoto], for a photo the person added
     * themselves, its words are read. Since STO-B `507 storage_full` when the person's storage
     * cannot hold it. [$counted] bytes of it are counted already (since 2.0.0-cc, a request message's part, held with
     * its submission): only what the file adds needs room, and a file that adds nothing is never refused.
     */
    public function storeFile(Client $client, string $plainPath, string $name, string $mime, int $size, int $userId, int $counted = 0, bool $readPhoto = false, ?Closure $stored = null): ClientFile
    {
        $image = str_starts_with($mime, 'image/');
        $isRead = ! $image || $readPhoto;
        if ($image) {
            // Kept as sent, but without what it says beyond its pixels (where a photo was taken, the camera).
            $size = PictureMetadata::stripFile($plainPath);
        }
        if ($counted === 0 || $size > $counted) {
            app(StorageAccount::class)->assertRoom($userId, $size - $counted);
        }
        $file = ClientFile::query()->withoutGlobalScopes()->create([
            'workspace_id' => $client->workspace_id,
            'user_id' => $userId,
            'client_id' => $client->id,
            'name' => mb_substr($name, 0, 200),
            'mime' => $mime,
            'size_bytes' => $size,
            'status' => $isRead ? 'extracting' : 'ready',
        ]);
        $relative = 'client-files/'.$client->id.'/'.$file->id.'.elr';
        $files = app(RecordingFiles::class);
        try {
            $files->encryptInto($plainPath, $relative, $file->id);
            // Storing takes its time, so only what follows is one transaction: nobody waits for the bytes of a file.
            $isThere = DB::transaction(static function () use ($file, $relative, $stored): bool {
                // Its project was deleted while it was encrypted: the row went with it, and nothing would ever find the file again.
                if (ClientFile::query()->withoutGlobalScopes()->whereKey($file->id)->update(['path' => $relative]) === 0) {
                    return false;
                }
                $stored === null ?: $stored($file);

                return true;
            });
        } catch (Throwable $e) {
            // No row without its file. A bucket may have kept what it was sent with only its answer lost: that goes too.
            $files->erase($relative);
            $file->delete();
            throw $e;
        }
        if (! $isThere) {
            $files->erase($relative);
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }
        $file->refresh();
        if ($isRead) {
            ExtractClientFileJob::dispatch($file->id);
        }

        return $file;
    }

    /** Pasted instructions: kept as text only, ready at once. */
    public function addInstructions(Client $client, string $text, ?string $name, int $userId): ClientFile
    {
        $file = ClientFile::query()->withoutGlobalScopes()->create([
            'workspace_id' => $client->workspace_id,
            'user_id' => $userId,
            'client_id' => $client->id,
            'name' => mb_substr(trim((string) $name) ?: 'Instructions', 0, 200),
            'mime' => 'text/plain',
            'size_bytes' => strlen($text),
            'status' => 'ready',
            'text' => $text,
        ]);
        $this->briefAfterFiles($client);

        return $file;
    }

    /** Reads a stored file's text (PDFs and photos through Claude Haiku, Word, Excel and text files here), then refreshes the brief. */
    public function extract(ClientFile $file): void
    {
        $client = Client::query()->withoutGlobalScopes()->find($file->client_id);
        $bytes = $this->original($file);
        if ($client === null || $bytes === null) {
            $file->forceFill(['status' => 'failed', 'error' => self::UNREADABLE])->save();

            return;
        }
        try {
            if ($file->mime === 'application/pdf') {
                $result = $this->spend(self::payer($client), 'file', self::worst('', ClaudeClientAi::MAX_OUTPUT['file'], self::pdfPages($bytes), ClaudeClientAi::CHEAP_MODEL),
                    fn () => $this->ai->pdfText($bytes, $file->name));
                $file->forceFill(['text' => $result['text'], 'pages' => $result['pages']]);
            } elseif ($file->mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
                $file->forceFill(['text' => self::docxText($bytes)]);
            } elseif ($file->mime === self::XLSX) {
                $file->forceFill(['text' => self::sheetText($bytes)]);
            } elseif (DocumentText::isImage($file->mime)) {
                $photo = DocumentText::scaledPhoto($bytes);
                $result = $this->spend(self::payer($client), 'file', self::worst('', ClaudeClientAi::MAX_OUTPUT['photo'], 1, ClaudeClientAi::CHEAP_MODEL),
                    fn () => $this->ai->photoText($photo, $file->name));
                $file->forceFill(['text' => $result['text'] === '' ? null : $result['text']]);
            } else {
                $file->forceFill(['text' => mb_convert_encoding($bytes, 'UTF-8', 'UTF-8')]);
            }
            $file->forceFill(['status' => 'ready', 'error' => null])->save();
        } catch (Throwable $e) {
            $file->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)])->save();

            return;
        }
        // A photo without words brings the brief nothing new.
        if ($file->text !== null) {
            $this->briefAfterFiles($client);
        }
    }

    /** What a person sees in an Excel file, sheet by sheet and row by row, each cell with its place: read by code alone. */
    private static function sheetText(string $bytes): string
    {
        $sheet = SheetText::read($bytes);
        if (! $sheet->ok()) {
            throw new RuntimeException(self::SHEET_SAYS[$sheet->state] ?? self::SHEET_BROKEN);
        }
        $text = $sheet->text();

        return mb_strlen($text) <= self::SHEET_LETTERS ? $text : throw new RuntimeException(self::SHEET_TOO_LARGE);
    }

    private function briefAfterFiles(Client $client): void
    {
        $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $client->id)->first();
        // Without AI notes in the plan the brief stays as it is, rather than showing a failed remake nobody asked for.
        if ($brief?->edited !== true && app(PlanLimits::class)->allows($client->workspace_id, 'ai_notes', $client->user_id)) {
            RefreshClientBriefJob::dispatch($client->id);
        }
    }

    /**
     * Deletes a file from its project, with its encrypted original. What a request message brought stays with that
     * message: a screenshot or document goes back to it, and of its words only this copy goes, never filed again by
     * itself (the change of the submission tells a run again so).
     */
    public function deleteFile(ClientFile $file): void
    {
        if (app(RequestSubmissionChanges::class)->backToMessage($file)) {
            return;
        }
        RequestSubmission::acrossPeople()->where('message_file_id', $file->id)->get()
            ->each(static fn (RequestSubmission $submission) => $submission->forceFill(['message_file_id' => null])->save());
        $this->eraseFile($file);
    }

    /** [$file] and its encrypted original, no more: a message whose words it held keeps them. */
    public function eraseFile(ClientFile $file): void
    {
        $parts = RequestUpload::query()->where('client_file_id', $file->id)->get(); // the row's end takes their link to it
        if ($file->path !== null) {
            Storage::disk('recordings')->delete($file->path);
        }
        $file->delete();
        DeletedKinds::partsGone($parts);
    }

    private function original(ClientFile $file): ?string
    {
        if ($file->path === null || ! Storage::disk('recordings')->exists($file->path)) {
            return null;
        }
        $plain = app(RecordingFiles::class)->decryptToMemory($file->path, $file->id);
        $plain->rewind();
        $bytes = '';
        while (! $plain->eof()) {
            $bytes .= $plain->fread(1 << 20);
        }

        return $bytes;
    }

    /** The type a file is kept as, from its declared type or its name; null for something it cannot read. */
    public static function fileType(?string $mime, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        foreach (self::FILE_TYPES as $type => $extension) {
            if ($mime === $type || $ext === $extension) {
                return $type;
            }
        }

        return self::MORE_EXTENSIONS[$ext] ?? null;
    }

    /** The words of a Word file: its paragraphs, one per line (DocumentText, shared with Get ready). */
    public static function docxText(string $bytes): string
    {
        return DocumentText::docxText($bytes);
    }

    /** How many bytes an open Word file's body unpacks to, as the file says; null when it has none. */
    public static function wordBodySize(ZipArchive $zip): ?int
    {
        return DocumentText::wordBodySize($zip);
    }

    // ---- Ask and the bundle ----------------------------------------------------------------------------------------

    /**
     * Answers a question about a client from its brief, memory, files and transcripts, with citations (a call and
     * its moment, or a file and its page).
     *
     * @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>}
     */
    public function ask(Client $client, string $question, string $language): array
    {
        return Deadline::within(self::ASK_SECONDS, fn (): array => $this->answerForProject($client, $question, $language));
    }

    /** @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>} */
    private function answerForProject(Client $client, string $question, string $language): array
    {
        $this->assertCanWriteNotes($client->workspace_id);
        $search = new PassageSearch($this->settings);
        $passages = $search->top($client, $question, self::PASSAGES);
        $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $client->id)->first();
        // The newest lines first, by the day they are of, else the day they were written down: what no longer fits is the
        // oldest. One line more is read, to know whether there are more.
        $lines = ClientMemoryItem::query()->withoutGlobalScopes()->handedOn($client);
        $newest = (clone $lines)->orderByDesc('pinned')->orderByRaw('coalesce(happened_on, created_at) desc')->orderByDesc('id')->limit(self::MEMORY_LINES + 1)->get();
        $left = self::leftOut($search->notRead($passages), [
            'older_recordings' => $search->olderOf($client),
            'memory_lines' => $newest->count() > self::MEMORY_LINES ? $lines->count() - self::MEMORY_LINES : 0,
        ]);
        $memory = $newest->take(self::MEMORY_LINES)
            // Within a day as they were written: what one call brought reads in its order.
            ->sortBy([['pinned', 'desc'], fn (ClientMemoryItem $a, ClientMemoryItem $b): int => ($b->happened_on ?? $b->created_at)->toDateString() <=> ($a->happened_on ?? $a->created_at)->toDateString(), ['id', 'asc']])
            ->map(fn (ClientMemoryItem $m): string => '- '.ucfirst($m->kind).($m->happened_on ? ' ('.$m->happened_on->toDateString().')' : '').': '.$m->text)->all();

        return $this->answer(self::payer($client),
            $client->name, $brief?->toApi()['sections'] ?? ClientBrief::emptySections(), array_values($memory), $passages, $question, $language, left: $left);
    }

    /**
     * What an answer was made without (NotRead): the recordings' part with [$more], the counts that are not 0; null: nothing.
     *
     * @param  array<string, mixed>|null  $left
     * @param  array<string, int>  $more
     * @return array<string, mixed>|null
     */
    private static function leftOut(?array $left, array $more): ?array
    {
        $more = array_filter($more);

        return $left === null && $more === [] ? null : [...($left ?? ['ms' => 0, 'of_ms' => 0, 'parts' => []]), ...$more];
    }

    /**
     * Since 2.0.0-o: answers a question about one recording from its transcript and its notes, with the same rules,
     * plan and budget checks and citations as a project's Ask. The caller has checked the recording is the person's.
     * Since 2.0.0-di all of it is read: when the best pieces are not already all there is, the quick model reads every line.
     * Only when that fails is it answered from those pieces, and the answer says which minutes were not read.
     *
     * @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>, more?: true, may_be_incomplete?: true}
     */
    public function askRecording(CaptureSession $session, string $question, string $language): array
    {
        return Deadline::within(self::ASK_SECONDS, fn (): array => $this->answerForRecording($session, $question, $language));
    }

    /** @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>, more?: true, may_be_incomplete?: true} */
    private function answerForRecording(CaptureSession $session, string $question, string $language): array
    {
        $this->assertCanWriteNotes($session->workspace_id);
        $session->loadMissing('finalTranscript');
        $search = new PassageSearch($this->settings);
        $passages = $search->topOfRecordings([$session], $question, self::PASSAGES);
        if ($passages === []) {
            throw new ApiError(409, 'no_transcript', 'This recording has no transcript to ask about yet.');
        }
        $note = CallNote::query()->withoutGlobalScopes()->where('capture_session_id', $session->id)->where('status', 'ready')->first();
        $memory = $note instanceof CallNote ? [$this->noteText($note->setRelation('captureSession', $session))] : [];
        $payer = ['user' => (int) $session->user_id, 'workspace' => (int) $session->workspace_id, 'client' => $session->client_id, 'session' => (string) $session->id];
        // Once a reading was let in, the answer comes: the month's money may end on the way.
        $isUnderWay = false;
        $answer = function (array $passages, string $scope, ?array $left = null, ?string $asked = null, float $likely = 0.0) use ($payer, $session, $memory, $question, $language, &$isUnderWay): array {
            return $this->answer($payer, $session->displayTitle(), ClientBrief::emptySections(), $memory, $passages, $question, $language, $scope, $left, $asked, $isUnderWay, $likely);
        };

        $left = $search->notRead($passages);
        if ($left !== null) {
            $recording = new WholeRecording((string) $session->id, PassageSearch::label($session, $this->settings->displayTimezone()), $session->finalTranscript->segments ?? [],
                LanguageChoice::normalize($session->finalTranscript?->language));
            if ($recording->isOneRead()) {
                try {
                    return Deadline::within(self::READING_SECONDS, fn (): array => $answer([$recording->passage()], ClientAi::ASK_WHOLE, likely: $recording->tokens()));
                } catch (ApiError $e) {
                    // The quick model gave no answer. Every other refusal (the plan, the month's money, a pause) stands.
                    if ($e->apiCode() !== 'provider_error') {
                        throw $e;
                    }
                }
                $isUnderWay = true;
            } else {
                [$lines, $read, $isMore, $isList] = Deadline::within(self::READING_SECONDS, fn (): array => $this->linesThatMatter($payer, $recording, $question));
                $isUnderWay = true;
                if (in_array(true, $read, true)) {
                    // The places with the same words go along: a line that the quick reading missed is no "not said".
                    $sameWords = array_merge([], ...array_column(array_filter($passages, static fn (array $passage): bool => $passage['score'] > 0), 'lines'));
                    [$found, $isAll] = $recording->around($lines, $sameWords);
                    $missing = NotRead::ofLines($recording->times(), $read);
                    $hasMore = $isMore || ! $isAll;
                    // Only when all of it was read, and every line that matters goes on, is what the answer does not find a "no".
                    $asked = $missing === null && ! $hasMore ? ClaudeClientAi::askedOfAll($question, $lines !== [], $sameWords !== [])
                        : ClaudeClientAi::askedOfParts($question, implode(' ', array_filter([$missing === null ? '' : NotRead::sentence($missing, 'en'), $hasMore ? NotRead::MORE : ''])));

                    return [
                        ...$answer($found, ClientAi::ASK_RECORDING, $missing, $isList ? ClaudeClientAi::askedForList($asked) : $asked, $recording->tokens(array_merge([], ...array_column($found, 'lines')))),
                        ...array_filter([
                            'more' => $hasMore,
                            // The quick reading names the lines that matter, seldom every one of many: no list from it is surely complete.
                            'may_be_incomplete' => $isList,
                        ]),
                    ];
                }
            }
        }

        return $answer($passages, ClientAi::ASK_RECORDING, $left);
    }

    /**
     * Reads a long recording for [$question] in parts, one after the other. A part whose reading failed, or that came back
     * with something found and no line of it, counts as not read, and so do the parts for which no time or no money is left.
     *
     * @param  array{user: int, workspace: int, client: ?string, session: ?string}  $payer
     * @return array{0: list<int>, 1: list<bool>, 2: bool, 3: bool} the lines that matter, the most important of each part first; whether each line was read; whether a part may have more of them than it could name; and whether the question asks for a list
     */
    private function linesThatMatter(array $payer, WholeRecording $recording, string $question): array
    {
        $read = array_fill(0, count($recording->times()), false);
        $found = [];
        $isMore = $isList = false;
        foreach ($recording->parts() as $n => [$from, $to]) {
            if ($n >= self::MOST_PARTS || ! Deadline::allows(self::PART_SECONDS)) {
                break;
            }
            $part = $recording->numbered($from, $to);
            try {
                $result = $this->spend($payer, 'ask_find', self::worst(self::material($part, $question), ClaudeClientAi::MAX_OUTPUT['ask_find'], model: ClaudeClientAi::CHEAP_MODEL, likely: LikelyTokens::of($part)),
                    fn (): array => app(LineFinder::class)->find($question, $part));
            } catch (ApiError $e) {
                // The month's money ended after a part that is paid: the answer is made from what was read.
                if ($n > 0 && $e->apiCode() === 'ai_budget_reached') {
                    break;
                }
                throw $e;
            } catch (AiResting) {
                throw AiRest::refusal(AiRest::AI);
            } catch (Throwable) {
                continue;
            }
            $isList = $isList || $result['is_list'];
            // Numbers of lines of this part, and nothing else of what the model wrote.
            $lines = array_values(array_unique(array_filter(array_map(static fn (mixed $number): int => is_int($number) ? $number - 1 : -1, $result['lines']),
                static fn (int $line): bool => $line >= $from && $line <= $to)));
            if ($lines === [] && ($result['found'] || $result['lines'] !== [])) {
                continue;
            }
            $found[] = $lines;
            $isMore = $isMore || count($result['lines']) >= LineFinder::MOST;
            array_splice($read, $from, $to - $from + 1, array_fill(0, $to - $from + 1, true));
        }
        // The best of each part before the second best of any.
        $lines = [];
        for ($rank = 0, $most = max([0, ...array_map(count(...), $found)]); $rank < $most; $rank++) {
            array_push($lines, ...array_values(array_filter(array_column($found, $rank), is_int(...))));
        }

        return [$lines, $read, $isMore, $isList];
    }

    /**
     * Since 2.0.0-o: answers a question across a person's own recordings in one workspace (their latest
     * [ASK_ALL_RECORDINGS] with a finished transcript; never a teammate's, never one in the Bin). Their ids come first;
     * then the transcripts are read a batch at a time, only the columns the search uses, so a heavy account never holds
     * all of them at once.
     *
     * @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>}
     */
    public function askAll(int $workspaceId, int $userId, string $question, string $language): array
    {
        return Deadline::within(self::ASK_SECONDS, fn (): array => $this->answerForAll($workspaceId, $userId, $question, $language));
    }

    /** @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>} */
    private function answerForAll(int $workspaceId, int $userId, string $question, string $language): array
    {
        $this->assertCanWriteNotes($workspaceId);
        $mine = fn (): Builder => CaptureSession::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])
            ->where('workspace_id', $workspaceId)->where('user_id', $userId);
        $transcribed = $mine()->whereHas('finalTranscript', fn (Builder $q) => $q->where('status', TranscriptStatus::Completed->value));
        $latest = (clone $transcribed)->withExists(['finalTranscript as has_translations' => fn ($q) => $q->whereNotNull('meta->views')])
            ->latest('started_at')->orderByDesc('id')->limit(self::ASK_ALL_RECORDINGS)->get(['id']);
        $ids = $latest->modelKeys();
        $translated = $latest->where('has_translations', true)->modelKeys();
        $search = new PassageSearch($this->settings);
        $passages = $search->topOfManyRecordings(
            array_values(array_map('strval', $ids)),
            function (array $batch) use ($mine, $translated): iterable {
                // Only a transcript with stored translations is read with them: they are larger than the words.
                $some = array_values(array_intersect($batch, $translated));
                foreach ([[array_values(array_diff($batch, $some)), PassageSearch::TRANSCRIPT_COLUMNS], [$some, PassageSearch::TRANSLATED_COLUMNS]] as [$keys, $columns]) {
                    if ($keys !== []) {
                        yield from $mine()->whereKey($keys)->with(['finalTranscript' => fn ($q) => $q->select($columns)])->get();
                    }
                }
            },
            $question,
            self::PASSAGES,
        );
        if ($passages === []) {
            throw new ApiError(409, 'no_transcript', 'None of your recordings has a transcript to ask about yet.');
        }

        return $this->answer(['user' => $userId, 'workspace' => $workspaceId, 'client' => null, 'session' => null],
            'your recordings', ClientBrief::emptySections(), [], $passages, $question, $language, ClientAi::ASK_RECORDINGS,
            self::leftOut($search->notRead($passages), ['older_recordings' => count($ids) < self::ASK_ALL_RECORDINGS ? 0 : max(0, $transcribed->count() - count($ids))]));
    }

    /**
     * Claude's answer from the passages, with each citation as a call and its moment or a file and its page.
     *
     * @param  array{user: int, workspace: int, client: ?string, session: ?string}  $payer  who pays for it (spend())
     * @param  array<string, mixed>  $brief
     * @param  list<string>  $memory
     * @param  list<array<string, mixed>>  $passages
     * @param  array<string, mixed>|null  $left  what the AI is not given (NotRead): the answer's `not_read`, only when there is something
     * @param  string|null  $asked  the question as the AI is asked it, when it is not [$question] with what is missing
     * @param  bool  $isUnderWay  a reading for this answer was let in before (assertCanSpend)
     * @param  float  $likely  about how many tokens the passages have, when they are a recording's own
     * @return array{answer: string, citations: list<array<string, mixed>>, not_read?: array<string, mixed>}
     */
    private function answer(array $payer, string $name, array $brief, array $memory, array $passages, string $question, string $language, string $scope = ClientAi::ASK_PROJECT, ?array $left = null, ?string $asked = null, bool $isUnderWay = false, float $likely = 0.0): array
    {
        $sent = array_map(fn (array $p): array => ['title' => $p['title'], 'blocks' => $p['blocks']], $passages);
        $asked ??= $left === null ? $question : ClaudeClientAi::askedOfParts($question, NotRead::sentence($left, 'en'));
        $model = $scope === ClientAi::ASK_WHOLE ? ClaudeClientAi::CHEAP_MODEL : ClaudeClientAi::MODEL;
        try {
            $result = $this->spend($payer, 'ask', self::worst(self::material($brief, $memory, $sent, $asked), ClaudeClientAi::MAX_OUTPUT['ask'], model: $model, likely: $likely),
                fn () => $this->ai->ask($name, $brief, $memory, $sent, $asked, $language, $scope), isUnderWay: $isUnderWay);
        } catch (ApiError $e) {
            throw $e;
        } catch (AiResting) {
            throw AiRest::refusal(AiRest::AI);
        } catch (Throwable $e) {
            throw new ApiError(502, 'provider_error', $e instanceof AnswerCut ? AnswerCut::MESSAGE : 'The AI could not answer right now. Try again in a minute.');
        }
        $citations = [];
        foreach ($result['citations'] as $citation) {
            $passage = $passages[$citation['passage']] ?? null;
            $where = $passage['where'][$citation['block']] ?? $passage['where'][0] ?? null;
            if ($passage === null || $where === null) {
                continue;
            }
            $entry = $passage['kind'] === 'call'
                ? ['type' => 'call', 'session_id' => $passage['id'], 'title' => $passage['label'], 'at_ms' => $where, 'quote' => $citation['quote']]
                : ['type' => 'file', 'file_id' => $passage['id'], 'title' => $passage['label'], 'page' => $where, 'quote' => $citation['quote']];
            $citations[json_encode([$entry['type'], $passage['id'], $where])] = $entry;
        }

        $answer = NumberChecks::on() ? $this->withDoubts($result['answer'], $result['parts'] ?? [], $brief, $memory, $passages, $question, $language) : $result['answer'];

        return ['answer' => $answer, 'citations' => array_values($citations), ...($left !== null ? ['not_read' => $left] : [])];
    }

    /**
     * An answer with "(verify)" behind each sentence that has a number, price, date or time nobody said: read against the
     * lines the sentence names, or against everything the model was given when it names none.
     *
     * @param  list<array{start: int, end: int, from: list<array{passage: int, first: int, last: int}>}>  $parts
     * @param  array<string, mixed>  $brief
     * @param  list<string>  $memory
     * @param  list<array<string, mixed>>  $passages
     */
    private function withDoubts(string $answer, array $parts, array $brief, array $memory, array $passages, string $question, string $language): string
    {
        $calls = array_values(array_unique(array_column(array_filter($passages, static fn (array $p): bool => $p['kind'] === 'call'), 'id')));
        $languages = $calls === [] ? [] : Transcript::query()->withoutGlobalScopes()->whereIn('capture_session_id', $calls)
            ->where('kind', TranscriptKind::Final)->distinct()->pluck('language')->map(LanguageChoice::normalize(...))->unique()->values()->all();
        $spoken = count($languages) === 1 ? $languages[0] : null;
        $lines = $first = $label = $names = [];
        foreach ($passages as $p => $passage) {
            $first[$p] = count($lines);
            foreach ($passage['blocks'] as $block) {
                // "[2:05] Ali: ..." without the clock, which nobody said.
                $line = (string) preg_replace('/^\[[\d:]+\]\s*/u', '', $block);
                if ($passage['kind'] === 'call' && preg_match('/^([^:]{1,60}): /u', $line, $m) === 1) {
                    $names[$m[1]] = true;
                    $line = mb_substr($line, mb_strlen($m[0]));
                }
                $lines[] = $line;
            }
        }
        foreach ($passages as $p => $passage) {
            // "On 12 December you agreed": the day of the call stands in its name.
            $label[$p] = count($lines);
            $lines[] = (string) $passage['label'];
        }
        $context = count($lines);
        array_push($lines, ...array_values(array_filter(Arr::flatten($brief), is_string(...))), ...array_merge([], ...array_map(static fn (string $m): array => preg_split('/\R/u', $m) ?: [], $memory)));
        $sources = [];
        foreach ($parts as $part) {
            $from = [];
            foreach ($part['from'] as $at) {
                if (isset($first[$at['passage']])) {
                    array_push($from, ...range($first[$at['passage']] + $at['first'], $first[$at['passage']] + min($at['last'], count($passages[$at['passage']]['blocks']) - 1)));
                    $from[] = $label[$at['passage']];
                } elseif ($at['passage'] < 0 && $context < count($lines)) {
                    array_push($from, ...range($context, count($lines) - 1));
                }
            }
            $sources[] = ['start' => $part['start'], 'end' => $part['end'], 'lines' => $from];
        }

        return SaidNumbers::of($lines, $spoken, $answer, $language, array_keys($names), $question)->signed($answer, $sources);
    }

    /** "Copy for AI": the brief, the memory and the last [$notes] call notes, ready to paste into a chat project. */
    public function bundle(Client $client, int $notes = 5): string
    {
        $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $client->id)->first()?->toApi()['sections'] ?? ClientBrief::emptySections();
        $out = ["# {$client->name}: project context", '', '## Brief'];
        $out[] = 'Goal: '.($brief['goal'] !== '' ? $brief['goal'] : '(not set)');
        foreach (array_slice(ClientBrief::SECTIONS, 1) as $key) {
            if ($brief[$key] !== []) {
                $out[] = ucfirst($key).':';
                foreach ($brief[$key] as $line) {
                    $out[] = '- '.$line;
                }
            }
        }
        $memory = ClientMemoryItem::query()->withoutGlobalScopes()->handedOn($client)->orderBy('kind')->orderBy('happened_on')->get();
        if ($memory->isNotEmpty()) {
            $out[] = '';
            $out[] = '## Memory';
            foreach ($memory as $item) {
                $out[] = '- '.ucfirst($item->kind).($item->happened_on ? ' ('.$item->happened_on->toDateString().')' : '').': '.$item->text.($item->pinned ? ' [pinned]' : '');
            }
        }
        $recent = $this->recentNotesText($client, max(0, min(20, $notes)));
        if ($recent !== []) {
            $out[] = '';
            $out[] = '## Recent call notes';
            foreach ($recent as $text) {
                $out[] = '';
                $out[] = $text;
            }
        }

        return implode("\n", $out)."\n";
    }

    /** 754 000 ms → "12:34", 4 000 000 ms → "1:06:40". */
    public static function clock(int $ms): string
    {
        $s = intdiv(max(0, $ms), 1000);

        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}

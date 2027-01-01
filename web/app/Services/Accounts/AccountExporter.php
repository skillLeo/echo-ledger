<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Auth\EditProfile;
use App\Http\Controllers\Api\Assist\AssistPrepController;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Mail\ExportReadyMail;
use App\Models\AccountExport;
use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\CallNote;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreementFile;
use App\Models\ClientBrief;
use App\Models\ClientContact;
use App\Models\ClientFile;
use App\Models\ClientKeyterm;
use App\Models\ClientMemoryItem;
use App\Models\FilingRule;
use App\Models\LabelList;
use App\Models\Recording;
use App\Models\SavedView;
use App\Models\Screen;
use App\Models\SessionMarker;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accuracy\EngineRuns;
use App\Services\Assist\AssistDefaults;
use App\Services\Assist\AssistRecords;
use App\Services\AuditLog;
use App\Services\CallRules;
use App\Services\DoubleCheck;
use App\Services\Library\SavedViews;
use App\Services\Lists\LabelLists;
use App\Services\Madad\CallLines;
use App\Services\Madad\KnownForExport;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\SpeakTo;
use App\Services\Madad\Where;
use App\Services\Screens\ScreenStore;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\TranscriptExporter;
use App\Services\Views\TranscriptViews;
use App\Support\Formats;
use App\Support\MailDates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * "Export my data" (since v1.5, docs/API.md "Your account"): one ZIP with every recording of the account (its
 * decrypted audio, its transcripts as .txt and .json in the original and every view that was made, with every
 * version they had, the finished runs of Compare engines, its labels and bookmarks, its screens and call notes), every
 * project of it (notes, brief, memory, contacts, words, filing rules, files, and what is known: facts, the person's own
 * rules and the agreements with their answers), since v1.9 its Live Assist (settings, preps with their documents, and
 * every session with its lines, suggestions, facts, summary, report and usage, in every workspace) and since 2.0.0-p its
 * lists and saved Library views (library.json, every workspace), with a manifest.json listing it all. The ZIP is built in
 * a working folder of its own, stored encrypted on the recordings disk (exports/) and its link emailed.
 */
final class AccountExporter
{
    /**
     * The working folder is written out into the ZIP whenever this much waits in it (the disk holds it twice). Every
     * part goes in as a file of the working folder, never as a string: ZipArchive keeps an added string in memory
     * until the ZIP is written, and a library of screens and transcripts would not fit.
     */
    private const FLUSH_BYTES = 512 * 1024 * 1024;

    /** File extensions of the stored audio types. */
    private const AUDIO = [
        'audio/ogg' => 'ogg', 'audio/opus' => 'opus', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a',
        'audio/aac' => 'aac', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/flac' => 'flac',
        'audio/x-flac' => 'flac', 'audio/webm' => 'webm', 'audio/amr' => 'amr', 'application/ogg' => 'ogg',
    ];

    private const PICTURES = ['image/webp' => 'webp', 'image/png' => 'png', 'image/jpeg' => 'jpg'];

    private ZipArchive $zip;

    private string $zipPath = '';

    private string $work = '';

    /** Numbers the working folder's files of text and pictures. */
    private int $parts = 0;

    /** @var list<string> decrypted files waiting for the next write of the ZIP */
    private array $pending = [];

    private int $pendingBytes = 0;

    /** @var array<string, true> */
    private array $usedNames = [];

    public function __construct(
        private readonly RecordingFiles $files,
        private readonly TranscriptExporter $exporter,
        private readonly TranscriptViews $views,
        private readonly ScreenStore $screens,
        private readonly SettingsRepository $settings,
        private readonly AuditLog $audit,
        private readonly EngineRuns $runs,
    ) {}

    public static function workDirectory(string $exportId): string
    {
        return storage_path('app/private/export-work/'.$exportId);
    }

    public function build(AccountExport $export): void
    {
        $user = User::query()->findOrFail($export->user_id);
        $work = self::workDirectory($export->id);
        File::ensureDirectoryExists($work, 0700);
        $this->work = $work;
        $this->zipPath = $work.'/export.zip';
        $this->pending = [];
        $this->pendingBytes = 0;
        $this->parts = 0;
        $this->usedNames = [];
        try {
            $this->open(ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $manifest = [
                'format' => 'echoledger-account-export',
                'version' => 1,
                'made_at' => now()->toAtomString(),
                'account' => ['name' => $user->name, 'email' => $user->email, ...self::spokenToAs($user, $user), 'created_at' => $user->created_at?->toAtomString()],
                'recordings' => $this->recordings($user, $work),
                'projects' => $this->projects($user, $work),
                'live_assist' => $this->liveAssist($user),
                'library' => $this->library($user),
                // Since 2.0.0-w: the call rules, as GET /api/call-rules gives them.
                'call_rules' => $this->callRules($user),
                // PR-H08: their ratings and reports of AI answers, with the note and the answer's text they sent.
                'answer_feedback' => $this->answerFeedback($user),
                // PR-H09: what they wrote with Send feedback.
                'feedback' => $this->feedback($user),
            ];
            $this->addText('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->close();

            $relative = 'exports/'.$export->id.'.zip.elr';
            $bytes = (int) filesize($this->zipPath);
            $this->files->encryptInto($this->zipPath, $relative, $export->id);
        } finally {
            File::deleteDirectory($work);
        }

        $export->forceFill(['status' => 'ready', 'path' => $relative, 'bytes' => $bytes, 'error' => null, 'completed_at' => now(), 'expires_at' => now()->addHours(AccountExport::HOURS)])->save();
        $expires = $export->expires_at !== null ? MailDates::dateTime($export->expires_at, $user) : '';
        // The email opens Privacy & data, which asks for the sign-in and "Confirm it's you" before the download (SW-03).
        Mail::to($user->email)->locale($user->preferredLocale())->queue(new ExportReadyMail(EditProfile::settingsUrl('privacy', 'privacy.export'), $expires, Formats::size($bytes)));
        $this->audit->record('account_exported', $user->id, null, 'Data exported: '.count($manifest['recordings']).' recordings, '.count($manifest['projects']).' projects');
    }

    /** @return list<array<string, mixed>> */
    private function recordings(User $user, string $work): array
    {
        $entries = [];
        CaptureSession::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('user_id', $user->id)->with('client')
            ->chunkById(50, function (Collection $sessions) use (&$entries, $work, $user): void {
                foreach ($sessions as $session) {
                    /** @var CaptureSession $session */
                    $entries[] = $this->recording($session, $work, $user);
                }
            });

        return $entries;
    }

    /** @return array<string, mixed> */
    private function recording(CaptureSession $session, string $work, User $user): array
    {
        $folder = $this->uniqueName('recordings/'.$session->started_at->format('Y-m-d').' '.self::safe($session->displayTitle(), 60));
        $files = $closed = [];
        foreach ($session->audio_deleted_at !== null ? [] : $session->recordings()->get() as $recording) {
            /** @var Recording $recording */
            // (Audio in Trash is not exported: it waits to be restored or erased.)
            if (! $recording->isReady() || $recording->stored_path === null || ! Storage::disk('recordings')->exists($recording->stored_path)) {
                continue;
            }
            $name = "{$folder}/audio-{$recording->role->value}.".(self::AUDIO[strtolower($recording->mime)] ?? 'audio');
            $plain = $work.'/'.$recording->id.'.audio';
            $bytes = $this->files->decryptToFile($recording->stored_path, $plain, $recording->fileRecordingId());
            // Audio is compressed already: stored as it is.
            $this->addPlain($plain, $name, $bytes, store: true);
            $files[] = $name;
        }

        $transcripts = $session->allTranscripts()->where('status', TranscriptStatus::Completed->value)->where('kind', '!=', TranscriptKind::Trial->value)->get();
        foreach ($transcripts as $transcript) {
            /** @var Transcript $transcript */
            $transcript->setRelation('captureSession', $session);
            $base = match ($transcript->kind) {
                TranscriptKind::Final => 'transcript',
                TranscriptKind::Live => 'live-captions',
                default => 'transcript-'.self::safe((string) $transcript->provider, 20).'-'.Str::lower(substr($transcript->id, -6)),
            };
            $views = [null];
            if ($transcript->kind === TranscriptKind::Final) {
                foreach (array_keys(TranscriptViews::VIEWS) as $view) {
                    if ($this->views->textsFor($transcript, $view) !== null) {
                        $views[] = $view;
                    }
                }
            }
            if ($this->history($transcript, "{$folder}/{$base}-history.json")) {
                $files[] = "{$folder}/{$base}-history.json";
            }
            foreach ($views as $view) {
                foreach (['txt', 'json'] as $format) {
                    $name = "{$folder}/{$base}".($view === null ? '' : "-{$view}").".{$format}";
                    $this->addText($name, $this->exporter->export($transcript, $format, ['view' => $view, 'zone' => $this->settings->timezoneFor($user)])['body']);
                    $files[] = $name;
                }
            }
            if ($transcript->kind !== TranscriptKind::Live) {
                continue;
            }
            $name = "{$folder}/live-captions-records.json";
            try {
                $lines = app(CallLines::class)->of($session);
            } catch (Throwable $e) {
                // One row that cannot be opened never keeps the rest from the person; the manifest names it.
                report($e);
                $closed[] = $name;
                $lines = [];
            }
            if ($lines !== []) {
                $this->addText($files[] = $name, (string) json_encode($lines, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
            }
        }

        // Runs of Compare engines: the words of the same recording as other engines wrote them.
        foreach ($this->runs->of($session)->where('status', TranscriptStatus::Completed) as $run) {
            $base = "{$folder}/comparison-".self::safe(implode('-', array_filter([(string) $run->provider, EngineRuns::version($run)])), 60).'-'.Str::lower(substr($run->id, -6));
            try {
                $run->setRelation('captureSession', $session);
                $bodies = array_map(fn (string $format): string => $this->exporter->export($run, $format, ['zone' => $this->settings->timezoneFor($user)])['body'], ['txt' => 'txt', 'json' => 'json']);
            } catch (Throwable $e) {
                report($e); // as above: a row that cannot be opened keeps nothing else back
                $closed[] = $base.'.txt';

                continue;
            }
            foreach ($bodies as $format => $body) {
                $this->addText($files[] = "{$base}.{$format}", $body);
            }
        }

        $shots = [];
        foreach (ScreenStore::ordered($session->id)->get() as $index => $screen) {
            /** @var Screen $screen */
            $plain = $this->part();
            $bytes = $this->screens->pictureToFile($screen, $plain);
            if ($bytes === null) {
                continue;
            }
            $name = sprintf('%s/screens/%03d-%s.%s', $folder, $index + 1, str_replace(':', '-', TranscriptExporter::clock($screen->at_ms)), self::PICTURES[$screen->mime] ?? 'img');
            $this->addPlain($plain, $name, $bytes, store: true);
            $shots[] = ['file' => $name, 'at_ms' => $screen->at_ms, 'trigger' => $screen->trigger, 'text' => $screen->ocr_text, 'description' => $screen->description];
            $files[] = $name;
        }
        if ($shots !== []) {
            $this->addText("{$folder}/screens.json", (string) json_encode($shots, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $files[] = "{$folder}/screens.json";
        }

        $notes = CallNote::query()->withoutGlobalScopes()->where('capture_session_id', $session->id)->where('status', 'ready')->first();
        if ($notes instanceof CallNote) {
            $this->addText("{$folder}/notes.json", (string) json_encode($notes->sections, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $files[] = "{$folder}/notes.json";
        }

        $bookmarks = $session->markers()->get()
            ->map(fn (SessionMarker $m): array => ['at_ms' => $m->at_ms, 'tag' => $m->tag, 'note' => $m->note])->all();

        return [
            'id' => $session->id,
            'title' => $session->displayTitle(),
            'started_at' => $session->started_at->toAtomString(),
            'duration_ms' => $session->duration_ms,
            'source_app' => $session->source_app->value,
            'language' => $session->language,
            'project' => $session->client?->name,
            'labels' => $session->labelList(),
            'pinned' => $session->pinned,
            'bookmarks' => $bookmarks,
            'folder' => $folder,
            'files' => $files,
        ] + ($closed === [] ? [] : ['could_not_be_opened' => $closed]);
    }

    /** @return list<array<string, mixed>> */
    private function projects(User $user, string $work): array
    {
        $entries = [];
        foreach (Client::query()->withoutGlobalScopes()->where('user_id', $user->id)->orderBy('name')->get() as $project) {
            /** @var Client $project */
            $folder = $this->uniqueName('projects/'.self::safe($project->name, 60));
            $files = [];
            if (filled($project->notes)) {
                $this->addText("{$folder}/notes.txt", (string) $project->notes);
                $files[] = "{$folder}/notes.txt";
            }
            $brief = ClientBrief::query()->withoutGlobalScopes()->where('client_id', $project->id)->first();
            if ($brief instanceof ClientBrief) {
                $this->addText("{$folder}/brief.json", (string) json_encode($brief->sections, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $files[] = "{$folder}/brief.json";
            }
            $memory = ClientMemoryItem::query()->withoutGlobalScopes()->ofProjectMaker($project)->orderBy('created_at')->get()
                // All that is stored. What comes from a report was proposed and never agreed: its kind says so.
                ->map(fn (ClientMemoryItem $m): array => ['kind' => $m->assist_session_id === null ? $m->kind : 'proposal', 'text' => $m->text, 'happened_on' => $m->happened_on?->toDateString(), 'pinned' => $m->pinned])->all();
            if ($memory !== []) {
                $this->addText("{$folder}/memory.json", (string) json_encode($memory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $files[] = "{$folder}/memory.json";
            }
            foreach ($this->setUp($project) as $name => $rows) {
                $this->addText($files[] = "{$folder}/{$name}", (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            foreach (ClientFile::query()->withoutGlobalScopes()->where('client_id', $project->id)->orderBy('created_at')->get() as $file) {
                /** @var ClientFile $file */
                if ($file->path === null) {
                    $name = $this->uniqueName("{$folder}/files/".self::safe($file->name, 80).'.txt', file: true);
                    $this->addText($name, (string) $file->text);
                } elseif (Storage::disk('recordings')->exists($file->path)) {
                    $name = $this->uniqueName("{$folder}/files/".self::safe($file->name, 80), file: true);
                    $plain = $work.'/'.$file->id.'.file';
                    $this->addPlain($plain, $name, $this->files->decryptToFile($file->path, $plain, $file->id));
                } else {
                    continue;
                }
                $files[] = $name;
            }
            // What other people added to their answers on its pages after a call.
            foreach (ClientAgreementFile::acrossPeople()->where('client_id', $project->id)->whereNotNull('press')->whereNotNull('path')->orderBy('sent_at')->orderBy('id')->get() as $file) {
                if (Storage::disk('recordings')->exists((string) $file->path)) {
                    // A long name is cut before its ending, which says what the file really is (PageFiles).
                    $files[] = $name = $this->uniqueName("{$folder}/files/".self::safe(Str::beforeLast($file->name, '.'), 70).'.'.Str::afterLast($file->name, '.'), file: true);
                    $plain = $work.'/'.$file->id.'.file';
                    $this->addPlain($plain, $name, $this->files->decryptToFile((string) $file->path, $plain, $file->id));
                }
            }
            $known = KnownForExport::of($project);
            foreach ($known['files'] as $name => $rows) {
                $this->addText($files[] = "{$folder}/{$name}", (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            foreach (AgreedPapers::ofProject($project->id, $project->user_id) as $name => $pdf) {
                $pdf === null ? $known['closed'][] = "agreed/{$name}" : $this->addText($files[] = "{$folder}/agreed/{$name}", $pdf);
            }
            $entries[] = ['id' => $project->id, 'name' => $project->name, 'parent_id' => $project->parent_id, 'where' => Where::of($project), ...self::spokenToAs($project, $user), 'sentences' => Sentences::kept($project), 'pages_in_preparation' => PageDrafts::kept($project), 'folder' => $folder, 'files' => $files]
                + ($known['closed'] === [] ? [] : ['could_not_be_opened' => array_map(fn (string $name): string => "{$folder}/{$name}", $known['closed'])]);
        }

        return $entries;
    }

    /**
     * How Arabic and Urdu speak of the person, or to the people of a project: where Madad is open for them, and always when they
     * said it, because what is theirs is never missing here.
     *
     * @return array{spoken_to_as?: string|array<string, string>|null}
     */
    private static function spokenToAs(User|Client $whose, User $user): array
    {
        return $whose->spoken_to_as !== null || SpeakTo::isOpen($user) ? ['spoken_to_as' => $whose->spoken_to_as] : [];
    }

    /**
     * Every version of an edited transcript, from the words as they were first heard to the last change. One at a time: a long
     * call has up to 50 of them, each with every word, and all at once they would not fit in the worker's memory.
     *
     * @return bool false when nobody ever edited it: there is no file
     */
    private function history(Transcript $transcript, string $name): bool
    {
        if (! $transcript->revisions()->exists()) {
            return false;
        }
        $plain = $this->part();
        $file = fopen($plain, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not write the export file.');
        }
        $bytes = 0;
        try {
            foreach ($transcript->revisions()->reorder()->lazyById(1) as $n => $version) {
                /** @var TranscriptRevision $version */
                $text = json_encode(['source' => $version->source, 'author' => $version->author, 'saved_at' => $version->created_at->toAtomString(), 'text' => $version->text, 'segments' => DoubleCheck::withoutSecondReading($version->segments)],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                $bytes += $this->write($file, ($n === 0 ? "[\n" : ",\n").$text);
            }
            $bytes += $this->write($file, "\n]\n");
        } finally {
            fclose($file);
        }
        $this->addPlain($plain, $name, $bytes);

        return true;
    }

    /** @param  resource  $file */
    private function write($file, string $text): int
    {
        if (fwrite($file, $text) !== strlen($text)) {
            throw new RuntimeException('Could not write the export file.');
        }

        return strlen($text);
    }

    /**
     * How a project is set up: its people, its names and words, and what is filed in it by itself.
     *
     * @return array<string, list<mixed>> only files with something in them
     */
    private function setUp(Client $project): array
    {
        return array_filter([
            'contacts.json' => $project->contacts()->orderBy('id')->get()
                ->map(fn (ClientContact $c): array => ['name' => $c->name, 'phone' => $c->phone, 'email' => $c->email, 'language' => $c->language])->values()->all(),
            'words.json' => $project->keyterms()->orderBy('id')->get()->map(fn (ClientKeyterm $k): string => $k->term)->values()->all(),
            'filing-rules.json' => $project->filingRules()->withoutGlobalScopes()->where('user_id', $project->user_id)->orderBy('id')->get()
                ->map(fn (FilingRule $r): array => ['kind' => $r->kind, 'value' => $r->value, 'created_at' => $r->created_at->toAtomString()])->values()->all(),
        ]);
    }

    /**
     * The person's lists (labels with a name, a colour, an icon and a place) and saved Library views (contract 2.0.0-p), in every
     * workspace: library.json. A view holds filters, a search and how the list is shown, never content.
     */
    private function library(User $user): string
    {
        $names = Workspace::query()->whereIn('id', LabelList::query()->where('user_id', $user->id)->pluck('workspace_id')
            ->merge(SavedView::query()->withoutGlobalScopes()->where('user_id', $user->id)->pluck('workspace_id'))->unique()->all())->pluck('name', 'id');
        $workspaces = [];
        foreach ($names as $id => $name) {
            $workspaces[] = [
                'workspace' => $name,
                'lists' => app(LabelLists::class)->rows((int) $id, $user->id)
                    ->map(fn (LabelList $l): array => ['name' => $l->name, 'color' => $l->color, 'icon' => $l->icon, 'position' => $l->position])->values()->all(),
                'views' => array_map(fn (array $view): array => array_diff_key($view, ['id' => true, 'client_ref' => true]), app(SavedViews::class)->index((int) $id, $user->id)),
            ];
        }
        $this->addText('library.json', (string) json_encode(['workspaces' => $workspaces], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 'library.json';
    }

    /**
     * Live Assist (since v1.9), in every workspace, deleted sessions too (what is kept of them): live-assist/settings.json,
     * preps.json, and a folder per session with session.json (its lines, suggestions, facts, summary, report and
     * usage) and report.md.
     *
     * @return array{settings: string, preps: string|null, sessions: list<array{id: string, folder: string, files: list<string>}>}
     */
    private function liveAssist(User $user): array
    {
        $json = fn (mixed $data): string => (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->addText('live-assist/settings.json', $json(['defaults' => AssistDefaults::all($user), 'saved' => $user->assist_settings]));

        // Only the person's own projects, and their files: a prep linked to anyone else's (from before projects were
        // private) shows neither its name nor its documents.
        $own = Client::query()->withoutGlobalScopes()->where('user_id', $user->id)->pluck('id')->flip();
        $preps = AssistPrep::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id)->with('documents')->orderBy('created_at')->get()
            ->map(fn (AssistPrep $p): array => [
                ...AssistPrepController::payload($p),
                'project_id' => $p->client_id !== null && $own->has($p->client_id) ? $p->client_id : null,
                'workspace_id' => $p->workspace_id,
                'documents' => $p->documents->filter(fn (ClientFile $f): bool => $own->has($f->client_id))
                    ->map(fn (ClientFile $f): array => ['file_id' => $f->id, 'name' => $f->name])->values()->all(),
                'deleted_at' => $p->deleted_at?->toAtomString(),
            ])->values()->all();
        if ($preps !== []) {
            $this->addText('live-assist/preps.json', $json($preps));
        }
        // Since 1.9.0-t (Get ready): every bubble's words and the preparation, and the saved CVs' words.
        $prepData = $this->prepData($user);
        if ($prepData['preps'] !== [] || $prepData['library'] !== []) {
            $this->addText('live-assist/get-ready.json', $json($prepData));
        }

        $sessions = [];
        AssistSession::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id)->orderBy('started_at')
            ->chunkById(50, function (Collection $chunk) use (&$sessions, $json, $user): void {
                foreach ($chunk as $session) {
                    /** @var AssistSession $session */
                    $folder = $this->uniqueName('live-assist/sessions/'.$session->started_at->format('Y-m-d His').' '.($session->practice ? 'Practice' : 'Call'));
                    $data = [
                        ...AssistSessionController::payload($session),
                        'workspace_id' => $session->workspace_id,
                        'plan' => $session->plan,
                        'deleted_at' => $session->deleted_at?->toAtomString(),
                        'summary' => $session->summary,
                        'facts' => $session->facts ?? [],
                        'turns' => $session->turns()->orderBy('start_ms')->orderBy('id')->get()->map(fn (AssistTurn $t): array => [
                            'client_ref' => $t->client_ref, 'channel' => $t->channel, 'start_ms' => $t->start_ms, 'end_ms' => $t->end_ms,
                            'text' => $t->text, 'language' => $t->language, 'is_question' => $t->is_question,
                        ])->values()->all(),
                        'suggestions' => $session->suggestions()->orderBy('id')->get()->map(fn (AssistSuggestion $s): array => [
                            'suggestion_id' => $s->suggestion_id, 'turn_id' => $s->turn_id, 'kind' => $s->kind, 'mode' => $s->mode, 'model' => $s->model,
                            'replaces' => $s->replaces, 'text' => $s->text, 'action' => $s->action, 'shown_at' => $s->shown_at?->toAtomString(),
                        ])->values()->all(),
                        'report' => $session->report,
                        'usage' => AssistUsage::query()->where('assist_session_id', $session->id)->orderBy('occurred_at')->get()->map(fn (AssistUsage $u): array => [
                            'kind' => $u->kind, 'model' => $u->model, 'input_tokens' => (int) $u->input_tokens, 'cached_tokens' => (int) $u->cached_tokens,
                            'written_tokens' => (int) $u->written_tokens, 'output_tokens' => (int) $u->output_tokens, 'cost_usd' => (float) $u->cost_usd,
                            'estimated' => (bool) $u->estimated, 'at' => $u->occurred_at->toAtomString(),
                        ])->values()->all(),
                    ];
                    $this->addText("{$folder}/session.json", $json($data));
                    $files = ["{$folder}/session.json"];
                    if (is_array($session->report)) {
                        $this->addText("{$folder}/report.md", AssistRecords::markdown(['session_id' => $session->id, ...$session->report], $this->settings->timezoneFor($user), $user));
                        $files[] = "{$folder}/report.md";
                    }
                    $sessions[] = ['id' => $session->id, 'folder' => $folder, 'files' => $files];
                }
            });

        return ['settings' => 'live-assist/settings.json', 'preps' => $preps !== [] ? 'live-assist/preps.json' : null, 'sessions' => $sessions];
    }

    /** PR-H08: the person's ratings and reports of AI answers (kept 90 days), as answer-feedback.json. */
    /**
     * Get ready's material of [$user]: each prep's bubbles (their words), its preparation and pack, and the saved CVs'
     * words.
     *
     * @return array{preps: list<array<string, mixed>>, library: list<array<string, mixed>>}
     */
    private function prepData(User $user): array
    {
        $preps = AssistPrep::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id)->orderBy('created_at')->get()
            ->map(fn (AssistPrep $p): array => [
                'id' => $p->id,
                'my_name' => $p->my_name,
                'items' => AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $p->id)->orderBy('position')->get()
                    ->map(fn (AssistPrepItem $i): array => ['section' => $i->section, 'kind' => $i->kind, 'name' => $i->name, 'text' => $i->text, 'language' => $i->language])->all(),
                'preparation' => $p->prep_result,
                'pack' => $p->prep_pack,
            ])->filter(fn (array $p): bool => $p['items'] !== [] || $p['preparation'] !== null)->values()->all();
        $library = AssistLibraryFile::query()->withoutGlobalScopes()->where('user_id', $user->id)->orderBy('created_at')->get()
            ->map(fn (AssistLibraryFile $f): array => ['kind' => $f->kind, 'name' => $f->name, 'text' => $f->text])->values()->all();

        return ['preps' => $preps, 'library' => $library];
    }

    private function answerFeedback(User $user): ?string
    {
        $rows = AiFeedback::query()->where('user_id', $user->id)->orderBy('created_at')->get()
            ->map(fn (AiFeedback $f): array => [
                'surface' => $f->surface, 'client' => $f->client, 'rating' => $f->rating, 'reason' => $f->reason,
                'note' => $f->note, 'answer_excerpt' => $f->answer_excerpt, 'sent_at' => $f->created_at->toAtomString(),
            ])->all();
        if ($rows === []) {
            return null;
        }
        $this->addText('answer-feedback.json', (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 'answer-feedback.json';
    }

    /** PR-H09: what the person wrote with Send feedback, as feedback.json. */
    private function feedback(User $user): ?string
    {
        $rows = AppFeedback::query()->where('user_id', $user->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (AppFeedback $f): array => [
                'kind' => $f->kind, 'message' => $f->message, 'platform' => $f->platform, 'app_version' => $f->app_version,
                'sent_at' => $f->created_at->toAtomString(),
            ])->all();
        if ($rows === []) {
            return null;
        }
        $this->addText('feedback.json', (string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 'feedback.json';
    }

    /** Adds text to the ZIP through a file of the working folder. */
    /** Since 2.0.0-w: the person's call rules and After each call settings, as GET /api/call-rules gives them. */
    private function callRules(User $user): ?string
    {
        if ($user->call_settings === null && ! CallRule::query()->where('user_id', $user->id)->exists()) {
            return null;
        }
        $this->addText('call-rules.json', (string) json_encode(app(CallRules::class)->payload($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 'call-rules.json';
    }

    private function addText(string $name, string $text): void
    {
        $plain = $this->part();
        if (file_put_contents($plain, $text) === false) {
            throw new RuntimeException('Could not write the export file.');
        }
        $this->addPlain($plain, $name, strlen($text));
    }

    /** Adds a file of the working folder (decrypted or written there); it is removed once the ZIP is written. */
    private function addPlain(string $plain, string $name, int $bytes, bool $store = false): void
    {
        $this->pending[] = $plain;
        if (! $this->zip->addFile($plain, $name)) {
            throw new RuntimeException('Could not add to the export file.');
        }
        if ($store) {
            $this->zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $this->pendingBytes += $bytes;
        if ($this->pendingBytes >= self::FLUSH_BYTES) {
            $this->flush();
        }
    }

    private function part(): string
    {
        return $this->work.'/'.(++$this->parts).'.part';
    }

    /** Writes what waits into the ZIP and removes the decrypted copies, then opens the ZIP again to go on. */
    private function flush(): void
    {
        $this->close();
        $this->open(ZipArchive::CREATE);
    }

    private function open(int $flags): void
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($this->zipPath, $flags) !== true) {
            throw new RuntimeException('Could not create the export file.');
        }
    }

    private function close(): void
    {
        try {
            if (! $this->zip->close()) {
                throw new RuntimeException('Could not write the export file.');
            }
        } finally {
            foreach ($this->pending as $plain) {
                @unlink($plain);
            }
            $this->pending = [];
            $this->pendingBytes = 0;
        }
    }

    /** A name not used yet in the ZIP: two recordings with the same title and day get " 2", " 3", a file before its extension. */
    private function uniqueName(string $name, bool $file = false): string
    {
        $extension = $file ? pathinfo($name, PATHINFO_EXTENSION) : '';
        $candidate = $name;
        for ($i = 2; isset($this->usedNames[mb_strtolower($candidate)]); $i++) {
            $candidate = $extension === '' ? "{$name} {$i}" : substr($name, 0, -strlen($extension) - 1)." {$i}.{$extension}";
        }
        $this->usedNames[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    /** A file or folder name that every system accepts. */
    private static function safe(string $name, int $max): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $name)));
        $name = trim($name, '. ');

        return mb_substr($name === '' ? 'Untitled' : $name, 0, $max);
    }

    /** Marks a failed export and removes what it left. */
    public function failed(AccountExport $export, Throwable $e): void
    {
        File::deleteDirectory(self::workDirectory($export->id));
        report($e);
        $export->forceFill(['status' => 'failed', 'error' => 'The export could not be made. Try again later.'])->save();
    }
}

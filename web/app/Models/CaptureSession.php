<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Models\Scopes\WorkspaceScope;
use App\Services\Deletions\DeletedKinds;
use App\Services\Deletions\DeletionList;
use App\Services\Madad\ProjectFacts;
use App\Services\ProviderCopyEraser;
use App\Services\Screens\ScreenStore;
use App\Services\SettingsRepository;
use App\Services\Titles\GenericTitles;
use App\Services\Usage\UsageLedger;
use Database\Factories\CaptureSessionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One call, meeting or voice note. Table `capture_sessions` (Laravel owns `sessions`, PLAN.md D1).
 * Soft deletes are the sync tombstones for GET /api/library?since=.
 *
 * @property string $id
 * @property int $user_id
 * @property string|null $device_id
 * @property string|null $client_id
 * @property string|null $filed_by how it got into its project (v1.5): user, contact or rule; null in the Inbox
 * @property bool $link_waits it came into its project by itself: no share link opens it before the maker's yes (2.0.0-dt, App\Services\Sharing\LinkYes)
 * @property string|null $origin where a file came from (v1.5): imported (device import, console upload), requested (a request link), saved (a teammate's copy)
 * @property string|null $client_ref
 * @property SourceDevice $source_device
 * @property SourceApp $source_app
 * @property string|null $recording_mode
 * @property string|null $title
 * @property bool $title_auto the title was written by the server from what was said (since v1.5, Phase 1C)
 * @property bool $title_by_person the title was given by a person renaming the recording (since 2.0.0-k): it always wins
 * @property string|null $file_name an imported file's name, for its Details (since 2.0.0-ah); null when not imported
 * @property string|null $language
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property int|null $duration_ms
 * @property list<array{at_ms: int, paused_ms: int}>|null $pauses
 * @property array<string, string|null>|null $speaker_names speaker label → name for this recording (the far side is named after the caller since v1.4); a voice without one: VoiceNames
 * @property list<array{at_ms: int, language: string|null}>|null $language_marks language chip changes during the recording (v1.2)
 * @property string|null $reference_text the owner's corrected transcript for the Accuracy Lab (v1.2)
 * @property string|null $reference_roman the same in Roman Urdu, to score the Roman Urdu view (v1.5)
 * @property string|null $reference_category ur, en or auto: the Lab category it counts in, null = by its language (v1.5)
 * @property Carbon|null $reference_set_at
 * @property string|null $caller_name who the recording was with, as the device saw them (v1.2)
 * @property string|null $caller_number
 * @property string|null $caller_source whatsapp_notification, window_title, calendar, contacts, phone or manual
 * @property-read Collection<int, SessionMarker> $markers
 * @property SessionStatus $status
 * @property bool $pinned kept at the top of the library (B15)
 * @property bool $keep_forever never deleted by the retention rules (B17)
 * @property bool $important flagged by the person (contract 2.0.0-i); changes nothing else
 * @property bool $transcribe the person's choice at create or finish (contract 1.8.0-e): false keeps it audio only
 * @property int $size_bytes what the recording takes: its stored audio and screen moments (STO-B, StorageMeter)
 * @property Carbon|null $audio_deleted_at when its audio went to Trash; the transcript and screens stay (STO-B, AudioBin)
 * @property Carbon|null $restored_at when it last came back from Trash; retention leaves it alone for 7 days (STO-A)
 * @property Carbon|null $retention_warned_at when its owner was told retention moves it in 3 days (STO-A)
 * @property Carbon|null $media_erased_at when a deleted recording's audio and text were erased (end of the undo bin)
 * @property-read Collection<int, SessionLabel> $labels
 * @property-read Collection<int, Screen> $screens
 * @property string|null $final_provider
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User $user
 * @property-read Device|null $device
 * @property-read Client|null $client
 */
class CaptureSession extends Model
{
    /** @use HasFactory<CaptureSessionFactory> */
    use BelongsToWorkspace, HasFactory, HasUlids, OwnedByMaker, Prunable, SoftDeletes;

    /** `filed_by` values (v1.5): moved by hand or chosen when recording, a contact of the project, a filing rule. */
    public const FILED_BY_USER = 'user';

    public const FILED_BY_CONTACT = 'contact';

    public const FILED_BY_RULE = 'rule';

    /** `recording_mode` (since 2.1, REC-02): several people in one room on one microphone; its engines tell them apart. */
    public const MODE_IN_PERSON = 'in_person';

    /** `origin` values (v1.5): files imported on a device or uploaded on the console, sent through a request link, saved from a teammate. */
    public const ORIGIN_IMPORTED = 'imported';

    public const ORIGIN_REQUESTED = 'requested';

    public const ORIGIN_SAVED = 'saved';

    /** A recording is transcribed unless the person chose Save audio (contract 1.8.0-e), also before it is saved. */
    protected $attributes = ['transcribe' => true];

    protected $fillable = [
        'workspace_id', 'user_id', 'device_id', 'client_id', 'filed_by', 'link_waits', 'origin', 'client_ref', 'source_device', 'source_app', 'recording_mode', 'title', 'title_auto', 'file_name', 'language',
        'started_at', 'ended_at', 'duration_ms', 'pauses', 'language_marks', 'speaker_names', 'status', 'pinned', 'keep_forever', 'important', 'transcribe', 'final_provider',
        // Since 2.0.0-cc: the request message it came with.
        'request_submission_id',
    ];

    /** pickProject() was called, and it is not saved yet. */
    private bool $isPicked = false;

    /** A person picks [$projectId] for this recording, or confirms it: a link of the project may open it (LinkYes). Save it after. */
    public function pickProject(?string $projectId): static
    {
        $this->client_id = $projectId;
        $this->isPicked = true;

        return $this;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<Recording, $this> */
    public function recordings(): HasMany
    {
        return $this->hasMany(Recording::class);
    }

    /**
     * Bookmarks on the recording's timeline, in time order.
     *
     * @return HasMany<SessionMarker, $this>
     */
    public function markers(): HasMany
    {
        return $this->hasMany(SessionMarker::class)->orderBy('at_ms');
    }

    /** @return HasMany<SessionLabel, $this> */
    public function labels(): HasMany
    {
        return $this->hasMany(SessionLabel::class)->orderBy('label');
    }

    /**
     * Who has opened this recording (since v1.3).
     *
     * @return HasMany<SessionOpen, $this>
     */
    public function opens(): HasMany
    {
        return $this->hasMany(SessionOpen::class);
    }

    /** @return list<string> */
    public function labelList(): array
    {
        $labels = $this->relationLoaded('labels') ? $this->labels : $this->labels()->get();

        return $labels->pluck('label')->map(fn ($l): string => (string) $l)->values()->all();
    }

    /**
     * Screen moments (since v1.5), in no order (ScreenStore::ordered() numbers them). They are in the recording's
     * workspace and reached through it, also for a recording a teammate sent (the sender's workspace).
     *
     * @return HasMany<Screen, $this>
     */
    public function screens(): HasMany
    {
        return $this->hasMany(Screen::class)->withoutGlobalScope(WorkspaceScope::class);
    }

    /** @return HasOne<Recording, $this> */
    public function primaryRecording(): HasOne
    {
        return $this->hasOne(Recording::class)->where('role', RecordingRole::Primary->value);
    }

    /** @return HasMany<ShareLink, $this> */
    public function shareLinks(): HasMany
    {
        return $this->hasMany(ShareLink::class);
    }

    /**
     * The recording's transcripts (live, final, a second version). Engine comparison runs are not among them: they
     * are never shown, searched, shared or exported as the recording's transcript ([trials]).
     *
     * @return HasMany<Transcript, $this>
     */
    public function transcripts(): HasMany
    {
        return $this->hasMany(Transcript::class)->where('kind', '!=', TranscriptKind::Trial->value);
    }

    /** Whether the owner gave the Accuracy Lab a reference transcript for it, original or Roman Urdu. */
    public function hasReference(): bool
    {
        return $this->reference_text !== null || $this->reference_roman !== null;
    }

    /** @return HasMany<Transcript, $this> runs of Compare engines */
    public function trials(): HasMany
    {
        return $this->hasMany(Transcript::class)->where('kind', TranscriptKind::Trial->value);
    }

    /**
     * Runs of Compare engines beside another version of their engine (finished before it, or waiting for their turn). In any
     * workspace, as the transcripts: who may read the recording is asked before, and a deletion must reach every one.
     *
     * @return HasMany<EngineRun, $this>
     */
    public function engineRuns(): HasMany
    {
        return $this->hasMany(EngineRun::class)->withoutGlobalScope(WorkspaceScope::class);
    }

    /** @return HasMany<Transcript, $this> every transcript row, comparison runs included (deleting, erasing) */
    public function allTranscripts(): HasMany
    {
        return $this->hasMany(Transcript::class);
    }

    /** @return HasOne<Transcript, $this> */
    public function finalTranscript(): HasOne
    {
        return $this->hasOne(Transcript::class)->where('kind', TranscriptKind::Final->value);
    }

    /** @return HasOne<Transcript, $this> */
    public function liveTranscript(): HasOne
    {
        return $this->hasOne(Transcript::class)->where('kind', TranscriptKind::Live->value);
    }

    /**
     * The user's title, or a time-free fallback. Clients show the start time beside it in the viewer's own time
     * zone; baking the server's UTC clock into the title made it disagree with that.
     */
    public function displayTitle(): string
    {
        // docs/API.md "Title from the person" (since 2.0.0-k): a person's own title, then the person called, then the
        // automatic title, then the app's name for an untitled recording.
        if ($this->titleIsOwn()) {
            return (string) $this->title;
        }
        $title = trim((string) $this->title);

        return $this->personTitle() ?? ($title !== '' ? (string) $this->title : self::fallbackTitleFor($this->source_app));
    }

    /**
     * The title for people outside the account (share links, WhatsApp text, exported files; since 2.0.0-k): the same as
     * before the person called counted, so the caller's name and number never reach anyone the recording is sent to,
     * links already sent included.
     */
    public function outsideTitle(): string
    {
        $title = trim((string) $this->title);

        return $title !== '' ? (string) $this->title : self::fallbackTitleFor($this->source_app);
    }

    /**
     * Whether the title shown is one a person chose (since 2.0.0-k): renamed by a person (always, even "WhatsApp call"),
     * or sent by an app at upload when it is not a generic one. `title_auto` in the API is the opposite.
     */
    public function titleIsOwn(): bool
    {
        $title = trim((string) $this->title);
        if ($title === '') {
            return false;
        }

        return $this->title_by_person || (! $this->title_auto && ! $this->titleNobodyChose());
    }

    /**
     * Whether the stored title is one nobody chose (GenericTitles), or since 2.0.0-ah the own name of a file imported or
     * sent through a request link, so the recording gets the automatic title. A title given by renaming is always the
     * person's (title_by_person).
     */
    public function titleNobodyChose(): bool
    {
        return GenericTitles::is($this->title)
            || (in_array($this->origin, [self::ORIGIN_IMPORTED, self::ORIGIN_REQUESTED], true) && GenericTitles::isFileName($this->title, $this->file_name));
    }

    /**
     * Where the title shown comes from (since 2.0.0-k, `title_source` in the API): `own` (the person chose it), `person`
     * (the person called), `auto` (written from what was said) or `app` (the app's or a file's name).
     */
    public function titleSource(): string
    {
        return match (true) {
            $this->titleIsOwn() => 'own',
            $this->personTitle() !== null => 'person',
            $this->title_auto && trim((string) $this->title) !== '' => 'auto',
            default => 'app',
        };
    }

    /**
     * The title the person called gives (since v1.2, the rule since 2.0.0-k): "Call with Omar Khan" (a meeting's window or
     * calendar title as it is), else "Call with +92 300 1234567". Null for a voice note, or when nobody is known: a name
     * that is only an app's label ("WhatsApp") or what apps write for an unknown caller names nobody. In the console's
     * language (the API's is always English).
     */
    public function personTitle(?string $locale = null): ?string
    {
        if ($this->source_app === SourceApp::VoiceNote) {
            return null;
        }
        $name = trim((string) $this->caller_name);
        if (! GenericTitles::namesNobody($name)) {
            return in_array($this->caller_source, ['window_title', 'calendar'], true) ? $name : __('Call with :name', ['name' => $name], $locale);
        }
        $number = trim((string) $this->caller_number);

        return $number !== '' ? __('Call with :name', ['name' => $number], $locale) : null;
    }

    /**
     * The recording captured no sound (its final transcript failed with `no_audio`): shown as "No audio" with how to
     * fix capture, never as a failure to retry, and without a player or share link (there is nothing to hear).
     */
    public function hasNoAudio(): bool
    {
        $final = $this->relationLoaded('finalTranscript') ? $this->finalTranscript : $this->finalTranscript()->first();

        return $final !== null && $final->status === TranscriptStatus::Failed && $final->error_code === TranscriptErrorCode::NoAudio->value;
    }

    /**
     * The title shown for an untitled session of this app ("WhatsApp call", "Voice note", "Recording"), in the language
     * of the page (the console in Urdu says "WhatsApp کال"; the API, which has no language, stays English). Shown only:
     * never stored, so stored titles and GenericTitles stay English.
     */
    public static function fallbackTitleFor(SourceApp $app, ?string $locale = null): string
    {
        return match ($app) {
            SourceApp::VoiceNote => __('Voice note', [], $locale),
            SourceApp::PhoneCall => __('Phone call', [], $locale),
            SourceApp::Other => __('Recording', [], $locale),
            default => __(':app call', ['app' => $app->getLabel()], $locale),
        };
    }

    /**
     * Tombstones whose media is gone are kept for the retention period (devices still sync the deletion), then
     * removed. Live recordings past their retention go to the undo bin first: see App\Services\RetentionPolicy.
     *
     * @return Builder<CaptureSession>
     */
    public function prunable(): Builder
    {
        $cutoff = now()->subDays(app(SettingsRepository::class)->retentionDays());

        return static::onlyTrashed()->whereNotNull('media_erased_at')->where('deleted_at', '<', $cutoff);
    }

    /**
     * Ids of the sessions the person deleted whose media is erased, once the retention period counted from the deletion
     * is over: the only sessions whose recordings and transcripts model:prune may remove (Recording, Transcript). A
     * recording in the library is never removed by age; retention moves it to Trash first (RetentionPolicy).
     */
    public static function erasedPastRetentionIds(): QueryBuilder
    {
        $cutoff = now()->subDays(app(SettingsRepository::class)->retentionDays());

        return DB::table('capture_sessions')->select('id')
            ->whereNotNull('deleted_at')->whereNotNull('media_erased_at')->where('deleted_at', '<', $cutoff);
    }

    protected function pruning(): void
    {
        $this->eraseMedia();
    }

    /** The undo bin's default hours (B17; 7 days since STO-A); the server's own is binHours(). */
    public const BIN_HOURS = SettingsRepository::TRASH_HOURS_DEFAULT;

    /**
     * Hours a deleted recording waits in Trash before its audio and text are erased: the operator's setting (Admin ›
     * Settings › Storage, `trash.keep_hours`, 1 to 720, 168 (7 days) by default), the same the apps read in `trash.keep_hours`.
     */
    public static function binHours(): int
    {
        return app(SettingsRepository::class)->trashKeepHours();
    }

    /** The bin's time as people read it: whole days in days ("30 days", "1 day"), otherwise hours ("48 hours"). */
    public static function binDuration(): string
    {
        $hours = self::binHours();
        if ($hours % 24 === 0 && $hours > 24) {
            return ($hours / 24).' days';
        }

        return $hours === 24 ? '1 day' : ($hours === 1 ? '1 hour' : $hours.' hours');
    }

    /**
     * The bin's time in the reader's language (or [$locale]'s): "7 days" when it is whole days (STO-A), otherwise
     * "36 hours".
     */
    public static function binWords(?string $locale = null): string
    {
        $hours = self::binHours();
        if ($hours % 24 === 0) {
            return $hours === 24 ? __('1 day', [], $locale) : __(':days days', ['days' => intdiv($hours, 24)], $locale);
        }

        return $hours === 1 ? __('1 hour', [], $locale) : __(':hours hours', ['hours' => $hours], $locale);
    }

    /** In the undo bin: deleted, media not erased yet, and still within the bin's hours. */
    public function restorable(): bool
    {
        return $this->trashed() && $this->media_erased_at === null && $this->deleted_at !== null
            && $this->deleted_at->gt(now()->subHours(self::binHours()));
    }

    /** End of the undo bin: the audio, text and screens go for good; the tombstone stays for syncing. */
    public function purgeMedia(): void
    {
        $this->countRunning();
        $recordings = $this->recordings()->get();
        // The voice note of a received message it was made from, which knows its recording only until that goes.
        $parts = $this->origin === self::ORIGIN_REQUESTED ? RequestUpload::query()->whereIn('recording_id', $recordings->modelKeys())->get() : [];
        $recordings->each(fn (Recording $r) => $r->delete());
        app(ScreenStore::class)->eraseFor($this);
        $this->engineRuns()->delete(); // before the transcripts: a run that waits must not start as one after them
        // The session is already loaded: hand it to each transcript instead of one query per transcript (C9, N+1).
        $this->allTranscripts()->get()->each(fn (Transcript $t) => $t->setRelation('captureSession', $this)->delete());
        $this->forceFill(['media_erased_at' => now()])->saveQuietly();
        DeletionList::note('recording', $this);
        DeletedKinds::partsGone($parts);
    }

    /**
     * In Trash while it was still recording or uploading: nothing finished to restore, so the partial audio goes at once.
     * Asked of the row as it is now, not as it was read: an upload that ended just before the delete waits in Trash as any
     * recording does, and so does one whose files are all there while the session does not say so yet.
     */
    private function purgeUnfinished(): void
    {
        DB::transaction(function (): void {
            $now = self::query()->withoutGlobalScopes()->whereKey($this->id)->whereNotNull('deleted_at')->whereNull('media_erased_at')->lockForUpdate()->first();
            if ($now === null || ! in_array($now->status, [SessionStatus::Recording, SessionStatus::Uploading], true)) {
                return;
            }
            $files = $now->recordings()->get();
            if ($files->isNotEmpty() && $files->every(fn (Recording $r): bool => $r->upload_status === UploadStatus::Ready)) {
                return;
            }
            $now->purgeMedia();
            $this->setAttribute('media_erased_at', $now->media_erased_at)->syncOriginalAttribute('media_erased_at');
        });
    }

    /**
     * Delete recordings + transcripts through Eloquent so their file-cleanup events fire. The provider's own copy
     * (uploaded audio and transcript, also of a job still running) is deleted first, or queued for stt:reconcile.
     */
    public function eraseMedia(): void
    {
        $this->countRunning();
        app(ProviderCopyEraser::class)->eraseFor($this);
        $this->recordings()->get()->each(fn (Recording $r) => $r->delete());
        app(ScreenStore::class)->eraseFor($this);
        $this->engineRuns()->delete();
        // The session is already loaded: hand it to each transcript instead of one query per transcript (C9, N+1).
        $this->allTranscripts()->get()->each(fn (Transcript $t) => $t->setRelation('captureSession', $this)->delete());
    }

    /**
     * What an engine still works on when the recording goes for good is charged all the same, and its answer finds no
     * transcript any more: its cost is counted while the files that say how long it is are still there. Counting never
     * stops an erasure.
     */
    private function countRunning(): void
    {
        $this->allTranscripts()->where('status', TranscriptStatus::Submitted->value)->get()
            ->each(fn (Transcript $run) => rescue(fn () => app(UsageLedger::class)->recordStopped($run)));
    }

    protected static function booted(): void
    {
        // How it was filed (v1.5): a recording in no project is in the Inbox; a project set without saying how was
        // chosen by a person (moved, picked when recording or uploading). Contact matches and rules say so themselves.
        static::saving(function (CaptureSession $session): void {
            // Keep forever turned on or off, or moved to another project: a warning given before no longer counts
            // (retention warns again first).
            if ($session->exists && $session->isDirty(['keep_forever', 'client_id'])) {
                $session->retention_warned_at = null;
            }
            if ($session->client_id === null) {
                $session->filed_by = null;
            } elseif ($session->isDirty('client_id') && ! $session->isDirty('filed_by')) {
                $session->filed_by = self::FILED_BY_USER;
            }
            // Who doesn't say that a person picked the project (pickProject(), or `link_waits` of a new recording) filed it by
            // itself: no share link opens it before the yes (LinkYes).
            if ($session->client_id === null || $session->isPicked) {
                $session->link_waits = false;
            } elseif ($session->isDirty('client_id') && ($session->exists || ! array_key_exists('link_waits', $session->getAttributes()))) {
                $session->link_waits = true;
            }
            $session->isPicked = false;
        });
        // What a call agreed is agreed with one person. Filed under another one it is agreed no more: in the same transaction,
        // and at the moment its facts leave the old project, which show only while their call is filed there.
        static::updated(function (CaptureSession $session): void {
            [$from, $to] = [$session->getOriginal('client_id'), $session->client_id];
            if ($session->wasChanged('client_id')) {
                // Also of a call without a live window: a page can be made of every recording.
                ProjectFacts::callFiled($session);
            }
            // A contact or a rule files only what is in the Inbox: nobody said then whose call it is.
            $isMoved = $session->wasChanged('client_id') && ($to === null || $session->filed_by === self::FILED_BY_USER);
            $call = $isMoved ? MadadCall::acrossPeople()->whereKey($session->id)->lockForUpdate()->first() : null;
            if ($call === null) {
                return;
            }
            $leaves = static fn (string $file): bool => $to === null ? $file === $from : $file !== $to;
            // The call's own row follows, as another choice of the file: what still comes for the old one is refused.
            if ($call->client_id !== null && $leaves($call->client_id)) {
                $call->update(['client_id' => $to, 'file_version' => $call->file_version + 1]);
            } elseif ($to !== null || $call->client_id === null) {
                // The row keeps what it has, and the move is a choice all the same: a pick from before it is older.
                $call->forceFill(['file_chosen_ms' => (int) now()->getTimestampMs()])->save();
            }
            ProjectFacts::takeBackOfCall($session, in: $leaves);
        });
        // A delete (tombstone) erases the provider's copy at once; our own encrypted copy waits 48 hours in the undo
        // bin (B17), then RetentionPolicy::emptyBin() erases it. Both once the delete is saved: nobody waits at a locked row
        // for a speech company's answer, and a delete that is taken back has erased nothing.
        static::deleted(function (CaptureSession $session): void {
            if (! $session->isForceDeleting()) {
                DB::afterCommit(function () use ($session): void {
                    app(ProviderCopyEraser::class)->eraseFor($session);
                    $session->purgeUnfinished();
                });
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_device' => SourceDevice::class,
            'source_app' => SourceApp::class,
            'status' => SessionStatus::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_ms' => 'integer',
            'pauses' => 'array',
            'language_marks' => 'array',
            'reference_set_at' => 'datetime',
            'speaker_names' => 'array',
            'pinned' => 'boolean',
            'link_waits' => 'boolean',
            'title_auto' => 'boolean',
            'title_by_person' => 'boolean',
            'keep_forever' => 'boolean',
            'important' => 'boolean',
            'transcribe' => 'boolean',
            'media_erased_at' => 'datetime',
            'size_bytes' => 'integer',
            'audio_deleted_at' => 'datetime',
            'restored_at' => 'datetime',
            'retention_warned_at' => 'datetime',
        ];
    }
}

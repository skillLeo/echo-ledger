<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Resources\LibraryItemResource;
use App\Mail\ShareReceivedMail;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Recording;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Screen;
use App\Models\SentItem;
use App\Models\SessionMarker;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\Avatars;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\ChunkedUploadService;
use App\Services\Projects\ProjectTree;
use App\Services\Screens\ScreenStore;
use App\Services\Storage\RecordingFiles;
use App\Services\Storage\StorageMeter;
use App\Services\TranscriptEditor;
use App\Services\VoiceNames;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Support\EmailAddress;
use App\Support\UrduText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SplFileObject;
use Throwable;

/**
 * Sending to a teammate (docs/API.md "Sending to a teammate", since v1.5). A recording or a project is sent to
 * accounts on this server by email; each recipient finds it in Shared with me (and its recordings in the `shared`
 * smart folder), can play and read it but not change it, and can save a copy into their own workspace. This is the
 * one place content of one workspace is read for a person of another, and only what was sent to them: the sound of a
 * recording, never the file of a film somebody imported (givesFile()).
 */
final class Teammates
{
    public const MAX_RECIPIENTS = 20;

    /** @var list<string> encrypted files written by the save in progress */
    private array $written = [];

    public function __construct(private readonly ProjectTree $projects, private readonly ChunkedUploadService $uploads, private readonly ScreenStore $screens) {}

    /**
     * Sends a recording or a project to every email; a project with the list of the recordings it holds now. Sending the
     * same thing to someone again refreshes their item (new note, at the top of the list, today's recordings). Only a
     * confirmed account receives it: an address anyone could have typed into a profile is not a person yet.
     *
     * The answer is the number of addresses asked, whoever has an account, so this cannot be used to find out who does.
     *
     * @param  list<string>  $emails
     */
    public function send(User $sender, CaptureSession|Client $target, array $emails, ?string $note): int
    {
        $wanted = array_slice(array_values(array_unique(array_map(fn (string $e): string => EmailAddress::normalize($e), $emails))), 0, self::MAX_RECIPIENTS);
        // Only the accounts whose stored address is one asked for (User::sameAddress): the database may take other spellings for it.
        $people = User::query()->whereIn(DB::raw('LOWER(email)'), $wanted)->whereNotNull('email_verified_at')->get()
            ->filter(fn (User $person): bool => collect($wanted)->contains(fn (string $e): bool => User::sameAddress($person->email, $e)))->values();
        if ($people->isEmpty()) {
            return count($wanted);
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        $kind = $target instanceof Client ? 'project' : 'session';
        // Teammates of the workspace may see the person called (docs/API.md "Title from the person"); the audit log,
        // which support staff can read, never names them (outsideTitle).
        $title = mb_substr($target instanceof Client ? $target->name : $target->displayTitle(), 0, 200);
        $audited = mb_substr($target instanceof Client ? $target->name : $target->outsideTitle(), 0, 200);

        DB::transaction(function () use ($sender, $target, $people, $note, $kind, $title): void {
            // The same thing sent twice at once: one after the other, so each person has one item of it, and Stop sharing on
            // it takes all of their access away.
            // The people before it, shared, as the new item points at them (docs/runbooks/DATABASE_LOCKS.md).
            Workspace::query()->whereKey($target->workspace_id)->sharedLock()->value('id');
            User::query()->whereKey([$sender->id, ...$people->modelKeys()])->orderBy('id')->sharedLock()->pluck('id');
            $target->newQueryWithoutScopes()->whereKey($target->getKey())->lockForUpdate()->value('id');
            $held = $target instanceof Client ? $this->heldBy($target) : null;
            foreach ($people as $person) {
                $item = SentItem::query()->firstOrNew([
                    'to_user_id' => $person->id,
                    'kind' => $kind,
                    'capture_session_id' => $target instanceof CaptureSession ? $target->id : null,
                    'client_id' => $target instanceof Client ? $target->id : null,
                ]);
                $item->fill(['workspace_id' => $target->workspace_id, 'from_user_id' => $sender->id, 'session_ids' => $held, 'title' => $title, 'note' => $note, 'sent_at' => now()])->save();
                app(ActivityFeed::class)->sharedWithYou($person, ActivityFeed::line(':name sent you :title', ['name' => $sender->name, 'title' => $title]), $note ?? ActivityFeed::line('Open it in Shared with me.'), $target instanceof CaptureSession ? $target->id : null, $sender);
            }
        });
        // Since v1.5 each person also gets an email, and the sending is in the sender's audit log.
        foreach ($people as $person) {
            if (EmailPreferences::wants($person, EmailPreferences::SHARING)) {
                Mail::to($person->email)->locale($person->preferredLocale())->queue(new ShareReceivedMail($sender->name, $title, $kind === 'project', url('/app/shared-with-me'), $note, $sender->email));
            }
        }
        app(AuditLog::class)->record('sent_to_teammate', $sender->id, $target, 'Sent '.($kind === 'project' ? 'project ' : '').Str::limit($audited, 80, '…').' to '.self::whole($people->pluck('email')->all()));

        return count($wanted);
    }

    /**
     * As many of [$emails] as the log's line has room for, each of them whole, and how many more: an address that is cut is
     * not found when its account is erased (AccountEraser).
     *
     * @param  list<string>  $emails
     */
    private static function whole(array $emails): string
    {
        $named = [];
        foreach ($emails as $email) {
            if (mb_strlen(implode(', ', [...$named, $email])) > 140) {
                break;
            }
            $named[] = $email;
        }
        $more = count($emails) - count($named);

        return implode(' and ', array_filter([implode(', ', $named), $more === 0 ? '' : $more.($named === [] ? '' : ' more')]));
    }

    /**
     * What a project holds as a person it is sent to can open it: its maker's recordings in it and its subfolders, none
     * deleted or still being recorded.
     *
     * @return list<string>
     */
    private function heldBy(Client $project): array
    {
        return $this->inProject($project)->pluck('id')->all();
    }

    /** @return Builder<CaptureSession> */
    private function inProject(Client $project): Builder
    {
        return CaptureSession::acrossPeople()->where('user_id', $project->user_id)->whereIn('client_id', $this->projects->withDescendants($project))
            ->where('status', '!=', SessionStatus::Recording->value);
    }

    /** At most this many rows of everything the person sent (`GET /api/sent` with no recording or project). */
    public const SENT_LIMIT = 200;

    /**
     * What the person sent of a recording or a project in the workspace, newest first (`GET /api/sent`, the console's
     * Sent to); with neither, everything they sent there, the newest SENT_LIMIT (2.0.0-af, Shared › By me).
     *
     * @return Collection<int, SentItem>
     */
    public function sentOf(User $sender, int $workspaceId, ?string $sessionId, ?string $projectId): Collection
    {
        return SentItem::query()->where('from_user_id', $sender->id)->where('workspace_id', $workspaceId)
            ->when($sessionId !== null, fn (Builder $q) => $q->where('kind', 'session')->where('capture_session_id', $sessionId))
            ->when($projectId !== null, fn (Builder $q) => $q->where('kind', 'project')->where('client_id', $projectId))
            ->when($sessionId === null && $projectId === null, fn (Builder $q) => $q->limit(self::SENT_LIMIT))
            ->with('recipient')->orderByDesc('sent_at')->orderByDesc('id')->get();
    }

    /**
     * sentOf() for each of [$projectIds] at once (ProjectMembers::ofMany): the sends of those projects, newest first, in
     * one query with their recipients, however many projects there are.
     *
     * @param  list<string>  $projectIds
     * @return Collection<int, SentItem>
     */
    public function sentOfProjects(User $sender, int $workspaceId, array $projectIds): Collection
    {
        return SentItem::query()->where('from_user_id', $sender->id)->where('workspace_id', $workspaceId)
            ->where('kind', 'project')->whereIn('client_id', $projectIds)
            ->with('recipient')->orderByDesc('sent_at')->orderByDesc('id')->get();
    }

    /** One thing the person sent from the workspace, or null (someone else's or an unknown id: the same 404). */
    public function sentItem(User $sender, int $workspaceId, string $id): ?SentItem
    {
        $item = SentItem::query()->where('from_user_id', $sender->id)->where('workspace_id', $workspaceId)->find($id);

        return $item instanceof SentItem ? $item : null;
    }

    /** @return array<string, mixed> one row of `GET /api/sent` */
    public static function sentPayload(SentItem $item): array
    {
        return [
            'id' => $item->id,
            'kind' => $item->kind,
            // Since 2.0.0-l with the person's picture (null = initials).
            'to' => ['name' => $item->recipient->name, 'email' => $item->recipient->email, ...Avatars::of($item->recipient)],
            'title' => $item->title,
            'note' => $item->note,
            'sent_at' => $item->sent_at->toAtomString(),
            'saved_at' => $item->saved_at?->toAtomString(),
            // Since 2.0.0-af: what it is, for a list of everything sent (Shared › By me).
            'session_id' => $item->kind === 'session' ? $item->capture_session_id : null,
            'client_id' => $item->kind === 'project' ? $item->client_id : null,
        ];
    }

    /** Stop sharing: it leaves the person's list and they can no longer open it; a copy they saved stays theirs. */
    public function stopSharing(SentItem $item): void
    {
        $item->delete();
    }

    /**
     * What was sent to the person and is still there, newest first.
     *
     * @return Collection<int, SentItem>
     */
    public function received(User $person): Collection
    {
        return $this->receivedQuery($person)->with(['sender', 'captureSession', 'client'])->orderByDesc('sent_at')->orderByDesc('id')->get();
    }

    /** @return Builder<SentItem> */
    public function receivedQuery(User $person): Builder
    {
        return SentItem::query()->where('to_user_id', $person->id)
            ->where(fn (Builder $q) => $q->where(fn (Builder $p) => $p->where('kind', 'project')->whereHas('client'))
                ->orWhere(fn (Builder $s) => $s->where('kind', 'session')->whereHas('captureSession')));
    }

    /** One of the person's items, or null (someone else's or an unknown id: the same 404). */
    public function item(User $person, string $id): ?SentItem
    {
        $item = $this->received($person)->firstWhere('id', $id);

        return $item instanceof SentItem ? $item : null;
    }

    /**
     * Every recording the person may read because it was sent to them: sent on its own, or in a sent project or one
     * of its subfolders; not deleted and no longer recording. A project's are those its maker filed in it that are in
     * it still and were in it when it was sent: nothing filed later joins until it is sent again. Workspace scope does
     * not apply (the sender's workspace).
     *
     * @return Builder<CaptureSession>
     */
    public function sharedSessions(User $person): Builder
    {
        return $this->reachable(SentItem::query()->where('to_user_id', $person->id)->get(['kind', 'capture_session_id', 'client_id', 'session_ids']));
    }

    /**
     * The recordings of [$userId] reachable through what they sent to a teammate, on its own or in a project (STO-A:
     * retention keeps them the longer of their own period and the workspace's, and takes only their audio). Their own
     * sent items only, trashed recordings included.
     *
     * @return list<string>
     */
    public function sentSessionIdsOf(int $userId): array
    {
        $items = SentItem::query()->where('from_user_id', $userId)->get(['kind', 'capture_session_id', 'client_id', 'session_ids']);
        if ($items->isEmpty()) {
            return [];
        }

        return $this->reachable($items)->withTrashed()->pluck('id')->map(fn ($id): string => (string) $id)->all();
    }

    /**
     * The recordings [$items] reach: sent on their own, or held by a sent project (or one of its subfolders) when it
     * was sent and in it still.
     *
     * @param  Collection<int, SentItem>  $items
     * @return Builder<CaptureSession>
     */
    private function reachable(Collection $items): Builder
    {
        $sessionIds = $items->where('kind', 'session')->pluck('capture_session_id')->filter()->values()->all();
        $projects = Client::acrossPeople()->whereIn('id', $items->where('kind', 'project')->pluck('client_id')->filter())->get()->keyBy('id');
        // Every tree the sent projects sit in, read once (not once per project): this runs on every console page.
        $trees = $this->projects->treesOf($projects->values()->all());
        // One condition per sent project: a recording moved between two of them is in neither one's list and tree at once.
        $sent = [];
        foreach ($items->where('kind', 'project') as $item) {
            $project = $projects->get($item->client_id);
            if ($project instanceof Client) {
                $folders = [$project->id, ...ProjectTree::below($project->id, $trees[$project->workspace_id][$project->user_id] ?? [])];
                $sent[] = [$project->user_id, $folders, $item->session_ids ?? []];
            }
        }

        return CaptureSession::acrossPeople()
            ->where(function (Builder $q) use ($sessionIds, $sent): void {
                $q->whereIn('id', $sessionIds);
                foreach ($sent as [$maker, $folders, $held]) {
                    $q->orWhere(fn (Builder $p) => $p->where('user_id', $maker)->whereIn('client_id', $folders)->whereIn('id', $held));
                }
            })
            ->where('status', '!=', SessionStatus::Recording->value);
    }

    public function sharedCount(User $person): int
    {
        return $this->sharedSessions($person)->count();
    }

    /** A recording sent to the person, as they may read it (no project or device of the sender shown), or null. */
    public function readable(User $person, string $id): ?CaptureSession
    {
        $session = $this->sharedSessions($person)->find($id);

        return $session instanceof CaptureSession ? self::readOnly($session) : null;
    }

    /**
     * Whether [$userId] gets the stored file of [$recording], one of [$session]: always of a recording of their own, and of
     * one that was sent to them only when it holds sound and nothing else, as through a share link (SoundOnly). An
     * imported film has its pictures, its place and its camera in it, and the sound cannot be taken out of it here.
     */
    public static function givesFile(CaptureSession $session, Recording $recording, int $userId): bool
    {
        return (int) $session->user_id === $userId || SoundOnly::of($recording);
    }

    /** Whether [$item]'s recording comes to [$person] without its audio: the file is there, and no sound that they get. */
    public static function withoutAudio(SentItem $item, User $person): bool
    {
        $session = $item->captureSession;
        $primary = $session?->recordings()->where('role', RecordingRole::Primary->value)->first();

        return $session instanceof CaptureSession && $primary instanceof Recording && $primary->isReady() && ! self::givesFile($session, $primary, $person->id);
    }

    /** Whether there is nothing of [$item]'s recording to copy yet: it comes without its audio, and its transcript is not finished. */
    public static function nothingToSave(SentItem $item, User $person): bool
    {
        return self::withoutAudio($item, $person)
            && $item->captureSession?->finalTranscript()->where('status', TranscriptStatus::Completed->value)->doesntExist() === true;
    }

    /** The sender's project and device are theirs: a received recording is shown in no project, from no device. */
    public static function readOnly(CaptureSession $session): CaptureSession
    {
        $session->setRelation('client', null)->setRelation('device', null);

        return $session;
    }

    /**
     * Saves a copy into the workspace: a recording with its audio (encrypted again under the copy's id), final
     * transcript, views, bookmarks and screen moments, in the Inbox; a project with its subfolders and their
     * recordings, at the top. `507 storage_full` (since STO-B) when the copy does not fit the person's storage. The copy is independent
     * of the original. A film (givesFile()) is copied without its file: its transcript is what there is to keep. Before that
     * is finished a project's copy leaves the film out and `left_out` says how many; `409 nothing_to_export` when nothing
     * else is there.
     *
     * @return array{session_id: string}|array{client_id: string, left_out: int}
     */
    public function save(User $person, int $workspaceId, SentItem $item): array
    {
        // Since v1.5 a viewer opens what was sent to them but keeps no library: `403 not_allowed`.
        app(Workspaces::class)->assertCanRecord($person, $workspaceId);
        $this->written = [];
        // Looking into a file decrypts it, so all of them are looked into before anything is locked.
        $sent = $this->sessionsOf($item);
        $looked = $this->lookInto($this->storedFilesOf($sent), $sent, $person);
        try {
            $result = DB::transaction(function () use ($person, $workspaceId, $item, $looked): array {
                // One copy at a time in the workspace, with its projects' other changes waiting: two saves at once
                // cannot both pass the plan's storage, and copied folders take names that are free (ProjectTree::place).
                ProjectTree::lock($workspaceId);
                User::query()->whereKey($person->id)->lockForUpdate()->value('id');
                // As it is now: the sender may have stopped sharing it, and then nothing of it is copied any more.
                $now = SentItem::query()->whereKey($item->id)->where('to_user_id', $person->id)->lockForUpdate()->first();
                if ($now === null) {
                    throw new ApiError(404, 'not_found', 'This recording is no longer available.');
                }
                // The person's storage with every copy saved until now in it.
                app(StorageMeter::class)->settleLocked($person->id);
                $project = $now->kind === 'project' && $now->client !== null;
                $sessions = $this->sessionsOf($now);
                $stored = $this->storedFilesOf($sessions);
                // What came into it since then is looked into now.
                $looked += $this->lookInto($stored->reject(fn (Recording $r): bool => isset($looked[$r->id])), $sessions, $person);
                $files = $stored->filter(fn (Recording $r): bool => $looked[$r->id] === true);
                $nothing = $this->withNothingToCopy($stored, $files);
                $answer = fn (string $id): array => $project ? ['client_id' => $id, 'left_out' => count($nothing)] : ['session_id' => $id];
                // Save sent twice (a second tap, an app that waited too long): the copy made meanwhile is the answer.
                if ($now->saved_id !== null && $now->saved_id !== $item->saved_id) {
                    return $answer((string) $now->saved_id);
                }
                foreach ($stored as $recording) {
                    if ($looked[$recording->id] instanceof Throwable) {
                        throw $looked[$recording->id];
                    }
                }
                if ($nothing !== [] && count($nothing) === $sessions->count()) {
                    throw new ApiError(409, 'nothing_to_export', $project ? 'None of these recordings has a finished transcript.' : 'The transcript is not ready yet.');
                }
                $sessions = $sessions->except($nothing);
                // The audio and, since v1.5, the screen moments: the copy takes as much room as what it has of the original. A
                // recording reading its maker's stored copy of the same file (STO-E) counts 0 for them, but the copy stores a
                // file of its own.
                $bytes = (int) $files->sum(fn (Recording $r): int => (int) ($r->stored_size_bytes > 0 ? $r->stored_size_bytes : $r->declared_size_bytes))
                    + (int) Screen::query()->withoutGlobalScope(WorkspaceScope::class)->whereIn('capture_session_id', $sessions->modelKeys())->sum(DB::raw('COALESCE(stored_bytes, bytes)'));
                app(PlanLimits::class)->assertStorage($workspaceId, $bytes, $person->id);
                if ($project) {
                    $folders = $this->copyTree($now->client, null, $workspaceId, $person);
                    foreach ($sessions as $session) {
                        $this->copySession($session, $files, $workspaceId, $person, $folders[$session->client_id] ?? null);
                    }
                    $id = $folders[$now->client->id];
                } else {
                    $session = $sessions->first();
                    if (! $session instanceof CaptureSession) {
                        throw new ApiError(404, 'not_found', 'This recording is no longer available.');
                    }
                    $id = $this->copySession($session, $files, $workspaceId, $person, null)->id;
                }
                // With the copy, so whoever waits at the lock finds it: the one id of the copy, a project's or a recording's.
                $item->forceFill(['saved_at' => now(), 'saved_id' => $id])->save();

                return $answer($id);
            });
        } catch (Throwable $e) {
            // The rows were rolled back: the encrypted copies already written must not stay behind.
            app(RecordingFiles::class)->erase($this->writtenFiles());
            throw $e;
        }

        return $result;
    }

    /**
     * The recordings a copy of [$item] is made of: the one that was sent, or those of the project that were in it then.
     *
     * @return Collection<int, CaptureSession>
     */
    private function sessionsOf(SentItem $item): Collection
    {
        return $item->kind === 'project' && $item->client !== null
            ? $this->inProject($item->client)->whereIn('id', $item->session_ids ?? [])->get()
            : CaptureSession::acrossPeople()->whereKey($item->capture_session_id)->get();
    }

    /**
     * @param  Collection<int, CaptureSession>  $sessions
     * @return Collection<int, Recording>
     */
    private function storedFilesOf(Collection $sessions): Collection
    {
        return Recording::query()->whereIn('capture_session_id', $sessions->modelKeys())->orderBy('id')->get()->filter(fn (Recording $r): bool => $r->isReady());
    }

    /**
     * Whether a copy for [$person] has each of [$files], by its id: as givesFile(), but a "no" is looked at once more.
     * SoundOnly::of() also says no of a file that could not be read just now, and a copy is for good: of such a file this has
     * what went wrong, which ends the save, as ever, so no copy is made without its sound for that.
     *
     * @param  Collection<int, Recording>  $files
     * @param  Collection<int, CaptureSession>  $sessions  theirs
     * @return array<string, bool|Throwable>
     */
    private function lookInto(Collection $files, Collection $sessions, User $person): array
    {
        $looked = [];
        foreach ($files as $file) {
            $plain = null;
            try {
                $looked[$file->id] = self::givesFile($sessions->findOrFail($file->capture_session_id), $file, $person->id)
                    || SoundOnly::in(new SplFileObject($plain = $this->uploads->decryptToTemp($file), 'rb'));
            } catch (Throwable $e) {
                $looked[$file->id] = $e;
            } finally {
                if ($plain !== null) {
                    @unlink($plain);
                }
            }
        }

        return $looked;
    }

    /**
     * The recordings of [$stored] that a copy with [$files] of them would have nothing of: a film whose transcript is not
     * finished can neither be heard nor read.
     *
     * @param  Collection<int, Recording>  $stored
     * @param  Collection<int, Recording>  $files
     * @return list<string>
     */
    private function withNothingToCopy(Collection $stored, Collection $files): array
    {
        $films = $stored->pluck('capture_session_id')->diff($files->pluck('capture_session_id'))->unique();
        $read = Transcript::query()->whereIn('capture_session_id', $films)->where('kind', TranscriptKind::Final->value)
            ->where('status', TranscriptStatus::Completed->value)->pluck('capture_session_id');

        return array_values($films->diff($read)->all());
    }

    /** @return list<string> the encrypted files the save in progress has written */
    private function writtenFiles(): array
    {
        return $this->written;
    }

    /**
     * Copies a project and its subfolders (names, colours, avatars, languages) into the workspace.
     *
     * @param  array<string, string>  $map  the folders copied so far: a folder is copied once, even from a tree with a loop
     * @return array<string, string> original project id → its copy's id
     */
    private function copyTree(Client $project, ?string $parentId, int $workspaceId, User $person, array $map = []): array
    {
        $copy = Client::acrossPeople()->create([
            'workspace_id' => $workspaceId,
            'user_id' => $person->id,
            'parent_id' => $parentId,
            'name' => $this->projects->freeName($workspaceId, $parentId, $project->name, null, $person->id),
            'color' => $project->color,
            'avatar' => $project->avatar,
            'language' => $project->language,
        ]);
        $map[$project->id] = $copy->id;
        foreach (Client::acrossPeople()->where('parent_id', $project->id)->orderBy('name')->get() as $child) {
            if (! isset($map[$child->id])) {
                $map = $this->copyTree($child, $copy->id, $workspaceId, $person, $map);
            }
        }

        return $map;
    }

    /** @param  Collection<int, Recording>  $files  every stored file the save copies, this recording's among them */
    private function copySession(CaptureSession $original, Collection $files, int $workspaceId, User $person, ?string $clientId): CaptureSession
    {
        $project = $original->client_id !== null ? Client::acrossPeople()->find($original->client_id) : null;
        $copy = new CaptureSession([
            'workspace_id' => $workspaceId,
            'user_id' => $person->id,
            'device_id' => null,
            'client_id' => $clientId,
            'link_waits' => false, // the person saved it into a project of their own
            'origin' => CaptureSession::ORIGIN_SAVED,
            'client_ref' => (string) Str::uuid(),
            'source_device' => $original->source_device,
            'source_app' => $original->source_app,
            // A recording in one room stays one: a re-run of its transcript tells its speakers apart (REC-02).
            'recording_mode' => $original->recording_mode,
            // The stored title and its kind (since 2.0.0-k): the copy works out "Call with …" from the caller fields itself.
            'title' => $original->title,
            'title_auto' => $original->title_auto,
            'language' => $original->language,
            'started_at' => $original->started_at,
            'ended_at' => $original->ended_at,
            'duration_ms' => $original->duration_ms,
            'pauses' => $original->pauses,
            'language_marks' => $original->language_marks,
            // The names the sender saw, their own among them.
            'speaker_names' => app(TranscriptEditor::class)->speakerNames((clone $original)->setRelation('client', $project)) ?: null,
            // An audio-only recording stays audio only in the copy (no transcript to copy; transcribed when asked).
            'status' => $original->status === SessionStatus::AudioOnly ? SessionStatus::AudioOnly : SessionStatus::Completed,
            'transcribe' => $original->status !== SessionStatus::AudioOnly,
            'final_provider' => $original->final_provider,
        ]);
        $copy->forceFill(['title_by_person' => $original->title_by_person, 'caller_name' => $original->caller_name, 'caller_number' => $original->caller_number, 'caller_source' => $original->caller_source]);
        $copy->save();

        foreach ($files->where('capture_session_id', $original->id) as $recording) {
            $plain = $this->uploads->decryptToTemp($recording);
            try {
                $twin = $copy->recordings()->create([
                    'role' => $recording->role, 'mime' => $recording->mime, 'codec' => $recording->codec, 'channels' => $recording->channels,
                    'sample_rate' => $recording->sample_rate, 'duration_ms' => $recording->duration_ms,
                    'declared_size_bytes' => $recording->declared_size_bytes, 'sha256' => $recording->sha256,
                    'chunk_size_bytes' => $recording->chunk_size_bytes, 'total_chunks' => $recording->total_chunks,
                    'received_chunks' => range(0, max(0, $recording->total_chunks - 1)), 'upload_status' => $recording->upload_status,
                ]);
                $this->uploads->storeEncrypted($twin, $plain);
                $this->written[] = (string) $twin->stored_path;
            } finally {
                @unlink($plain);
            }
        }

        $final = $original->transcripts()->where('kind', TranscriptKind::Final->value)->where('status', TranscriptStatus::Completed->value)->first();
        if ($final instanceof Transcript) {
            // The names that wait for an answer are the sender's.
            $meta = VoiceNames::without($final->meta ?? []);
            // Suggested fixes came from the sender's project vocabulary; the views are the copy's to keep.
            unset($meta['suggestions']);
            $transcript = new Transcript([
                'capture_session_id' => $copy->id, 'kind' => TranscriptKind::Final, 'provider' => $final->provider, 'status' => TranscriptStatus::Completed,
                'language' => $final->language, 'text' => $final->text, 'segments' => $final->segments, 'meta' => $meta === [] ? null : $meta,
                'completed_at' => $final->completed_at ?? now(),
            ]);
            $transcript->forceFill(['search_text' => $final->text === null ? null : UrduText::fold($final->searchable())]);
            // No "Transcript ready" for a copy (the model events would post one), so it is written without them.
            Transcript::withoutEvents(fn (): bool => $transcript->save());
        }
        foreach ($original->markers()->get() as $marker) {
            SessionMarker::query()->create(['capture_session_id' => $copy->id, 'at_ms' => $marker->at_ms, 'tag' => $marker->tag, 'note' => $marker->note, 'source' => $marker->source]);
        }
        // Screen moments (v1.5): each picture encrypted again under the copy's own screen.
        foreach (ScreenStore::ordered($original->id)->get() as $screen) {
            array_push($this->written, ...$this->screens->copy($screen, $copy));
        }

        return $copy;
    }

    /**
     * The items as GET /api/shared-with-me lists them. What they show is read for all of them at once (not per item),
     * and past the workspace scope: the recordings and projects are in the senders' workspaces.
     *
     * @param  Collection<int, SentItem>  $items
     * @param  callable(CaptureSession): array<string, mixed>  $sessionPayload  a recording as a library item
     * @return list<array<string, mixed>>
     */
    public function payloads(Collection $items, callable $sessionPayload): array
    {
        $items->loadMissing(['captureSession.transcripts', 'captureSession.markers:id,capture_session_id,tag,at_ms', 'captureSession.labels']);
        // Since v1.5 each recording's screen_count, counted for all of them at once; since 2.0.0-p whether an upload of it
        // failed (its `facets.status`), for all of them at once too.
        $sessions = (new Collection($items->pluck('captureSession')->whereInstanceOf(CaptureSession::class)->values()->all()))->loadCount('screens');
        // Since 2.0.0-p also when its latest upload began (`processing_since`).
        LibraryItemResource::loadUploadState($sessions);
        /** @var Collection<int, Client> $projects */
        $projects = new Collection($items->where('kind', 'project')->pluck('client')->filter()->unique('id')->values()->all());
        $projects->loadCount('keyterms');
        $counts = $this->projectCounts($projects, $items->where('kind', 'project')->mapWithKeys(fn (SentItem $item): array => [(string) $item->client_id => $item->session_ids ?? []])->all());

        return array_values($items->map(function (SentItem $item) use ($sessionPayload, $projects, $counts): array {
            $client = $item->kind === 'project' && $item->client !== null ? $projects->find($item->client->id) : null;
            $session = $item->kind === 'session' ? $item->captureSession : null;

            return [
                'id' => $item->id,
                'kind' => $item->kind,
                'from' => ['name' => $item->sender->name, 'email' => $item->sender->email, ...Avatars::of($item->sender)],
                'note' => $item->note,
                'title' => $item->title,
                'sent_at' => $item->sent_at->toAtomString(),
                'saved_at' => $item->saved_at?->toAtomString(),
                'session' => $session !== null ? $sessionPayload(self::readOnly($session)) : null,
                // A sent project as the recipient sees it: its own counts, none of the sender's tree around it.
                'client' => $client instanceof Client ? [
                    ...ConfigController::clientPayload($client->setAttribute('capture_sessions_count', $counts[$client->id]['direct'])),
                    // Since 2.0.0-cd: its look comes along, not its maker's description, files' count or last activity.
                    'description' => null,
                    'parent_id' => null,
                    'path' => [],
                    'children_count' => $counts[$client->id]['children'],
                    'nested_session_count' => $counts[$client->id]['nested'],
                ] : null,
            ];
        })->all());
    }

    /**
     * Each project's subfolders and its recordings, directly in it and with its subfolders', counted as the recipient
     * can open them (in it still, and when it was sent, and not being recorded): one query for the tree of each
     * workspace, one for the counts.
     *
     * @param  Collection<int, Client>  $projects
     * @param  array<string, list<string>>  $held  each project's list of when it was sent
     * @return array<string, array{children: int, direct: int, nested: int}>
     */
    private function projectCounts(Collection $projects, array $held): array
    {
        $trees = [];
        // One tree per maker in a workspace (since v1.5 projects are private to whoever made them).
        foreach ($projects->groupBy(fn (Client $p): string => $p->workspace_id.':'.$p->user_id) as $inWorkspace) {
            $first = $inWorkspace->first();
            $parents = $this->projects->parents($first->workspace_id, $first->user_id);
            foreach ($inWorkspace as $project) {
                $trees[$project->id] = ['ids' => [$project->id, ...ProjectTree::below($project->id, $parents)],
                    'children' => count(array_filter($parents, fn (?string $parent): bool => $parent === $project->id))];
            }
        }
        $ids = array_values(array_unique(array_merge([], ...array_column($trees, 'ids'))));
        $folderOf = $ids === [] ? [] : CaptureSession::acrossPeople()->whereIn('client_id', $ids)->whereIn('id', array_values(array_unique(array_merge([], ...array_values($held)))))
            ->where('status', '!=', SessionStatus::Recording->value)->pluck('client_id', 'id')->all();

        $counts = [];
        foreach ($trees as $id => $tree) {
            $perFolder = array_count_values(array_intersect_key($folderOf, array_flip($held[$id] ?? [])));
            $counts[$id] = [
                'children' => $tree['children'],
                'direct' => $perFolder[$id] ?? 0,
                'nested' => array_sum(array_map(fn (string $folder): int => $perFolder[$folder] ?? 0, $tree['ids'])),
            ];
        }

        return $counts;
    }

    /** Takes an item off the person's list; the sender's recording or project stays. */
    public function remove(SentItem $item): void
    {
        $item->delete();
    }
}

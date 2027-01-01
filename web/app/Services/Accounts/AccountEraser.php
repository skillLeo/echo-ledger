<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Enums\WorkspaceRole;
use App\Models\AccountExport;
use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\CallDeclinedOffer;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\Device;
use App\Models\LabelColor;
use App\Models\LabelList;
use App\Models\LabelListUndo;
use App\Models\RequestLink;
use App\Models\RequestUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\AiExport\AiExports;
use App\Services\Assist\AssistPrepWork;
use App\Services\AuditLog;
use App\Services\Connector\ConnectedApps;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Projects\ProjectTree;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\RecordingFiles;
use App\Services\WebSessions;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * Erases an account at the end of its 7-day grace (since v1.5, `echoledger:erase-accounts`): its recordings in every
 * workspace with their audio, transcripts and screens (CaptureSession::purgeMedia(), so the encrypted files go too),
 * its projects with their files (ProjectTree::delete(), which moves anyone else's recordings in them to the Inbox),
 * the files it added to teammates' projects, its request links, exports, devices and tokens, its console sessions,
 * its profile picture (since 2.0.0-l), its Live Assist (since v1.9: settings, preps, sessions with every word, reports and usage, in every workspace);
 * every workspace only it belongs to with everything still in it; what other people still have of it (ErasedPeople); then the account.
 * Workspace rows are deleted only once they are empty, never to let foreign
 * keys cascade over encrypted files. Provider copies were erased when the recordings were transcribed or deleted; a
 * live recording is deleted first so ProviderCopyEraser runs for it too. Safe to run again after a failure.
 */
final class AccountEraser
{
    public function __construct(
        private readonly ProjectTree $projects,
        private readonly RequestLinks $requestLinks,
        private readonly Workspaces $workspaces,
        private readonly AuditLog $audit,
    ) {}

    /** @return array{recordings: int, projects: int, workspaces: int} */
    public function erase(User $user): array
    {
        // Since v1.8 P6.3: the invitations they sent and nobody used (their invite links too), and those waiting for
        // their address: nobody joins on the word of an account that is gone. First of all, because erasing takes a
        // while: somebody who joined after the next lines would lose the workspace, with what they had put into it.
        WorkspaceInvitation::query()->whereNull('accepted_at')->where(fn ($q) => $q->where('invited_by', $user->id)->orWhere('email', $user->email))->delete();
        WorkspaceInviteLink::query()->where('created_by', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $this->handOverTeams($user);
        $solo = $this->soloWorkspaces($user);

        $recordings = 0;
        CaptureSession::withTrashed()->withoutGlobalScopes()
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))
            ->chunkById(100, function (Collection $sessions) use (&$recordings): void {
                foreach ($sessions as $session) {
                    /** @var CaptureSession $session */
                    if (! $session->trashed()) {
                        $session->delete(); // erases the provider's copy, as every delete does
                    }
                    $session->purgeMedia();
                    $session->forceDelete();
                    $recordings++;
                }
            });

        $projects = 0;
        $clients = Client::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->pluck('id');
        foreach ($clients as $id) {
            $client = Client::query()->withoutGlobalScopes()->find($id);
            if ($client instanceof Client) {
                $this->projects->delete($client);
                $projects++;
            }
        }

        // Files they added to a teammate's project. Their rows would go with the account by its foreign key and leave
        // the encrypted originals on the disk, so each goes here, file first.
        ClientFile::query()->withoutGlobalScopes()->where('user_id', $user->id)->lazyById(100)
            ->each(function (ClientFile $file): void {
                self::deleteFile($file->path);
                $file->delete();
            });

        RequestLink::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->get()
            ->each(function (RequestLink $link): void {
                RequestUpload::query()->where('request_link_id', $link->id)->where('status', 'uploading')->get()
                    ->each(fn (RequestUpload $upload) => $this->requestLinks->abandon($upload));
                $this->requestLinks->eraseHeld($link);
                $link->delete();
            });

        AccountExport::query()->where('user_id', $user->id)->get()->each(function (AccountExport $export): void {
            self::deleteFile($export->path);
            $export->delete();
        });
        // Since 2.1 (AIX-01): For AI exports of large recordings, their encrypted files first.
        app(AiExports::class)->removeAllOf($user->id);

        // Payment receipts (v1.7): their rows go with the account by its foreign key; the encrypted files go first.
        $proofs = app(PaymentProofs::class);
        // The requests go too: what staff did not hear yet of one that may have been paid for, they hear now.
        $proofs->tellOfDeletion($user, goesNow: true);
        $proofs->eraseFilesOf(userId: $user->id);
        // Since 2.0.0-l: the profile picture's stored copies.
        app(Avatars::class)->eraseFilesOf($user);
        foreach ($solo as $workspaceId) {
            $proofs->eraseFilesOf(workspaceId: $workspaceId);
        }

        // Since 2.0.0-i: their label colours (the foreign keys would take them with the account too).
        LabelColor::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->delete();
        // Since 2.0.0-m: their lists; since 2.0.0-ce what a deleted one took away, kept a minute for Undo.
        LabelList::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->delete();
        LabelListUndo::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->delete();
        // Since 2.0.0-w: their call rules, with the numbers and names of the people in them (the account's own column
        // goes with the row).
        CallRule::query()->where('user_id', $user->id)->delete();
        // Since 2.0.0-x: the offers they turned down, with the numbers and names in them.
        CallDeclinedOffer::query()->where('user_id', $user->id)->delete();
        // PR-H08: their ratings and reports of AI answers, with the answers' text (the foreign key would take them too).
        AiFeedback::query()->where('user_id', $user->id)->delete();
        // PR-H09: what they wrote with Send feedback (the foreign key would take it too).
        AppFeedback::query()->where('user_id', $user->id)->delete();

        // Since v1.9: Live Assist, in every workspace, deleted sessions too: every line, suggestion, report, fact,
        // summary and usage row, every prep with its documents' links, and the memory lines its reports added.
        $assist = AssistSession::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id)->pluck('id');
        foreach ($assist->chunk(500) as $ids) {
            AssistTurn::query()->whereIn('assist_session_id', $ids)->delete();
            AssistSuggestion::query()->whereIn('assist_session_id', $ids)->delete();
            AssistUsage::query()->whereIn('assist_session_id', $ids)->delete();
            ClientMemoryItem::query()->withoutGlobalScopes()->whereIn('assist_session_id', $ids)->delete();
            AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereIn('id', $ids)->forceDelete();
        }
        $this->eraseAssistPreps($user);

        $devices = Device::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('workspace_id', $solo))->get();
        // The audit log forgets them before they go, so a run that stops after this still finds them when it runs again.
        $this->forgetDevicesInAudit($devices->modelKeys());
        $devices->each(fn (Device $device) => $device->delete());

        // Only empty rows are left in them now (members, plans' usage rows, settings of the workspace).
        $solo = array_values(array_filter($solo, fn (int $id): bool => $this->deleteEmptyWorkspace($id, $user)));
        // The teams go on without them, one that somebody came into meanwhile too.
        $this->handOverTeams($user);
        foreach ($user->workspaces()->get() as $team) {
            $this->workspaces->removeMember($team, $user);
        }

        if (WebSessions::available()) {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        $user->notifications()->delete();
        // What others have of them: items in their bells, and the rows that name the address.
        app(ErasedPeople::class)->forget($user);
        // The connector's tables have no foreign key to the account: every token and code of the person ends here.
        app(ConnectedApps::class)->disconnectAll($user);
        $this->anonymiseAuditTrail($user);
        $id = $user->id;
        $user->delete();
        $this->audit->record('account_erased', null, null, "Account #{$id} erased after its 7 days", ['recordings' => $recordings, 'projects' => $projects, 'workspaces' => count($solo)]);

        return ['recordings' => $recordings, 'projects' => $projects, 'workspaces' => count($solo)];
    }

    /**
     * The audit log keeps what happened and when, not who: the person's own entries lose the account, device, address,
     * browser, subject and details, so the foreign key no longer takes them with the account; and any entry that names
     * them (their account as its subject, or their whole address in its summary or details) shows the event's name in
     * place of its summary, without details. Safe to run again.
     */
    private function anonymiseAuditTrail(User $user): void
    {
        $own = AuditEvent::query()->where('user_id', $user->id)->pluck('id');
        $addresses = ErasedPeople::addressesOf($user);
        // LIKE finds candidates on every database ("_" in an address matches any character); namesAddress() keeps
        // those that name the whole address, so erasing n@example.test leaves john@example.test's entries alone.
        $named = AuditEvent::query()
            ->where(fn ($q) => $q->where('subject_type', 'user')->where('subject_id', (string) $user->id))
            ->orWhere(fn ($q) => collect($addresses)->each(fn (string $email) => $q->orWhere('summary', 'like', '%'.$email.'%')->orWhere('meta', 'like', '%'.$email.'%')))
            ->get(['id', 'subject_type', 'subject_id', 'summary', 'meta'])
            ->filter(fn (AuditEvent $e): bool => $e->subject_type === 'user' && $e->subject_id === (string) $user->id
                || collect($addresses)->contains(fn (string $email): bool => self::namesAddress($e->summary, $email)
                    || self::namesAddress((string) json_encode($e->meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $email)))
            ->pluck('id');

        $this->showEventNames($own->merge($named)->unique());
        foreach ($named->chunk(500) as $ids) {
            AuditEvent::query()->whereIn('id', $ids)->where('subject_type', 'user')->where('subject_id', (string) $user->id)->update(['subject_id' => null]);
        }
        // Their own entries keep the event and one random id, the same on each, so they still read as one account's;
        // model:prune deletes them AuditEvent::ERASED_KEEP_DAYS after this.
        $erased = (string) json_encode(['erased' => bin2hex(random_bytes(8)), 'erased_at' => now()->utc()->format('Y-m-d H:i:s')]);
        foreach ($own->chunk(500) as $ids) {
            AuditEvent::query()->whereIn('id', $ids)->update(['user_id' => null, 'device_id' => null, 'subject_id' => null, 'ip' => null, 'user_agent' => null, 'meta' => $erased]);
        }
    }

    /**
     * Entries made from the person's devices lose the device, address and browser, whoever's entries they are. That an admin
     * signed one of them out shows the event's name: a device's name often holds its person's.
     *
     * @param  array<int, mixed>  $devices
     */
    private function forgetDevicesInAudit(array $devices): void
    {
        foreach (array_chunk(array_map('strval', $devices), 500) as $chunk) {
            AuditEvent::query()->whereIn('device_id', $chunk)->update(['device_id' => null, 'ip' => null, 'user_agent' => null]);
            $signedOut = AuditEvent::query()->where('event', 'device_signed_out')->where('subject_type', 'device')->whereIn('subject_id', $chunk)->pluck('id');
            $this->showEventNames($signedOut);
            $signedOut->chunk(500)->each(fn (SupportCollection $ids) => AuditEvent::query()->whereIn('id', $ids)->update(['subject_id' => null]));
        }
    }

    /**
     * Entries about the workspaces only the person used show the event's name, without details.
     *
     * @param  list<int>  $solo
     */
    private function forgetWorkspacesInAudit(array $solo): void
    {
        $this->showEventNames(AuditEvent::query()->where('subject_type', 'workspace')->whereIn('subject_id', array_map('strval', $solo))->pluck('id'));
    }

    /** @param  SupportCollection<int, mixed>  $ids */
    private function showEventNames(SupportCollection $ids): void
    {
        foreach ($ids->chunk(500) as $chunk) {
            foreach (AuditEvent::query()->whereIn('id', $chunk)->distinct()->pluck('event') as $event) {
                AuditEvent::query()->whereIn('id', $chunk)->where('event', $event)->update(['summary' => AuditLog::label((string) $event), 'meta' => null]);
            }
        }
    }

    /** Whether [$text] names [$email] as a whole address: "n@example.test" is not in "john@example.test" or "n@example.testing". */
    public static function namesAddress(string $text, string $email): bool
    {
        return preg_match('/(?<![A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-])'.preg_quote($email, '/').'(?![A-Za-z0-9-]|\.[A-Za-z0-9])/iu', $text) === 1;
    }

    /**
     * A workspace the account owns alone keeps an owner: the member who joined first becomes one. (Deleting is refused
     * while the account owns a team; this covers members who joined during the 7 days.)
     */
    private function handOverTeams(User $user): void
    {
        foreach ($user->workspaces()->wherePivot('role', WorkspaceRole::Owner->value)->get() as $workspace) {
            $heir = $this->workspaces->ownerAfter($workspace, $user);
            if ($heir !== null) {
                $this->audit->record('role_changed', $heir, $workspace, "Became an owner of {$workspace->name}: its owner's account was deleted");
            }
        }
    }

    /** @return list<int> the workspaces nobody else belongs to */
    private function soloWorkspaces(User $user): array
    {
        return $user->workspaces()->get()
            ->filter(fn (Workspace $w): bool => ! DB::table('workspace_user')->where('workspace_id', $w->id)->where('user_id', '!=', $user->id)->exists())
            ->map(fn (Workspace $w): int => $w->id)->values()->all();
    }

    /**
     * Whether the workspace is gone. It stays when somebody else is in it by now: joining locks its row too, so nobody
     * comes in between the look and the delete.
     */
    private function deleteEmptyWorkspace(int $id, User $user): bool
    {
        return DB::transaction(function () use ($id, $user): bool {
            $workspace = Workspace::query()->whereKey($id)->lockForUpdate()->first();
            if ($workspace !== null && DB::table('workspace_user')->where('workspace_id', $id)->where('user_id', '!=', $user->id)->exists()) {
                return false;
            }
            $this->forgetWorkspacesInAudit([$id]);
            $workspace?->delete();

            return true;
        });
    }

    private static function deleteFile(?string $path): void
    {
        app(RecordingFiles::class)->erase($path);
    }

    /** Every prep of [$user] with its documents' links, its bubbles and their originals, and the saved CVs (since 1.9.0-t). */
    public function eraseAssistPreps(User $user): void
    {
        app(AssistPrepWork::class)->eraseAllOf($user);
    }
}

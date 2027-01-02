<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Enums\WorkspaceRole;
use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AuditEvent;
use App\Models\CallDeclinedOffer;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreementLink;
use App\Models\ClientContact;
use App\Models\ClientFile;
use App\Models\ClientKeyterm;
use App\Models\ClientMemoryItem;
use App\Models\Device;
use App\Models\FilingRule;
use App\Models\LabelList;
use App\Models\LabelListUndo;
use App\Models\Passkey;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\SavedView;
use App\Models\Screen;
use App\Models\SentItem;
use App\Models\SessionMarker;
use App\Models\ShareLink;
use App\Models\UpgradeRequestProof;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Models\WorkspaceMember;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\Avatars;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\CallRules;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\TranscriptionKeys;
use App\Services\Library\SavedViews;
use App\Services\Lists\LabelLists;
use App\Services\Madad\ProjectFacts;
use App\Services\Projects\FilingRules;
use App\Services\Projects\ProjectTree;
use App\Services\Screens\ScreenStore;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Sharing\Teammates;
use App\Services\Storage\AudioBin;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Everything that can be deleted for good, ended or taken back, and how a restored copy gets there again: each kind once,
 * in all(), with the app's own eraser. Most lines are written when the model tells of it; the few places that delete by a
 * bulk query, or where a row goes without its content going, write theirs themselves (DeletionList::note()).
 *
 * Something new that people can delete, end or take back is one entry in all(): DeletedKind::deleted() when its row is deleted,
 * DeletedKind::ended() when its row stays and a column says when it ended. tests/Feature/Deletions/EveryDeletionIsListedTest.php
 * goes red until it has one, or a reason why it needs none.
 */
final class DeletedKinds
{
    private const ROLES = [
        'role_owner' => WorkspaceRole::Owner,
        'role_admin' => WorkspaceRole::Admin,
        'role_member' => WorkspaceRole::Member,
        'role_viewer' => WorkspaceRole::Viewer,
    ];

    /** Seconds between a change of an account and the audit log's entry about it, both written by the same request. */
    private const SAME_MOMENT = 2;

    /** Writes a line whenever one of these goes and its model tells so. */
    public static function listen(): void
    {
        foreach (self::all() as $kind) {
            $kind->listen();
        }
        // A recording's own delete is its way to Trash; its end is purgeMedia(), which says so itself.
        Event::listen('eloquent.deleted: '.CaptureSession::class, static function (CaptureSession $session): void {
            if (! $session->isForceDeleting()) {
                DeletionList::note('recording_trash', $session);
            } elseif ($session->media_erased_at === null) {
                DeletionList::note('recording', $session);
            }
        });
        Event::listen('eloquent.restored: '.CaptureSession::class, static fn (CaptureSession $session) => DeletionList::note('recording_trash', $session, back: true));
    }

    /** The line for a role someone was given: one kind each, as the list holds no words of its own. */
    public static function role(WorkspaceRole $role): string
    {
        return (string) array_search($role, self::ROLES, true);
    }

    /**
     * The files of a project that is deleted: their rows go with it, which tells no model event. In its transaction, before
     * they go.
     *
     * @param  iterable<int, string>  $ids
     */
    public static function filesGone(iterable $ids): void
    {
        foreach (collect($ids)->chunk(500) as $some) {
            $some->each(static fn (string $id) => DeletionList::noteId('file', $id));
            self::partsGone(RequestUpload::query()->whereIn('client_file_id', $some)->get());
            // A message keeps its text: it only leaves the project.
            RequestSubmission::acrossPeople()->whereIn('message_file_id', $some)->get()->each(static fn (RequestSubmission $submission) => DeletionList::note('text_unfiled', $submission));
        }
    }

    /**
     * Files of received messages that went for good with the project file or the recording made from them.
     *
     * @param  iterable<int, RequestUpload>  $parts
     */
    public static function partsGone(iterable $parts): void
    {
        foreach ($parts as $part) {
            DeletionList::note('part_gone', $part);
        }
    }

    /**
     * Every kind, as the command lists them. They are done again in the order they were done the first time.
     *
     * @return array<string, DeletedKind>
     */
    public static function all(): array
    {
        $always = static fn (): bool => true;
        $kinds = [
            DeletedKind::deleted('account', User::class, 'accounts', static fn (User $user) => app(AccountEraser::class)->erase($user), group: 'account'),
            DeletedKind::deleted('workspace', Workspace::class, 'workspaces', static fn (Workspace $workspace) => app(WorkspaceEraser::class)->eraseRestored($workspace)),
            DeletedKind::deleted('project', Client::class, 'projects', static function (Client $project): void {
                // The files that went with it are on the list themselves. A received one that is not had been moved on before.
                app(ProjectTree::class)->sentFilesBack($project);
                app(ProjectTree::class)->delete($project);
            }),
            new DeletedKind('recording', CaptureSession::class, new DeletedStep('recordings', static fn (CaptureSession $session): bool => $session->media_erased_at === null,
                static function (CaptureSession $session): void {
                    if (! $session->trashed()) {
                        $session->delete();
                    }
                    $session->purgeMedia();
                }), group: 'recording', gone: true),
            new DeletedKind('audio', CaptureSession::class, new DeletedStep('recordings\' audio', static fn (CaptureSession $session): bool => app(AudioBin::class)->hasAudio($session),
                static function (CaptureSession $session): void {
                    app(AudioBin::class)->trash($session);
                    app(AudioBin::class)->purge($session);
                }), group: 'audio', gone: true),
            new DeletedKind('screen', Screen::class, new DeletedStep('screens', $always, static fn (Screen $screen) => app(ScreenStore::class)->delete($screen)), gone: true),
            DeletedKind::deleted('file', ClientFile::class, 'project files', static fn (ClientFile $file) => app(ClientWorkspace::class)->eraseFile($file)),
            DeletedKind::deleted('request_message', RequestSubmission::class, 'received messages',
                static fn (RequestSubmission $submission) => app(RequestSubmissionChanges::class)->eraseRestored($submission)),
            DeletedKind::deleted('prep', AssistPrep::class, 'meeting preps', static fn (AssistPrep $prep) => AssistRecords::erasePrep($prep), static fn (AssistPrep $prep): bool => ! $prep->trashed()),
            DeletedKind::deleted('prep_item', AssistPrepItem::class, 'files and notes of meeting preps', static fn (AssistPrepItem $item) => app(AssistPrepWork::class)->deleteItem($item)),
            DeletedKind::deleted('saved_cv', AssistLibraryFile::class, 'saved CVs', static fn (AssistLibraryFile $file) => app(AssistPrepWork::class)->deleteLibraryFile($file)),
            DeletedKind::deleted('assist_session', AssistSession::class, 'Call Assistant sessions', static fn (AssistSession $session) => AssistRecords::eraseSession($session),
                static fn (AssistSession $session): bool => ! $session->trashed()),
            new DeletedKind('picture', User::class, new DeletedStep('profile pictures', static fn (User $user, DeletionLine $line): bool => $user->avatar_version !== null && $user->avatar_version <= $line->at,
                static fn (User $user) => app(Avatars::class)->remove($user))),
            DeletedKind::deleted('receipt', UpgradeRequestProof::class, 'payment receipts', static fn (UpgradeRequestProof $proof) => app(PaymentProofs::class)->remove($proof)),
            DeletedKind::deleted('contact', ClientContact::class, 'contacts'),
            DeletedKind::deleted('key_term', ClientKeyterm::class, 'key terms'),
            DeletedKind::deleted('memory_line', ClientMemoryItem::class, 'memory lines'),
            ...ProjectFacts::deletions(),
            DeletedKind::deleted('filing_rule', FilingRule::class, 'filing rules', static fn (FilingRule $rule) => app(FilingRules::class)->remove($rule)),
            DeletedKind::deleted('label_list', LabelList::class, 'lists', static function (LabelList $list): void {
                app(LabelLists::class)->delete($list->workspace_id, $list->user_id, $list->label_key);
                LabelListUndo::query()->whereKey($list->id)->delete(); // its minute for Undo was the first time
            }),
            DeletedKind::deleted('saved_view', SavedView::class, 'saved views',
                static fn (SavedView $view) => CurrentWorkspace::runAs($view->workspace_id, static fn () => app(SavedViews::class)->delete($view->workspace_id, $view->user_id, $view->id), $view->user_id)),
            DeletedKind::deleted('bookmark', SessionMarker::class, 'bookmarks'),
            DeletedKind::deleted('call_rule', CallRule::class, 'call rules', static fn (CallRule $rule) => app(CallRules::class)->delete(User::query()->findOrFail($rule->user_id), $rule->id)),
            new DeletedKind('declined_offers', User::class, new DeletedStep('accounts with turned-down call rules',
                static fn (User $user, DeletionLine $line): bool => CallDeclinedOffer::query()->where('user_id', $user->id)->where('declined_at', '<=', Carbon::createFromTimestamp($line->at))->exists(),
                static fn (User $user) => app(CallRules::class)->forgetDeclined($user))),
            DeletedKind::deleted('app_feedback', AppFeedback::class, 'messages from Send feedback'),
            DeletedKind::deleted('ai_feedback', AiFeedback::class, 'ratings of AI answers'),
            DeletedKind::deleted('device', Device::class, 'devices'),
            DeletedKind::deleted('passkey', Passkey::class, 'passkeys'),
            DeletedKind::deleted('sent_item', SentItem::class, 'things sent to a teammate', static fn (SentItem $item) => app(Teammates::class)->stopSharing($item)),
            DeletedKind::deleted('invitation', WorkspaceInvitation::class, 'invitations'),
            DeletedKind::ended('share_link', ShareLink::class, 'revoked_at', 'share links switched off', static fn (ShareLink $link) => app(ShareLinks::class)->revoke($link)),
            // A yes said again after it writes no line: the copy asks once more, and opens nothing until then.
            new DeletedKind('link_yes', Client::class, new DeletedStep('projects whose share link opens only what was put there by hand',
                static fn (Client $project, DeletionLine $line): bool => self::until($project->link_yes_at, $line),
                static function (Client $project): void {
                    $project->forceFill(['link_yes_at' => null])->save();
                }), columns: ['link_yes_at'], lost: static fn (Client $project): bool => $project->link_yes_at === null),
            DeletedKind::ended('request_link', RequestLink::class, 'revoked_at', 'request links switched off', static fn (RequestLink $link) => app(RequestLinks::class)->revoke($link)),
            DeletedKind::ended('invite_link', WorkspaceInviteLink::class, 'revoked_at', 'invite links switched off'),
            DeletedKind::ended('agreement_link', ClientAgreementLink::class, 'withdrawn_at', 'links to an agreement taken back'),

            new DeletedKind('member', WorkspaceMember::class, new DeletedStep('people removed from a workspace',
                static fn (WorkspaceMember $member): bool => ! $member->isOnlyOwner() || self::heir($member) !== null, self::removeMember(...)), group: 'member'),
        ];
        foreach (self::ROLES as $key => $role) {
            $kinds[] = new DeletedKind($key, WorkspaceMember::class, new DeletedStep('people with another role',
                static fn (WorkspaceMember $member): bool => $member->role !== $role->value && ! $member->isOnlyOwner(),
                static fn (WorkspaceMember $member) => app(Workspaces::class)->setRole(Workspace::query()->findOrFail($member->workspace_id), User::query()->findOrFail($member->user_id), $role)), group: 'member');
        }
        $kinds = [
            ...$kinds,
            // What an account can lose. Something new in its place does not bring the old one back.
            new DeletedKind('password', User::class, new DeletedStep('old passwords (the person uses "Forgot password?")',
                static fn (User $user, DeletionLine $line): bool => $user->has_password && ! self::copyKnows($user, ['password_changed'], $line),
                static function (User $user): void {
                    $user->forceFill(['password' => Str::password(64), 'has_password' => false])->save();
                }), columns: ['password'], lost: $always),
            new DeletedKind('google', User::class, new DeletedStep('Google sign-ins', static fn (User $user): bool => $user->google_id !== null,
                static function (User $user): void {
                    $user->forceFill(['google_id' => null])->save();
                }), columns: ['google_id'], lost: static fn (User $user): bool => $user->getOriginal('google_id') !== null),
            new DeletedKind('own_key', User::class, new DeletedStep('people\'s own keys', static fn (User $user): bool => $user->getAttributes()['transcription_key'] !== null,
                static fn (User $user) => app(TranscriptionKeys::class)->forget($user)), columns: ['transcription_key'], lost: static fn (User $user): bool => $user->getAttributes()['transcription_key'] === null),
            new DeletedKind('staff', User::class, new DeletedStep('people with staff access', static fn (User $user): bool => $user->is_super_admin || $user->staff_role_id !== null,
                static function (User $user): void {
                    $user->forceFill(['is_super_admin' => false, 'staff_role_id' => null])->save();
                }), columns: ['is_super_admin', 'staff_role_id'], lost: static fn (User $user): bool => ($user->wasChanged('is_super_admin') && ! $user->is_super_admin)
                    || ($user->wasChanged('staff_role_id') && $user->getOriginal('staff_role_id') !== null)),
            new DeletedKind('support_access', User::class, new DeletedStep('accounts open to support', static fn (User $user): bool => $user->support_access_until?->isFuture() === true,
                static function (User $user): void {
                    $user->forceFill(['support_access_until' => null])->save();
                }), columns: ['support_access_until'], lost: static fn (User $user): bool => $user->support_access_until?->isFuture() !== true),
            // The list does not say which address or which secret it was changed to: nobody signs in until it is known whose it is.
            new DeletedKind('email', User::class, new DeletedStep('accounts with an old email address (closed until you confirm them)',
                static fn (User $user, DeletionLine $line): bool => ! app(RestoredAccounts::class)->isClosed($user, RestoredAccounts::EMAIL) && ! self::copyKnows($user, ['email_changed'], $line),
                static fn (User $user, DeletionLine $line) => app(RestoredAccounts::class)->close($user, RestoredAccounts::EMAIL, $line->at)),
                columns: ['email'], lost: static fn (User $user): bool => ! User::sameAddress((string) $user->getOriginal('email'), $user->email)),
            new DeletedKind('two_step', User::class, new DeletedStep('accounts with an old two-step sign-in (closed until you confirm them)',
                static fn (User $user, DeletionLine $line): bool => ! app(RestoredAccounts::class)->isClosed($user, RestoredAccounts::TWO_STEP) && ! self::copyKnows($user, ['mfa_enabled'], $line),
                static fn (User $user, DeletionLine $line) => app(RestoredAccounts::class)->close($user, RestoredAccounts::TWO_STEP, $line->at)),
                group: 'two_step', columns: ['app_authentication_secret'], lost: static fn (User $user): bool => filled($user->app_authentication_secret)),
            new DeletedKind('two_step_off', User::class, new DeletedStep('two-step sign-ins that were turned off',
                static fn (User $user, DeletionLine $line): bool => $user->hasTwoFactor() && ! self::audited($user, ['mfa_enabled'])->where('created_at', '>', Carbon::createFromTimestamp($line->at))->exists(),
                static function (User $user): void {
                    $user->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
                }), group: 'two_step', columns: ['app_authentication_secret'], lost: static fn (User $user): bool => blank($user->app_authentication_secret)),
            // Used up or made anew: the old ones end, and the person makes new ones.
            new DeletedKind('recovery_codes', User::class, new DeletedStep('accounts with old recovery codes',
                static fn (User $user, DeletionLine $line): bool => $user->app_authentication_recovery_codes !== null
                    && ($user->recovery_codes_generated_at === null || $user->recovery_codes_generated_at->getTimestamp() < $line->at),
                static function (User $user): void {
                    $user->forceFill(['app_authentication_recovery_codes' => null])->save();
                }), columns: ['app_authentication_recovery_codes'], lost: static fn (User $user): bool => $user->getOriginal('app_authentication_recovery_codes') !== null),

            // What can be called off again: in Trash, asked to go, suspended.
            new DeletedKind('suspended', User::class,
                new DeletedStep('suspended accounts', static fn (User $user): bool => app(RestoredAccounts::class)->suspendedSince($user) === null && ! $user->is_super_admin,
                    static fn (User $user, DeletionLine $line) => app(RestoredAccounts::class)->suspend($user, Carbon::createFromTimestamp($line->at))),
                new DeletedStep('accounts no longer suspended', static fn (User $user, DeletionLine $line): bool => self::until(app(RestoredAccounts::class)->suspendedSince($user), $line),
                    static fn (User $user) => app(RestoredAccounts::class)->suspend($user, null)), columns: ['suspended_at']),
            new DeletedKind('account_asked', User::class,
                new DeletedStep('accounts in their 7 days before deletion', static fn (User $user): bool => $user->deletes_at === null,
                    static function (User $user, DeletionLine $line): void {
                        $asked = Carbon::createFromTimestamp($line->at);
                        $user->forceFill(['deletion_requested_at' => $asked, 'deletes_at' => $asked->copy()->addDays(AccountDeletion::GRACE_DAYS)])->save();
                    }),
                new DeletedStep('accounts kept after all', static fn (User $user, DeletionLine $line): bool => $user->deletes_at !== null && self::until($user->deletion_requested_at, $line),
                    static fn (User $user) => app(AccountDeletion::class)->cancel($user)), 'account', columns: ['deletes_at']),
            new DeletedKind('recording_trash', CaptureSession::class,
                new DeletedStep('recordings in Trash', static fn (CaptureSession $session): bool => ! $session->trashed(),
                    static function (CaptureSession $session, DeletionLine $line): void {
                        $session->delete();
                        // Trash's days count from when it was deleted, not from the restore.
                        CaptureSession::acrossPeople()->withTrashed()->whereKey($session->id)->update(['deleted_at' => Carbon::createFromTimestamp($line->at)]);
                    }),
                new DeletedStep('recordings out of Trash', static fn (CaptureSession $session, DeletionLine $line): bool => $session->media_erased_at === null && self::until($session->deleted_at, $line),
                    static function (CaptureSession $session): void {
                        $session->restore();
                        $session->forceFill(['restored_at' => now(), 'retention_warned_at' => null])->saveQuietly();
                    }), 'recording'),
            new DeletedKind('audio_trash', CaptureSession::class,
                new DeletedStep('recordings\' audio in Trash', static fn (CaptureSession $session): bool => $session->audio_deleted_at === null && app(AudioBin::class)->hasAudio($session),
                    static function (CaptureSession $session, DeletionLine $line): void {
                        app(AudioBin::class)->trash($session);
                        CaptureSession::acrossPeople()->withTrashed()->whereKey($session->id)->update(['audio_deleted_at' => Carbon::createFromTimestamp($line->at)]);
                    }),
                new DeletedStep('recordings\' audio out of Trash', static fn (CaptureSession $session, DeletionLine $line): bool => self::until($session->audio_deleted_at, $line) && app(AudioBin::class)->hasAudio($session),
                    static fn (CaptureSession $session) => app(AudioBin::class)->restore($session)), 'audio', columns: ['audio_deleted_at']),
            // A part of a received message that was in a project: back with the message, where a later line may take it out.
            new DeletedKind('part_unfiled', RequestUpload::class, new DeletedStep('received files back with their message',
                static fn (RequestUpload $upload): bool => $upload->client_file_id !== null && $upload->request_submission_id !== null,
                static fn (RequestUpload $upload) => app(RequestSubmissionChanges::class)->unfileRestored($upload)),
                columns: ['client_file_id'], lost: static fn (RequestUpload $upload): bool => $upload->client_file_id === null),
            new DeletedKind('text_unfiled', RequestSubmission::class, new DeletedStep('received texts back with their message', static fn (RequestSubmission $submission): bool => $submission->message_file_id !== null,
                static fn (RequestSubmission $submission) => app(RequestSubmissionChanges::class)->move($submission, null, [RequestSubmissionView::MESSAGE_PART], User::query()->findOrFail($submission->user_id))),
                columns: ['message_file_id'], lost: static fn (RequestSubmission $submission): bool => $submission->message_file_id === null),
            new DeletedKind('part_gone', RequestUpload::class, new DeletedStep('files of received messages', static fn (RequestUpload $upload): bool => $upload->client_file_id !== null || $upload->path !== null,
                static fn (RequestUpload $upload) => app(RequestSubmissionChanges::class)->erasePartRestored($upload)), gone: true),
            new DeletedKind('request_part', RequestUpload::class,
                new DeletedStep('files taken out of a received message', static fn (RequestUpload $upload): bool => $upload->removed_at === null && $upload->request_submission_id !== null,
                    static function (RequestUpload $upload, DeletionLine $line): void {
                        self::takeOut($upload);
                        RequestUpload::query()->whereKey($upload->id)->update(['removed_at' => Carbon::createFromTimestamp($line->at)]);
                    }),
                // It was put back: it stays in Trash here, with its whole time again, so the person can do that once more.
                new DeletedStep('files of a received message with new time in Trash', static fn (RequestUpload $upload, DeletionLine $line): bool => $upload->path !== null && self::until($upload->removed_at, $line),
                    static function (RequestUpload $upload): void {
                        RequestUpload::query()->whereKey($upload->id)->update(['removed_at' => now()]);
                    }), columns: ['removed_at']),
            new DeletedKind('request_text', RequestSubmission::class,
                new DeletedStep('texts taken out of a received message', static fn (RequestSubmission $submission): bool => $submission->message_removed_at === null && $submission->message_text !== null,
                    static function (RequestSubmission $submission, DeletionLine $line): void {
                        app(RequestSubmissionChanges::class)->removePart($submission, RequestSubmissionView::MESSAGE_PART, User::query()->findOrFail($submission->user_id));
                        RequestSubmission::acrossPeople()->whereKey($submission->id)->update(['message_removed_at' => Carbon::createFromTimestamp($line->at)]);
                    }),
                new DeletedStep('texts of a received message with new time in Trash', static fn (RequestSubmission $submission, DeletionLine $line): bool => $submission->message_text !== null && self::until($submission->message_removed_at, $line),
                    static function (RequestSubmission $submission): void {
                        RequestSubmission::acrossPeople()->whereKey($submission->id)->update(['message_removed_at' => now()]);
                    }), columns: ['message_removed_at']),
        ];

        return array_combine(array_map(static fn (DeletedKind $kind): string => $kind->key, $kinds), $kinds);
    }

    /** A person out of a workspace again. One who was its only owner then hands it over first, as an erased account does. */
    private static function removeMember(WorkspaceMember $member): void
    {
        $workspaces = app(Workspaces::class);
        $workspace = Workspace::query()->findOrFail($member->workspace_id);
        if ($member->isOnlyOwner() && ($heir = self::heir($member)) !== null) {
            $workspaces->setRole($workspace, User::query()->findOrFail($heir->user_id), WorkspaceRole::Owner);
        }
        $workspaces->removeMember($workspace, User::query()->findOrFail($member->user_id));
    }

    /** Who has been in the workspace longest, besides [$member]. */
    private static function heir(WorkspaceMember $member): ?WorkspaceMember
    {
        return WorkspaceMember::query()->where('workspace_id', $member->workspace_id)->whereKeyNot($member->id)->orderBy('created_at')->orderBy('user_id')->first();
    }

    /** A file of a received message to Trash, by the person whose request link it came through: out of its project first. */
    private static function takeOut(RequestUpload $upload): void
    {
        $submission = RequestSubmission::acrossPeople()->findOrFail($upload->request_submission_id);
        $changes = app(RequestSubmissionChanges::class);
        if ($upload->client_file_id !== null) {
            $changes->unfileRestored($upload);
        }
        $changes->removePart($submission, $upload->id, User::query()->findOrFail($submission->user_id));
    }

    /** Whether [$time] is set, and not after the line: what the copy says is older than what the line says. */
    private static function until(?Carbon $time, DeletionLine $line): bool
    {
        return $time !== null && $time->getTimestamp() <= $line->at;
    }

    /**
     * Whether the copy already has this change of an account: the audit log's entry about it is in it too. (The list
     * begins a little before the backup, and is applied whole when nobody knows when the backup was made.)
     *
     * @param  list<string>  $events
     */
    private static function copyKnows(User $user, array $events, DeletionLine $line): bool
    {
        return self::audited($user, $events)
            ->whereBetween('created_at', [Carbon::createFromTimestamp($line->at - self::SAME_MOMENT), Carbon::createFromTimestamp($line->at + self::SAME_MOMENT)])->exists();
    }

    /**
     * @param  list<string>  $events
     * @return Builder<AuditEvent>
     */
    private static function audited(User $user, array $events): Builder
    {
        return AuditEvent::query()->where('user_id', $user->id)->whereIn('event', $events);
    }
}

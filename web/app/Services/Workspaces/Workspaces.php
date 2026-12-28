<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\ClientAgreementLink;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\Plan;
use App\Models\RequestLink;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Models\WorkspaceMember;
use App\Services\AuditLog;
use App\Services\Deletions\DeletedKinds;
use App\Services\Deletions\DeletionList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Workspaces and memberships (B20; admin and viewer, transfer and leave since v1.5). Every change that removes someone
 * from a workspace also moves their current workspace and revokes their devices, codes and links there and ends what
 * was sent to them from it, so nothing keeps acting for a workspace it no longer belongs to. What a removed person made
 * stays in the workspace, theirs and seen by nobody else (it is theirs again if they come back, and goes with their
 * account); copies they saved stay theirs.
 */
final class Workspaces
{
    /** @var array<string, WorkspaceRole|null> Roles looked up in this request, by "workspace:user". */
    private array $roles = [];

    /**
     * A new workspace with the user as owner, on the given plan (Personal when none: since v1.5 sign-ups pass Free);
     * it becomes their current one if they had none. One that our own test account makes is a test as well.
     */
    public function createFor(User $user, string $name = 'Personal', ?Plan $plan = null): Workspace
    {
        return DB::transaction(function () use ($user, $name, $plan): Workspace {
            $workspace = Workspace::query()->create(['name' => mb_substr($name, 0, 120), 'plan_id' => ($plan ?? Plan::personal())->id]);
            if (TestWorkspaces::isPerson($user->id)) {
                $workspace->forceFill(['is_test' => true])->save();
            }
            $workspace->members()->attach($user->getKey(), ['role' => WorkspaceRole::Owner->value]);
            $this->roles = [];
            if ($user->current_workspace_id === null) {
                $user->forceFill(['current_workspace_id' => $workspace->id])->save();
            }

            return $workspace;
        });
    }

    /** Whether [$user] may use AI apps (the connector) in [$workspace]: unless its owner turned them off for the others. */
    public function allowsAiApps(User $user, Workspace $workspace): bool
    {
        return $workspace->ai_apps || $this->isOwner($user, $workspace->id);
    }

    /** The user's current workspace, repaired to their first membership when it is missing or no longer theirs. */
    public function current(User $user): ?Workspace
    {
        $current = $user->current_workspace_id !== null
            ? $user->workspaces()->whereKey($user->current_workspace_id)->first()
            : null;
        if ($current instanceof Workspace) {
            return $current;
        }
        $first = $user->workspaces()->orderBy('workspaces.id')->first();
        $user->forceFill(['current_workspace_id' => $first?->id])->save();

        return $first;
    }

    public function switchTo(User $user, Workspace $workspace): void
    {
        if ($workspace->roleOf($user) === null) {
            throw new InvalidArgumentException('Not a member of this workspace.');
        }
        $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    }

    /** Reads every member's role in [$workspaceId] at once, for a page that lists them all (roleOf() for each after). */
    public function primeRoles(int $workspaceId): void
    {
        foreach (DB::table('workspace_user')->where('workspace_id', $workspaceId)->pluck('role', 'user_id') as $userId => $role) {
            $this->roles[$workspaceId.':'.$userId] ??= is_string($role) ? WorkspaceRole::tryFrom($role) : null;
        }
    }

    public function roleOf(User $user, ?int $workspaceId = null): ?WorkspaceRole
    {
        $workspaceId ??= $user->current_workspace_id;
        if ($workspaceId === null) {
            return null;
        }
        // C9: lists ask once per row (delete permission); one lookup per request is enough.
        $key = $workspaceId.':'.$user->getKey();
        if (! array_key_exists($key, $this->roles)) {
            $role = DB::table('workspace_user')->where('workspace_id', $workspaceId)->where('user_id', $user->getKey())->value('role');
            $this->roles[$key] = is_string($role) ? WorkspaceRole::tryFrom($role) : null;
        }

        return $this->roles[$key];
    }

    public function isOwner(User $user, ?int $workspaceId = null): bool
    {
        return $this->roleOf($user, $workspaceId) === WorkspaceRole::Owner;
    }

    /**
     * Since v1.5 a recording is its maker's alone (docs/API.md "Workspaces, roles and privacy"): only they delete,
     * restore and purge it, while they belong to its workspace, owners included. Never true across workspaces.
     */
    public function canDeleteSession(User $actor, CaptureSession $session): bool
    {
        return $this->roleOf($actor, $session->workspace_id)?->records() === true && (int) $session->user_id === (int) $actor->getKey();
    }

    /**
     * API form of canDeleteSession(): `403 not_allowed`. Other people's recordings answer 404 before this; it is left
     * for a viewer, who has none, and for someone no longer in the workspace.
     */
    public function assertCanDeleteSession(User $actor, CaptureSession $session): void
    {
        if (! $this->canDeleteSession($actor, $session)) {
            throw new ApiError(403, 'not_allowed', 'Only the person who made a recording can delete it.');
        }
    }

    /** Everyone renames and revokes their own devices; an owner or admin any device of the workspace. */
    public function canManageDevice(User $actor, Device $device): bool
    {
        $role = $this->roleOf($actor, $device->workspace_id);

        return $role !== null && ($role->manages() || (int) $device->user_id === (int) $actor->getKey());
    }

    /**
     * `403 not_allowed` when the table of App\Policies\WorkspacePolicy refuses [$ability] to [$actor] in the workspace
     * (the device API's recording, upload and content routes, since v1.5). A viewer opens what is shared with them;
     * someone no longer in the workspace does nothing there.
     */
    public function assertMay(User $actor, int $workspaceId, string $ability): void
    {
        $workspace = Workspace::query()->find($workspaceId);
        if (! $workspace instanceof Workspace || Gate::forUser($actor)->allows($ability, $workspace)) {
            return;
        }
        $role = $this->roleOf($actor, $workspaceId);
        throw new ApiError(403, 'not_allowed', match (true) {
            $role === null => 'You are no longer in :workspace.',
            $ability === 'ownContent' => 'You are a viewer in :workspace: you can open what is shared with you, not make or change recordings and projects.',
            default => 'You are a viewer in :workspace: you can open what is shared with you, not record.',
        }, values: ['workspace' => $workspace->name]);
    }

    /** `403 not_allowed` for a viewer: they open what is shared with them, they do not record (since v1.5). */
    public function assertCanRecord(User $actor, int $workspaceId): void
    {
        if ($this->roleOf($actor, $workspaceId) === WorkspaceRole::Viewer) {
            $name = (string) Workspace::query()->whereKey($workspaceId)->value('name');
            throw new ApiError(403, 'not_allowed', 'You are a viewer in :workspace: you can open what is shared with you, not record.', values: ['workspace' => $name]);
        }
    }

    public function addMember(Workspace $workspace, User $user, WorkspaceRole $role = WorkspaceRole::Member): void
    {
        if ($workspace->roleOf($user) !== null) {
            throw new InvalidArgumentException('Already a member.');
        }
        $workspace->members()->attach($user->getKey(), ['role' => $role->value]);
        $this->roles = [];
        if ($user->current_workspace_id === null) {
            $user->forceFill(['current_workspace_id' => $workspace->id])->save();
        }
    }

    public function setRole(Workspace $workspace, User $user, WorkspaceRole $role): void
    {
        DB::transaction(function () use ($workspace, $user, $role): void {
            $roles = $this->rolesNow($workspace);
            $current = $roles[(int) $user->getKey()] ?? null;
            if ($current === null) {
                throw new InvalidArgumentException('Not a member of this workspace.');
            }
            if ($current === WorkspaceRole::Owner && $role !== WorkspaceRole::Owner && self::owners($roles) <= 1) {
                throw new InvalidArgumentException('A workspace needs at least one owner.');
            }
            $workspace->members()->updateExistingPivot($user->getKey(), ['role' => $role->value]);
            self::noteRole($workspace->id, (int) $user->getKey(), $role);
            // Since v1.8 P6.3: a role that no longer invites takes back what they invited with and nobody used yet.
            if (! $role->manages()) {
                $this->revokeInvites($workspace, $user);
            }
        });
        $this->roles = [];
    }

    /**
     * Everybody's role in [$workspace] as it is now, with the workspace's row and its members' locked (in the caller's
     * transaction): one change of its people at a time, so it always keeps an owner.
     *
     * @return array<int, WorkspaceRole>
     */
    private function rolesNow(Workspace $workspace): array
    {
        Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first();
        $this->roles = [];

        return DB::table('workspace_user')->where('workspace_id', $workspace->id)->lockForUpdate()->pluck('role', 'user_id')
            ->map(fn (mixed $role): ?WorkspaceRole => is_string($role) ? WorkspaceRole::tryFrom($role) : null)->filter()->all();
    }

    /** @param  array<int, WorkspaceRole>  $roles */
    private static function owners(array $roles): int
    {
        return count(array_filter($roles, fn (WorkspaceRole $role): bool => $role === WorkspaceRole::Owner));
    }

    /**
     * The invite links [$user] made in [$workspace] stop working and their pending email invitations go (since v1.8
     * P6.3): once they may no longer invite (removed, or a role that does not invite), nobody joins on their word. The
     * join and the acceptance check it again (InviteLinks::join(), Invitations::accept()).
     */
    private function revokeInvites(Workspace $workspace, User $user): void
    {
        // One by one: each is written down as taken back (Deletions\DeletedKinds), also when they may invite again later.
        $links = WorkspaceInviteLink::query()->where('workspace_id', $workspace->id)->where('created_by', $user->getKey())->whereNull('revoked_at')->get()
            ->each(static fn (WorkspaceInviteLink $link) => $link->forceFill(['revoked_at' => now()])->save())->count();
        $invitations = WorkspaceInvitation::query()->where('workspace_id', $workspace->id)->where('invited_by', $user->getKey())->whereNull('accepted_at')->get()
            ->each(static fn (WorkspaceInvitation $invitation) => $invitation->delete())->count();
        if ($links + $invitations > 0) {
            app(AuditLog::class)->record('invitation_revoked', null, $workspace, "{$user->email} may no longer invite to {$workspace->name}: "
                ."{$invitations} pending invitations taken back, {$links} invite links revoked", ['by_user_id' => $user->getKey(), 'invitations' => $invitations, 'links' => $links]);
        }
    }

    public function removeMember(Workspace $workspace, User $user): void
    {
        DB::transaction(function () use ($workspace, $user): void {
            // Their pairing codes before the workspace, as a device that redeems one takes them (PairingService::redeem()).
            DevicePairingCode::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->lockForUpdate()->pluck('id');
            $roles = $this->rolesNow($workspace);
            $role = $roles[(int) $user->getKey()] ?? null;
            if ($role === null) {
                return;
            }
            if ($role === WorkspaceRole::Owner && self::owners($roles) <= 1) {
                throw new InvalidArgumentException('A workspace needs at least one owner.');
            }
            $member = WorkspaceMember::of($workspace->id, (int) $user->getKey());
            $workspace->members()->detach($user->getKey());
            $this->roles = [];
            if ($member !== null) {
                DeletionList::note('member', $member);
            }
            // The invitation they came with was used; in an older copy of the database it still waits for them.
            WorkspaceInvitation::query()->where('workspace_id', $workspace->id)->where('email', $user->email)->get()
                ->each(static fn (WorkspaceInvitation $invitation) => DeletionList::note('invitation', $invitation));
            // Their devices stop syncing into this workspace at once (tokens go with the device).
            Device::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())
                ->get()->each(function (Device $device): void {
                    $device->tokens()->delete();
                    $device->delete();
                });
            // A pairing code made a minute ago would otherwise still bring a device in afterwards. (A browser sign-in's code
            // is refused when it is exchanged: `403 not_allowed`, docs/API.md.)
            DevicePairingCode::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->delete();
            // What was sent to them from here, and what they shared by link here.
            // One by one: each tells the list of deletions. In an older copy the person may have to stay, when all who could
            // take the workspace over came later; what was taken from them here does not come back.
            SentItem::query()->where('workspace_id', $workspace->id)->where('to_user_id', $user->getKey())->lockForUpdate()->get()
                ->each(static fn (SentItem $item) => $item->delete());
            $this->revokeLinks($workspace, $user);
            $this->revokeInvites($workspace, $user);
            if ((int) $user->current_workspace_id === $workspace->id) {
                $user->forceFill(['current_workspace_id' => null])->save();
                $this->current($user);
            }
        });
    }

    /** A link is made by whoever made its recording or project: recordings and projects are private to their maker. */
    private function revokeLinks(Workspace $workspace, User $user): void
    {
        $own = fn (string $table) => DB::table($table)->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->select('id');
        // One by one, as in removeMember().
        ShareLink::query()->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereIn('capture_session_id', $own('capture_sessions'))->orWhereIn('client_id', $own('clients')))
            ->with(['captureSession', 'client'])->lockForUpdate()->get()->each(static fn (ShareLink $link) => $link->update(['revoked_at' => now()]));
        RequestLink::acrossPeople()->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->whereNull('revoked_at')
            ->lockForUpdate()->get()->each(static fn (RequestLink $link) => $link->update(['revoked_at' => now()]));
        // One by one: each tells the list of deletions. In an older copy the person may have to stay, when all who could take
        // the workspace over came later; their links do not open again.
        ClientAgreementLink::acrossPeople()->where('workspace_id', $workspace->id)->where('user_id', $user->getKey())->whereNull('withdrawn_at')->lockForUpdate()->get()
            ->each(static fn (ClientAgreementLink $link) => $link->update(['withdrawn_at' => now()]));
    }

    /**
     * The account of [$leaving] goes: a workspace only they own keeps an owner, the member who joined first. Returns who that
     * is, or null when it has another owner, or nobody else at all.
     */
    public function ownerAfter(Workspace $workspace, User $leaving): ?int
    {
        $heir = DB::transaction(function () use ($workspace, $leaving): ?int {
            $roles = $this->rolesNow($workspace);
            if (($roles[(int) $leaving->getKey()] ?? null) !== WorkspaceRole::Owner || self::owners($roles) > 1) {
                return null;
            }
            $first = DB::table('workspace_user')->where('workspace_id', $workspace->id)->where('user_id', '!=', $leaving->getKey())
                ->orderBy('created_at')->orderBy('user_id')->lockForUpdate()->value('user_id');
            if ($first !== null) {
                $members = DB::table('workspace_user')->where('workspace_id', $workspace->id);
                $members->clone()->where('user_id', $first)->update(['role' => WorkspaceRole::Owner->value]);
                self::noteRole($workspace->id, (int) $first, WorkspaceRole::Owner);
                // With two owners the new one could still leave, and nobody would own the team once the other is gone.
                $members->clone()->where('user_id', $leaving->getKey())->update(['role' => WorkspaceRole::Member->value]);
            }

            return $first === null ? null : (int) $first;
        });
        $this->roles = [];

        return $heir;
    }

    /**
     * Hands the workspace to [$to] (since v1.5): they become its owner and [$from], the owner, an admin. Only a member
     * or an admin can take it over (a viewer does not record).
     */
    public function transfer(Workspace $workspace, User $from, User $to): void
    {
        DB::transaction(function () use ($workspace, $from, $to): void {
            $roles = $this->rolesNow($workspace);
            if (($roles[(int) $from->getKey()] ?? null) !== WorkspaceRole::Owner) {
                throw new InvalidArgumentException('Only the owner can hand the workspace over.');
            }
            if ((int) $from->getKey() === (int) $to->getKey() || ! in_array($roles[(int) $to->getKey()] ?? null, [WorkspaceRole::Admin, WorkspaceRole::Member], true)) {
                throw new InvalidArgumentException('Pick a member or an admin of this workspace.');
            }
            $workspace->members()->updateExistingPivot($to->getKey(), ['role' => WorkspaceRole::Owner->value]);
            self::noteRole($workspace->id, (int) $to->getKey(), WorkspaceRole::Owner);
            $workspace->members()->updateExistingPivot($from->getKey(), ['role' => WorkspaceRole::Admin->value]);
            self::noteRole($workspace->id, (int) $from->getKey(), WorkspaceRole::Admin);
        });
        $this->roles = [];
    }

    /**
     * Leaves a workspace (since v1.5): an owner hands it over first, and nobody leaves their only workspace. What they
     * made stays in it, theirs (see removeMember()).
     */
    public function leave(Workspace $workspace, User $user): void
    {
        $role = $workspace->roleOf($user);
        if ($role === null) {
            return;
        }
        if ($role === WorkspaceRole::Owner) {
            throw new InvalidArgumentException('Hand the workspace over to someone first: a workspace always keeps its owner.');
        }
        if ($user->workspaces()->count() <= 1) {
            throw new InvalidArgumentException('This is your only workspace.');
        }
        $this->removeMember($workspace, $user);
    }

    /** A role given or taken back, in the list kept for restores: an older copy of the database has the one before. */
    private static function noteRole(int $workspaceId, int $userId, WorkspaceRole $role): void
    {
        $member = WorkspaceMember::of($workspaceId, $userId);
        if ($member !== null) {
            DeletionList::note(DeletedKinds::role($role), $member);
        }
    }
}

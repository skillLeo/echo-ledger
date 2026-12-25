<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\AssistPrep;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\Plan;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistPrepWork;
use App\Services\AuditLog;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Projects\ProjectTree;
use App\Services\Sharing\RequestLinks;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Deleting a workspace (since v1.5, its owner only): allowed once nobody else is in it and it is not the owner's only
 * workspace. Everything still in it goes, recordings with their encrypted audio and screens (purgeMedia()), projects
 * with their files, Live Assist preps with theirs, request links, devices and the usage rows, the same way an erased
 * account's own workspace goes; what people removed from it had made goes too. Then the row, whose other tables
 * cascade.
 */
final class WorkspaceEraser
{
    public function __construct(
        private readonly ProjectTree $projects,
        private readonly RequestLinks $requestLinks,
        private readonly Workspaces $workspaces,
        private readonly AuditLog $audit,
        private readonly AssistPrepWork $prepWork,
    ) {}

    public function assertCanDelete(Workspace $workspace, User $owner): void
    {
        if ($workspace->members()->whereKeyNot($owner->getKey())->exists()) {
            throw new InvalidArgumentException('Remove everyone else first: deleting a workspace deletes everything in it.');
        }
        if ($owner->workspaces()->count() <= 1) {
            throw new InvalidArgumentException('This is your only workspace.');
        }
    }

    public function erase(Workspace $workspace, User $owner): void
    {
        $this->assertCanDelete($workspace, $owner);
        $name = $workspace->name;
        $this->eraseEverything($workspace);
        $owner->forceFill(['current_workspace_id' => null])->save();
        $this->workspaces->current($owner);
        $this->audit->record('workspace_deleted', $owner->id, null, "Deleted the workspace {$name}");
    }

    /**
     * Deletes a workspace that was deleted before and came back with a restored backup (Deletions\AfterRestore), without
     * erase()'s two conditions: in the backup people may still be in it who had left by then, and it may be its owner's
     * only one there. That owner gets a new one, as at sign-up.
     */
    public function eraseRestored(Workspace $workspace): void
    {
        $owners = $workspace->members()->wherePivot('role', WorkspaceRole::Owner->value)->get();
        $this->eraseEverything($workspace);
        foreach ($owners as $owner) {
            if ($this->workspaces->current($owner->refresh()) === null) {
                $this->workspaces->createFor($owner, 'Personal', Plan::defaultPlan());
            }
        }
    }

    private function eraseEverything(Workspace $workspace): void
    {
        $id = $workspace->id;
        CaptureSession::acrossPeople()->withTrashed()->where('workspace_id', $id)
            ->chunkById(100, function (Collection $sessions): void {
                foreach ($sessions as $session) {
                    /** @var CaptureSession $session */
                    if (! $session->trashed()) {
                        $session->delete(); // erases the provider's copy, as every delete does
                    }
                    $session->purgeMedia();
                    $session->forceDelete();
                }
            });
        foreach (Client::acrossPeople()->where('workspace_id', $id)->pluck('id') as $projectId) {
            $project = Client::acrossPeople()->find($projectId);
            if ($project instanceof Client) {
                $this->projects->delete($project);
            }
        }
        // Live Assist preps (since 1.9.0-t) with their bubbles' encrypted originals; saved CVs are the person's and stay
        // (their workspace_id becomes null).
        AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class)->withTrashed()->where('workspace_id', $id)->get()
            ->each(function (AssistPrep $prep): void {
                $this->prepWork->eraseItems($prep);
                $prep->documents()->detach();
                $prep->forceDelete();
            });
        RequestLink::acrossPeople()->where('workspace_id', $id)->get()->each(function (RequestLink $link): void {
            RequestUpload::query()->where('request_link_id', $link->id)->where('status', 'uploading')->get()
                ->each(fn (RequestUpload $upload) => $this->requestLinks->abandon($upload));
            $this->requestLinks->eraseHeld($link);
            // Its submissions go with it; the bell's items about them (their titles have the senders' names) are the maker's.
            RequestSubmission::acrossPeople()->where('request_link_id', $link->id)->pluck('id')->chunk(500)->each(fn ($ids) => User::query()->find($link->user_id)
                ?->notifications()->whereIn('dedupe_key', $ids->map(fn (string $id): string => ActivityFeed::REQUEST_RECEIVED.':'.$id)->all())->delete());
            $link->delete();
        });
        Device::query()->withoutGlobalScopes()->where('workspace_id', $id)->get()->each(fn (Device $device) => $device->delete());
        DevicePairingCode::query()->withoutGlobalScopes()->where('workspace_id', $id)->delete();
        // Payment receipts (v1.7): the requests go with the workspace by their foreign key, the encrypted files first.
        app(PaymentProofs::class)->eraseFilesOf(workspaceId: $id);
        // Its usage rows stay, without the workspace (the foreign key sets it to null): costs already paid stay on
        // Server usage.
        $workspace->members()->detach();
        $workspace->delete();
    }
}

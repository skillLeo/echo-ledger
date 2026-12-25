<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WorkspaceRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One person's membership of one workspace, as a row of its own (`workspace_user`). The app reads and changes it through
 * Workspace::members() and Workspaces; the list of deletions (Deletions\DeletedKinds) names a membership by this row.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $role a WorkspaceRole
 * @property Carbon|null $created_at
 */
final class WorkspaceMember extends Model
{
    protected $table = 'workspace_user';

    public static function of(int $workspaceId, int $userId): ?self
    {
        return self::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->first();
    }

    /** Whether nobody else owns the workspace: it always keeps an owner. */
    public function isOnlyOwner(): bool
    {
        return $this->role === WorkspaceRole::Owner->value
            && ! self::query()->where('workspace_id', $this->workspace_id)->where('role', WorkspaceRole::Owner->value)->whereKeyNot($this->id)->exists();
    }
}

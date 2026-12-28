<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WorkspaceRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * The tenant boundary (B20): every device, pairing code, client, recording and usage row belongs to one workspace;
 * since v1.5 what each person makes in it is theirs alone (App\Models\Scopes\OwnerScope). Roles live on the membership
 * (`workspace_user.role`, App\Policies\WorkspacePolicy).
 *
 * @property int $id
 * @property string $name
 * @property int $plan_id
 * @property bool $ai_apps whether the others in it may use AI apps (the connector); only the owner changes it
 * @property bool $is_test our own test account's: in no number about customers (App\Services\Workspaces\TestWorkspaces)
 * @property Carbon|null $plan_expires_at since v1.6: the plan lasts until then, then the default plan
 * @property Carbon|null $trial_started_at since PR-H06: the free trial's start (App\Services\Entitlements\Trials)
 * @property Carbon|null $trial_ends_at its end: the trial's plan applies until then over a plan that costs nothing
 * @property Carbon|null $trial_ended_at when the hourly run closed it and told the person
 * @property-read Plan $plan
 */
class Workspace extends Model
{
    protected $fillable = ['name', 'plan_id'];

    /** As the column's default, for a workspace made in this request. */
    protected $attributes = ['ai_apps' => true, 'is_test' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ai_apps' => 'boolean', 'is_test' => 'boolean', 'plan_expires_at' => 'datetime', 'trial_started_at' => 'datetime', 'trial_ends_at' => 'datetime', 'trial_ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_user')->withPivot('role')->withTimestamps();
    }

    public function roleOf(User $user): ?WorkspaceRole
    {
        $role = $this->members()->whereKey($user->getKey())->first()?->getAttribute('pivot')?->getAttribute('role');

        return is_string($role) ? WorkspaceRole::tryFrom($role) : null;
    }
}

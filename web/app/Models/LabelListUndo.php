<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What deleting one of a person's lists took away, kept for a minute (contract 2.0.0-ce, docs/API.md "Labels v2", Delete
 * and undo): the list's name, colour, icon and place, and the recordings that lost its label, each with the label as it
 * spelt it. `POST /api/lists/{key}/restore` puts them back from any device of the person in the same workspace and
 * removes the row; one per person, workspace and key. The daily model:prune removes what nobody brought back.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $label_key
 * @property string $name
 * @property string|null $color
 * @property string|null $icon
 * @property int $position
 * @property array<string, list<string>> $labels the label as spelt => the recordings that carried it
 * @property Carbon $restore_until
 */
class LabelListUndo extends Model
{
    use MassPrunable;

    protected $fillable = ['workspace_id', 'user_id', 'label_key', 'name', 'color', 'icon', 'position', 'labels', 'restore_until'];

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('restore_until', '<', now());
    }

    protected function casts(): array
    {
        return ['workspace_id' => 'integer', 'user_id' => 'integer', 'position' => 'integer', 'labels' => 'array', 'restore_until' => 'datetime'];
    }
}

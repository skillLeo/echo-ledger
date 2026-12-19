<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A Live Assist prep (docs/API_ASSIST.md "Preps"): what a meeting is about, set before it. Every text is encrypted.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string|null $client_id the project (`project_id` in the API)
 * @property string $meeting_type
 * @property string|null $title
 * @property string|null $counterpart
 * @property string|null $company
 * @property string|null $goals
 * @property string|null $done
 * @property string|null $not_done
 * @property string|null $to_discuss
 * @property string|null $instructions
 * @property string $hint_level
 * @property string $mode
 * @property string $language_help
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $armed_until
 * @property string $status
 * @property string|null $my_name how Me introduces themself (Get ready)
 * @property bool $use_project
 * @property string $prep_status `none`, `reading`, `building`, `ready`, `stale` or `failed` (see prepState())
 * @property string|null $prep_tier `light`, `standard` or `best`
 * @property array<string, mixed>|null $prep_result the preparation (BuildAssistPrep::clean())
 * @property string|null $prep_pack what the live assistant reads, at most 20,000 characters
 * @property string|null $prep_model
 * @property Carbon|null $prep_built_at
 * @property string|null $prep_error a code
 * @property string|null $prep_notice a code (prep_light_to_save)
 * @property string|null $prep_input_hash the bubbles the preparation was built from
 * @property string|null $prep_build_id the build that may write the preparation (its job carries it)
 * @property bool $keep
 * @property Carbon|null $delete_after
 * @property int $corrections_used
 * @property int $voice_notes_added voice notes ever added (deleting one gives none back)
 * @property int $items_version counts every change to the bubbles and to my_name
 * @property int|null $prep_items_version the items_version the preparation was built from
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
final class AssistPrep extends Model
{
    use BelongsToWorkspace, HasUlids, SoftDeletes;

    public const MEETING_TYPES = ['interview', 'boss', 'existing_client', 'new_client', 'general'];

    public const HINT_LEVELS = ['keywords', 'outline', 'full', 'natural'];

    public const MODES = ['fast', 'balanced', 'deep', 'max'];

    public const LANGUAGE_HELP = ['off', 'urdu', 'roman_urdu', 'arabic'];

    public const STATUSES = ['draft', 'scheduled', 'armed', 'done', 'cancelled'];

    /** The free-text fields, each at most this long. */
    public const TEXT_FIELDS = ['title', 'counterpart', 'company', 'goals', 'done', 'not_done', 'to_discuss', 'instructions'];

    public const MAX_TEXT = 4000;

    /** An armed prep waits this long for its meeting, then it is cancelled. */
    public const ARMED_MINUTES = 10;

    protected $fillable = [
        'workspace_id', 'user_id', 'client_id', 'meeting_type', 'title', 'counterpart', 'company', 'goals', 'done', 'not_done',
        'to_discuss', 'instructions', 'hint_level', 'mode', 'language_help', 'scheduled_at', 'armed_until', 'status', 'my_name', 'use_project', 'keep',
    ];

    /** @var array<string, mixed> the columns' defaults, for a prep not read back from the database */
    protected $attributes = ['prep_status' => 'none', 'use_project' => true, 'keep' => false, 'corrections_used' => 0, 'voice_notes_added' => 0, 'items_version' => 0];

    protected static function booted(): void
    {
        // Retention (config assist_prep.retention_days): after the meeting, or after the last change without one; Keep
        // holds it.
        self::saving(function (AssistPrep $prep): void {
            $from = $prep->scheduled_at ?? now();
            $prep->delete_after = $prep->keep ? null : $from->copy()->addDays((int) config('assist_prep.retention_days', 180));
        });
        // The name Me introduces themself with is part of what a preparation is built from.
        self::updated(function (AssistPrep $prep): void {
            if ($prep->wasChanged('my_name')) {
                self::query()->withoutGlobalScopes()->whereKey($prep->id)->increment('items_version');
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            ...array_fill_keys(self::TEXT_FIELDS, 'encrypted'),
            'scheduled_at' => 'datetime',
            'armed_until' => 'datetime',
            'my_name' => 'encrypted',
            'prep_result' => 'encrypted:array',
            'prep_pack' => 'encrypted',
            'prep_built_at' => 'datetime',
            'delete_after' => 'datetime',
            'use_project' => 'boolean',
            'keep' => 'boolean',
            'corrections_used' => 'integer',
            'voice_notes_added' => 'integer',
            'items_version' => 'integer',
            'prep_items_version' => 'integer',
        ];
    }

    /** @return BelongsTo<Client, $this> the project (`project_id` in the API) */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /** @return BelongsToMany<ClientFile, $this> */
    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(ClientFile::class, 'assist_prep_documents', 'assist_prep_id', 'client_file_id')->withPivot('tokens')->withTimestamps();
    }

    /** @return HasMany<AssistPrepItem, $this> its bubbles, in the composer's order: by section, then position */
    public function items(): HasMany
    {
        $order = collect(AssistPrepItem::SECTIONS)->map(fn (string $section, int $i): string => "WHEN '{$section}' THEN {$i}")->implode(' ');

        return $this->hasMany(AssistPrepItem::class, 'assist_prep_id')->orderByRaw("CASE section {$order} ELSE 99 END")->orderBy('position')->orderBy('created_at');
    }

    /**
     * Where Get ready stands (`none`, `building`, `ready`, `stale`, `failed`): as stored, but `stale` when a bubble was
     * added, changed or deleted after a ready preparation was built. (A bubble being read has its own `reading`.)
     */
    public function prepState(): string
    {
        $status = $this->prep_status ?? 'none';
        if ($status === 'ready' && $this->prep_items_version !== null && $this->prep_items_version !== $this->items_version) {
            return 'stale';
        }

        return $status;
    }

    /** An armed prep whose wait is over reads as cancelled. */
    public function currentStatus(): string
    {
        return $this->status === 'armed' && $this->armed_until !== null && $this->armed_until->isPast() ? 'cancelled' : $this->status;
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Storage\StorageMeter;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One bubble of a prep (docs/API_ASSIST.md "Preps"): typed text, a file, a voice note's words, the saved CV or the
 * project. Its text (and a long document's digest) are encrypted; a file's original is encrypted on disk.
 *
 * @property string $id
 * @property string $assist_prep_id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $section
 * @property string $kind
 * @property string|null $text
 * @property string|null $digest
 * @property string|null $name
 * @property string|null $mime
 * @property int|null $size_bytes
 * @property int|null $pages
 * @property int|null $duration_ms
 * @property string|null $path
 * @property string|null $library_file_id
 * @property string|null $language
 * @property string $status
 * @property string|null $error
 * @property array<int|string, string>|null $read_parts a long PDF's parts read so far, by part
 * @property int $tokens
 * @property bool $edited
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AssistPrepItem extends Model
{
    use BelongsToWorkspace, HasUlids;

    /** The composer's sections: an interview's three boxes, then a client meeting's. */
    public const SECTIONS = ['job', 'cv', 'extra', 'client_asked', 'my_work', 'notes'];

    public const KINDS = ['text', 'file', 'voice', 'saved_cv', 'project'];

    protected $fillable = [
        'assist_prep_id', 'workspace_id', 'user_id', 'section', 'kind', 'text', 'digest', 'name', 'mime', 'size_bytes', 'pages',
        'duration_ms', 'path', 'library_file_id', 'language', 'status', 'error', 'tokens', 'edited', 'position',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['text' => 'encrypted', 'read_parts' => 'encrypted:array', 'digest' => 'encrypted', 'edited' => 'boolean', 'tokens' => 'integer', 'position' => 'integer',
            'size_bytes' => 'integer', 'pages' => 'integer', 'duration_ms' => 'integer'];
    }

    protected static function booted(): void
    {
        // A bubble added, changed or deleted makes a built preparation stale; a stored original counts toward storage.
        $changed = function (AssistPrepItem $item): void {
            AssistPrep::query()->withoutGlobalScopes()->whereKey($item->assist_prep_id)->increment('items_version');
        };
        self::saved(function (AssistPrepItem $item) use ($changed): void {
            if ($item->wasChanged(['text', 'section', 'status']) || $item->wasRecentlyCreated) {
                $changed($item);
            }
            if ($item->path !== null && ($item->wasRecentlyCreated || $item->wasChanged(['path', 'size_bytes']))) {
                app(StorageMeter::class)->refresh($item->user_id);
            }
        });
        self::deleted(function (AssistPrepItem $item) use ($changed): void {
            $changed($item);
            if ($item->path !== null) {
                app(StorageMeter::class)->refresh($item->user_id);
            }
        });
    }

    /** @return BelongsTo<AssistPrep, $this> */
    public function prep(): BelongsTo
    {
        return $this->belongsTo(AssistPrep::class, 'assist_prep_id');
    }
}

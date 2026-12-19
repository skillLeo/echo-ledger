<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Storage\StorageMeter;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved CV ("My documents", docs/API_ASSIST.md "Preps"): kept until the person deletes it, copied into a prep as a
 * bubble (so replacing it later never changes an old prep). Its text is encrypted; the original is encrypted on disk.
 *
 * @property string $id
 * @property int|null $workspace_id null once the workspace it was saved in is deleted: the CV stays the person's
 * @property int $user_id
 * @property string $kind
 * @property string $name
 * @property string $mime
 * @property int $size_bytes
 * @property int|null $pages
 * @property string|null $path
 * @property string|null $text
 * @property string|null $language
 * @property string $status
 * @property string|null $error
 * @property array<int|string, string>|null $read_parts a long PDF's parts read so far, by part
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AssistLibraryFile extends Model
{
    use BelongsToWorkspace, HasUlids;

    protected $fillable = ['workspace_id', 'user_id', 'kind', 'name', 'mime', 'size_bytes', 'pages', 'path', 'text', 'language', 'status', 'error'];

    protected static function booted(): void
    {
        // Its encrypted original counts toward the person's storage.
        self::saved(function (AssistLibraryFile $file): void {
            if ($file->path !== null && ($file->wasRecentlyCreated || $file->wasChanged(['path', 'size_bytes']))) {
                app(StorageMeter::class)->refresh($file->user_id);
            }
        });
        self::deleted(function (AssistLibraryFile $file): void {
            if ($file->path !== null) {
                app(StorageMeter::class)->refresh($file->user_id);
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['text' => 'encrypted', 'read_parts' => 'encrypted:array', 'size_bytes' => 'integer', 'pages' => 'integer'];
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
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
        return ['text' => 'encrypted', 'digest' => 'encrypted', 'edited' => 'boolean', 'tokens' => 'integer', 'position' => 'integer',
            'size_bytes' => 'integer', 'pages' => 'integer', 'duration_ms' => 'integer'];
    }

    /** @return BelongsTo<AssistPrep, $this> */
    public function prep(): BelongsTo
    {
        return $this->belongsTo(AssistPrep::class, 'assist_prep_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One file sent through a request link (v1.5), while its chunks arrive and after: a `recording` (its chunks are the
 * recording's own) or a `file` for the project's Files (chunks counted here, parts under `request-parts/{id}`).
 *
 * @property string $id
 * @property string $request_link_id
 * @property string $kind recording | file
 * @property string $name
 * @property int $size_bytes
 * @property string $sha256
 * @property string $status uploading | ready | refused | failed
 * @property string|null $error
 * @property string|null $recording_id
 * @property int $chunk_size_bytes
 * @property int $total_chunks
 * @property list<int>|null $received_chunks
 * @property string|null $client_file_id
 * @property string|null $request_send_id since 2.0.0-cc: the send it came with (the message page)
 * @property string|null $request_submission_id
 * @property string|null $part voice_note | screenshot
 * @property string|null $path
 * @property string|null $mime
 * @property Carbon|null $removed_at
 * @property-read RequestLink $link
 * @property-read Recording|null $recording
 */
class RequestUpload extends Model
{
    use HasUlids;

    protected $fillable = ['request_link_id', 'kind', 'name', 'size_bytes', 'sha256', 'status', 'error', 'recording_id', 'chunk_size_bytes', 'total_chunks', 'received_chunks', 'client_file_id',
        'request_send_id', 'request_submission_id', 'part', 'path', 'mime', 'removed_at'];

    /** @return BelongsTo<RequestLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(RequestLink::class, 'request_link_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Recording, $this> */
    public function recording(): BelongsTo
    {
        return $this->belongsTo(Recording::class);
    }

    public function partsDirectory(): string
    {
        return 'request-parts/'.$this->id;
    }

    /**
     * The id its stored file is sealed for: its own, or that of the project's file it was, when that could not be read as
     * it was taken out and so was kept as it is (RequestSubmissionChanges::removePart).
     */
    public function sealedFor(): string
    {
        return preg_match('~^client-files/[^/]+/([0-9a-z]{26})\.~i', (string) $this->path, $file) === 1 ? $file[1] : $this->id;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'chunk_size_bytes' => 'integer', 'total_chunks' => 'integer', 'received_chunks' => 'array', 'removed_at' => 'datetime'];
    }
}

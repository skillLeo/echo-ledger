<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One message sent through a request link's page (docs/API.md "Request messages", since 2.0.0-cc): the sender's
 * words and the uploads of one send, for the link's maker. The sender's name, email and message are a stranger's
 * words, kept encrypted.
 *
 * @property string $id
 * @property string $request_link_id
 * @property string|null $request_send_id
 * @property int $workspace_id
 * @property int $user_id
 * @property string|null $client_id
 * @property string|null $sender_name
 * @property string|null $sender_email
 * @property string|null $message_html
 * @property string|null $message_text
 * @property int $message_chars
 * @property string|null $message_file_id
 * @property Carbon|null $message_removed_at
 * @property int $voice_notes
 * @property int $recordings
 * @property int $screenshots
 * @property int $files
 * @property Carbon $created_at
 * @property-read RequestLink $link
 */
class RequestSubmission extends Model
{
    use BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = [
        'request_link_id', 'request_send_id', 'workspace_id', 'user_id', 'client_id', 'sender_name', 'sender_email',
        'message_html', 'message_text', 'message_chars', 'message_file_id', 'message_removed_at', 'voice_notes', 'recordings', 'screenshots', 'files',
    ];

    /** @return BelongsTo<RequestLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(RequestLink::class, 'request_link_id')->withoutGlobalScopes();
    }

    /** @return HasMany<RequestUpload, $this> */
    public function uploads(): HasMany
    {
        return $this->hasMany(RequestUpload::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sender_name' => 'encrypted',
            'sender_email' => 'encrypted',
            'message_html' => 'encrypted',
            'message_text' => 'encrypted',
            'message_chars' => 'integer',
            'message_removed_at' => 'datetime',
            'voice_notes' => 'integer',
            'recordings' => 'integer',
            'screenshots' => 'integer',
            'files' => 'integer',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\Sending\How;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A link to the page where a client says whether an agreement is right (AgreementLinks). Only the SHA-256 of its secret is
 * stored; the address is given once. It goes with its project.
 *
 * A link to a page after a call is of one person of that page. It has a lock, and its owner can see the address again.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id the agreement's first version, as plain text
 * @property string $token_hash
 * @property Carbon $last_sent_at
 * @property Carbon|null $last_answer_at
 * @property Carbon $ends_at
 * @property Carbon|null $withdrawn_at
 * @property string|null $person by the id they have on the page; null: whoever has the link
 * @property bool $must_answer
 * @property string|null $language
 * @property string|null $email
 * @property string|null $last4 of their phone; null: nobody knows it
 * @property string|null $secret
 * @property int $wrong
 * @property int $pause_until in seconds, as time() counts them
 * @property bool $locks whether it asks for the last four digits after a day
 * @property string|null $phone_mark tells the number WhatsApp opened with from another one; it is not the number
 * @property How|null $sent_by how its owner sent it; null: not from Send (App\Services\Madad\Sending)
 * @property Carbon|null $said_sent_at when the owner said that they pressed Send in WhatsApp
 * @property Carbon|null $mail_failed_at when the mail server refused the last email with it
 * @property Carbon|null $press_asked_at when the bell asked whether Send was pressed in WhatsApp
 * @property Carbon|null $reminder_asked_at
 * @property int $reminders how many went out through this link
 * @property Carbon $created_at
 */
class ClientAgreementLink extends Model
{
    use BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'token_hash', 'last_sent_at', 'last_answer_at', 'ends_at', 'withdrawn_at',
        'person', 'must_answer', 'language', 'email', 'last4', 'secret', 'wrong', 'pause_until',
        'locks', 'phone_mark', 'sent_by', 'said_sent_at', 'mail_failed_at', 'press_asked_at', 'reminder_asked_at', 'reminders'];

    protected $hidden = ['token_hash', 'email', 'last4', 'secret', 'phone_mark'];

    /** @var array<string, mixed> */
    protected $attributes = ['must_answer' => true, 'wrong' => 0, 'pause_until' => 0, 'locks' => true, 'reminders' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_sent_at' => 'datetime', 'last_answer_at' => 'datetime', 'ends_at' => 'datetime', 'withdrawn_at' => 'datetime',
            'must_answer' => 'boolean', 'email' => 'encrypted', 'last4' => 'encrypted', 'secret' => 'encrypted', 'wrong' => 'integer', 'pause_until' => 'integer',
            'locks' => 'boolean', 'sent_by' => How::class, 'said_sent_at' => 'datetime', 'mail_failed_at' => 'datetime', 'press_asked_at' => 'datetime', 'reminder_asked_at' => 'datetime', 'reminders' => 'integer'];
    }

    public function isOpen(): bool
    {
        return $this->withdrawn_at === null && $this->ends_at->isFuture();
    }

    /** @return HasMany<ClientAgreementAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(ClientAgreementAnswer::class, 'link_id');
    }

    /** @return HasMany<ClientAgreementFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ClientAgreementFile::class, 'link_id');
    }

    /** @return HasMany<ClientAgreementVoice, $this> */
    public function voices(): HasMany
    {
        return $this->hasMany(ClientAgreementVoice::class, 'link_id');
    }
}

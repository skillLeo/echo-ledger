<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Exceptions\ApiError;
use App\Models\RequestLink;
use App\Models\RequestSend;
use App\Models\User;
use App\Services\Accounts\Turnstile;
use App\Services\InterfaceFlags;

/**
 * The sends of a request link's message page (docs/API.md "Request messages", since 2.0.0-cc). While `request_messages`
 * is on for the link's maker, a sender passes the anti-bot check once and gets a send token; every file call and the
 * submission carry it, so nothing comes in before the check, and an upload belongs to its send.
 */
final class RequestSends
{
    /** A send token works this long; its unsent uploads are erased after it, as abandoned ones are. */
    public const HOURS = 24;

    public const HEADER = 'Send-Token';

    public function __construct(private readonly Turnstile $turnstile, private readonly InterfaceFlags $flags) {}

    /** Whether the link is a message page: the flag decided for its maker, in the link's workspace. */
    public function messagesOn(RequestLink $link): bool
    {
        $maker = User::query()->find($link->user_id);

        return $maker instanceof User && $this->flags->active(InterfaceFlags::REQUEST_MESSAGES, $maker, $link->workspace_id);
    }

    /**
     * A new send after the anti-bot check (`422 turnstile_failed` while its keys are set and the answer does not pass).
     *
     * @return array{send: RequestSend, token: string}
     */
    public function start(RequestLink $link, ?string $turnstile, ?string $ip): array
    {
        if (! $this->turnstile->verify($turnstile, $ip)) {
            throw new ApiError(422, 'turnstile_failed', 'The check that you are not a robot did not pass. Try it again.');
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $send = RequestSend::query()->create([
            'request_link_id' => $link->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(self::HOURS),
        ]);

        return ['send' => $send, 'token' => $token];
    }

    /** The send [$token] names on this link: `403 send_token_invalid` when it is missing, unknown, another link's or old. */
    public function of(RequestLink $link, ?string $token): RequestSend
    {
        $token = trim((string) $token);
        $send = $token === '' || strlen($token) > 100 ? null
            : RequestSend::query()->where('token_hash', hash('sha256', $token))->first();
        if (! $send instanceof RequestSend || ! hash_equals($link->id, $send->request_link_id) || ! $send->expires_at->isFuture()) {
            throw new ApiError(403, 'send_token_invalid', 'Open the page again to send.');
        }

        return $send;
    }
}

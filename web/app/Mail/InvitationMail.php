<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;
use App\Support\WebAddresses;

/**
 * Someone was added to a workspace, invited to make an account and join it, or (since v1.5) an account invited to join
 * by a signed link (`join`). A new account's one-time password is never in the email: the person who added them shares
 * it, or the invitation link lets them choose their own. The workspace's and the inviter's names are typed by someone
 * else and the email can reach any address, so any web address in them comes out unlinkable (SW-34).
 */
final class InvitationMail extends AccountMail
{
    public readonly string $workspace;

    public readonly string $inviter;

    /** @param  int|null  $accountId  who invites: it goes when their account is erased (WhoseJob) */
    public function __construct(
        string $workspace,
        string $inviter,
        public readonly string $url,
        public readonly bool $signUp,
        public readonly ?string $expires = null,
        public readonly bool $join = false,
        public readonly ?int $accountId = null,
    ) {
        $this->workspace = WebAddresses::unlinked($workspace);
        $this->inviter = WebAddresses::unlinked($inviter);
    }

    protected function subjectLine(): string
    {
        return __(':inviter invited you to :workspace on :app', ['inviter' => $this->inviter, 'workspace' => $this->workspace, 'app' => Brand::name()]);
    }

    protected function template(): string
    {
        return 'mail.invitation';
    }

    protected function data(): array
    {
        return ['workspace' => $this->workspace, 'inviter' => $this->inviter, 'url' => $this->url, 'signUp' => $this->signUp, 'expires' => $this->expires, 'join' => $this->join];
    }
}

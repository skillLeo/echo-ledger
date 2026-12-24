<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\WebAddresses;

/**
 * A teammate sent a recording or a project (Send to a teammate, v1.5): it waits in Shared with me. The sender's name
 * and the title are typed by someone else, so any web address in them comes out unlinkable (SW-34); the sender's own
 * email address says which account it came from.
 */
final class ShareReceivedMail extends AccountMail
{
    public readonly string $sender;

    public readonly string $what;

    /** The sender's account address; empty in emails queued before it was added. */
    public ?string $senderEmail = null;

    public function __construct(
        string $sender,
        string $what,
        public readonly bool $project,
        public readonly string $url,
        public readonly ?string $note = null,
        ?string $senderEmail = null,
    ) {
        $this->sender = WebAddresses::unlinked($sender);
        $this->what = WebAddresses::unlinked($what);
        $this->senderEmail = $senderEmail;
    }

    protected function subjectLine(): string
    {
        return __(':sender sent you :what', ['sender' => $this->sender, 'what' => $this->what]);
    }

    protected function template(): string
    {
        return 'mail.share-received';
    }

    protected function data(): array
    {
        return ['sender' => $this->sender, 'what' => $this->what, 'project' => $this->project, 'url' => $this->url, 'note' => $this->note, 'senderEmail' => $this->senderEmail];
    }
}

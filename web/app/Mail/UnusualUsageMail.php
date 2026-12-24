<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\MailText;
use App\Support\WebAddresses;

/** To the super admin (since v1.6): one person recorded more hours in a day than the alert's threshold. */
final class UnusualUsageMail extends AccountMail
{
    /** The customer's name, any web address in it unlinkable (SW-34). */
    public readonly string $name;

    public function __construct(
        string $name,
        public readonly string $email,
        public readonly float $hours,
        public readonly int $limit,
        public readonly string $url,
    ) {
        $this->name = WebAddresses::unlinked($name);
    }

    protected function subjectLine(): string
    {
        return "Unusual use: {$this->name} recorded {$this->hours} hours in a day";
    }

    protected function template(): string
    {
        return 'mail.unusual-usage';
    }

    protected function data(): array
    {
        // What the customer wrote (their name) never becomes a link, emphasis or a heading, and reads as typed (MailText).
        // Under its own key: the view gets each public property by its name, over anything data() gives under that name.
        return ['usage' => ['name' => MailText::of($this->name), 'email' => MailText::of($this->email)]];
    }
}

<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/**
 * To every super admin when Settings › Email's SMTP server changes (host, port, user, encryption or its password), sent
 * through the server it was before the change, so a server changed to one that reads the mail cannot hide it. [$line]
 * names who changed what and when, both servers, never the password.
 */
final class MailServerChangedMail extends AccountMail
{
    public function __construct(
        public readonly string $line,
        public readonly string $url,
    ) {}

    protected function subjectLine(): string
    {
        return Brand::name().': the mail server was changed';
    }

    protected function template(): string
    {
        return 'mail.mail-server-changed';
    }

    protected function data(): array
    {
        return ['line' => $this->line, 'url' => $this->url];
    }
}

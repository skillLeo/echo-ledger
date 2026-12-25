<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Someone with the link answered an agreement (docs/MADAD_API.md, MM-13b). It carries nothing of the agreement and nothing
 * of the answer: only that one came, and where to read it.
 */
final class AgreementAnsweredMail extends AccountMail
{
    public function __construct(public readonly string $url) {}

    protected function subjectLine(): string
    {
        return __('An answer came to your agreement');
    }

    protected function template(): string
    {
        return 'mail.agreement-answered';
    }

    protected function data(): array
    {
        return ['openUrl' => $this->url];
    }
}

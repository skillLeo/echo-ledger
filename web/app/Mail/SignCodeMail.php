<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Madad\Sending\SendWords;
use App\Services\Madad\Signing\SignWords;
use SensitiveParameter;

/**
 * The code of six digits for somebody who signs an agreement (docs/MADAD_API.md, AG-11). The digits stand only in its text, never
 * in its subject, which is read on lock screens. It names nobody and nothing of the agreement, and has no link in it. Always sent
 * with sendNow (Signing\SignCodes): in the queue the code would be written down.
 */
final class SignCodeMail extends AccountMail
{
    public function __construct(public readonly string $language, #[SensitiveParameter] public readonly string $digits) {}

    protected function subjectLine(): string
    {
        return SignWords::say($this->language, 'mail_subject');
    }

    protected function template(): string
    {
        return 'mail.sign-code';
    }

    /** @return array<string, mixed> */
    protected function data(): array
    {
        return ['say' => fn (string $key): string => SignWords::say($this->language, $key), 'privacy' => SendWords::say($this->language, 'mail_privacy'), 'terms' => SendWords::say($this->language, 'mail_terms')];
    }
}

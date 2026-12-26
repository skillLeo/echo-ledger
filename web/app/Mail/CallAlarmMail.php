<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/**
 * To the super admins, when calls lose translations or a fact was wrong and had no mark (CallAlarms): a sentence for each
 * language. Counts only, never a call, a person or a word that was said.
 */
final class CallAlarmMail extends AccountMail
{
    /** @param  list<string>  $lines */
    public function __construct(public readonly array $lines, public readonly string $url) {}

    protected function subjectLine(): string
    {
        return Brand::name().': something is wrong in calls';
    }

    protected function template(): string
    {
        return 'mail.call-alarm';
    }

    protected function data(): array
    {
        return ['lines' => $this->lines, 'url' => $this->url];
    }
}

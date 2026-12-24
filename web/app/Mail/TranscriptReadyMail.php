<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\WebAddresses;

/**
 * A recording's transcript is ready: for people who turned this email on in their profile, and since v1.6 for one
 * recording when its owner chose "Notify me when ready" ([$asked]).
 */
final class TranscriptReadyMail extends AccountMail
{
    /** The recording's title, any web address in it unlinkable (a caller's or a file's name may hold one; SW-17). */
    public readonly string $title;

    public function __construct(string $title, public readonly string $url, public readonly bool $asked = false)
    {
        $this->title = WebAddresses::unlinked($title);
    }

    protected function subjectLine(): string
    {
        return __('Transcript ready: :title', ['title' => $this->title]);
    }

    protected function template(): string
    {
        return 'mail.transcript-ready';
    }

    protected function data(): array
    {
        return ['title' => $this->title, 'url' => $this->url, 'asked' => $this->asked];
    }
}

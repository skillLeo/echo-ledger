<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\WebAddresses;

/** "Notify me when ready" (since v1.6): the transcript the person was waiting for could not be made. */
final class TranscriptFailedMail extends AccountMail
{
    /** The recording's title, any web address in it unlinkable (a caller's or a file's name may hold one; SW-17). */
    public readonly string $title;

    public function __construct(string $title, public readonly string $url)
    {
        $this->title = WebAddresses::unlinked($title);
    }

    protected function subjectLine(): string
    {
        return __('The transcript could not be made: :title', ['title' => $this->title]);
    }

    protected function template(): string
    {
        return 'mail.transcript-failed';
    }

    protected function data(): array
    {
        return ['title' => $this->title, 'url' => $this->url];
    }
}

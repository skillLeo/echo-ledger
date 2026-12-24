<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;

/** "Export my data" finished: a link to Privacy & data, where the signed-in owner downloads it for 24 hours. */
final class ExportReadyMail extends AccountMail
{
    public function __construct(public readonly string $url, public readonly string $expires, public readonly string $size) {}

    protected function subjectLine(): string
    {
        return __('Your :app export is ready', ['app' => Brand::name()]);
    }

    protected function template(): string
    {
        return 'mail.export-ready';
    }

    protected function data(): array
    {
        return ['url' => $this->url, 'expires' => $this->expires, 'size' => $this->size];
    }
}

<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;
use App\Support\Formats;

/**
 * To the super admins, at most once a day (STO-B, storage:alerts): the disk the recordings are on is fuller than the
 * admin's alert percent (80 % by default). Sizes only.
 */
final class StorageDiskAlertMail extends AccountMail
{
    public function __construct(
        public readonly float $percent,
        public readonly int $diskUsed,
        public readonly int $diskTotal,
        public readonly int $accountsBytes,
        public readonly string $url,
    ) {}

    protected function subjectLine(): string
    {
        return Brand::name().': the server disk is '.(int) floor($this->percent).'% full';
    }

    protected function template(): string
    {
        return 'mail.storage-disk-alert';
    }

    protected function data(): array
    {
        return [
            'percent' => (int) floor($this->percent),
            'used' => Formats::bytes($this->diskUsed),
            'total' => Formats::bytes($this->diskTotal),
            'accounts' => Formats::bytes($this->accountsBytes),
            'url' => $this->url,
        ];
    }
}

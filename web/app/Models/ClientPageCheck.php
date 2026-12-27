<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A page after a call as its owner checks it: the same row as ClientPageDraft, and the one column that only the owner writes. The
 * job that makes the lines never touches it, and whoever saves it here touches nothing of the lines (Checking\OwnerWork).
 *
 * @phpstan-import-type Work from \App\Services\Madad\Checking\OwnerWork
 *
 * @property Work|null $work
 */
final class ClientPageCheck extends ClientPageDraft
{
    protected $table = 'client_page_drafts';

    protected $fillable = ['work'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [...parent::casts(), 'work' => 'encrypted:array'];
    }
}

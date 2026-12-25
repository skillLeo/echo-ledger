<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Models\User;

/**
 * StorageAccount::banner() for the console's pages, worked out once per request (AppServiceProvider): the banner over
 * the page and the "Storage full" sheet under it say the same thing. Outside a request each use reads afresh.
 */
final class StorageBanners
{
    /** @var array<int, array{level: 'warning'|'urgent'|'full', text: string, sheet: string, get_more_url: string, get_more_label: string, free_up_url: string}|null> by the person's id */
    private array $kept = [];

    private bool $forRequest = false;

    /** Marks this reader as the one a request shares: only then is an answer kept between calls. */
    public function forRequest(): self
    {
        $this->forRequest = true;

        return $this;
    }

    /** Forgets the answers, after someone's storage was counted again (StorageMeter::refresh()). */
    public function forget(): void
    {
        $this->kept = [];
    }

    /** @return array{level: 'warning'|'urgent'|'full', text: string, sheet: string, get_more_url: string, get_more_label: string, free_up_url: string}|null */
    public function of(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }
        if ($this->forRequest && array_key_exists($user->id, $this->kept)) {
            return $this->kept[$user->id];
        }
        $banner = app(StorageAccount::class)->banner($user);

        return $this->forRequest ? $this->kept[$user->id] = $banner : $banner;
    }
}

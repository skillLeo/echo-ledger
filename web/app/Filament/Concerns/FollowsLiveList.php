<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\LiveList;
use App\Livewire\Shell\Sidebar;
use Livewire\Attributes\Locked;

/**
 * A list page that follows the Library live (App\Filament\Support\LiveList): its view includes
 * filament.v2.live-watch, which asks liveCheck() every few seconds, on focus and when the Library changed. The page is
 * drawn again only when liveStampNow() differs from what it last drew, and the sidebar's counts follow.
 */
trait FollowsLiveList
{
    /** The fingerprint of what the page last drew. */
    #[Locked]
    public string $liveStamp = '';

    /** Whether a row the page shows is moving: it then checks as often as the Library's live poll. */
    protected bool $liveMoving = false;

    /** What the page shows now, as a fingerprint (LiveList::stamp). */
    abstract protected function liveStampNow(): string;

    /** The quiet check: nothing is drawn unless what the page shows changed. */
    public function liveCheck(): void
    {
        $now = $this->liveStampNow();
        if ($now === $this->liveStamp) {
            $this->skipRender();

            return;
        }
        $this->liveStamp = $now;
        $this->dispatch(Sidebar::LIVE_EVENT)->to(Sidebar::class);
    }

    /** While drawing (filament.v2.live-watch): what this drawing shows, and how often to check next. */
    public function liveDrawn(): string
    {
        $this->liveStamp = $this->liveStampNow();

        return $this->liveMoving ? LiveList::MOVING_POLL : LiveList::IDLE_POLL;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad\Concerns;

use App\Filament\Support\PeoplePages;
use App\Services\Madad\Shown\PeopleView;
use App\Services\Madad\Shown\PeopleWords;
use App\Services\Workspaces\CurrentWorkspace;

/** What both pages of People & projects have in common: the lock on the door and the language they speak. */
trait IsOwnPeoplePage
{
    public static function canAccess(): bool
    {
        return PeoplePages::open();
    }

    /** Closed, it is an address that does not exist: a 403 would say that there is something to see. */
    public function mountCanAuthorizeAccess(): void
    {
        abort_unless(static::canAccess(), 404);
    }

    public function hydrateCanAuthorizeAccess(): void
    {
        abort_unless(static::canAccess(), 404);
    }

    /** The page writes its own head, in its own language. */
    public function getHeading(): string
    {
        return '';
    }

    protected static function words(): PeopleWords
    {
        return PeopleWords::in();
    }

    protected static function view(): PeopleView
    {
        return PeopleView::for(PeoplePages::person(), (int) CurrentWorkspace::id());
    }
}

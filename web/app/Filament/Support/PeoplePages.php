<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\Madad\People;
use App\Filament\Pages\Madad\Person;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees People & projects on the website, and whose file it is. Both pages, the rules in them and the menu ask here. A
 * file is of the one person who made it: a colleague, support or a later owner of the workspace never opens it.
 */
final class PeoplePages
{
    /** The places of the menu that these pages belong to, by route name. */
    public const ROUTES = ['filament.app.pages.madad.people', 'filament.app.pages.madad.person'];

    public static function open(): bool
    {
        $person = auth()->user();

        return config('madad.open') === true && $person instanceof User && ClientResource::canAccess()
            && app(InterfaceFlags::class)->active(InterfaceFlags::MD_PEOPLE, $person, (int) CurrentWorkspace::id());
    }

    public static function person(): User
    {
        $person = auth()->user();

        return $person instanceof User && self::open() ? $person : throw new NotFoundHttpException;
    }

    /** A file of the person who asks, in the workspace they are in; everything else is an address that does not exist. */
    public static function file(string $id): Client
    {
        return Client::query()->whereKey($id)->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', self::person()->id)->first() ?? throw new NotFoundHttpException;
    }

    /** Before every change, as the addresses for the apps do: a viewer changes nothing. */
    public static function mayChange(): User
    {
        $person = self::person();
        app(Workspaces::class)->assertMay($person, (int) CurrentWorkspace::id(), 'ownContent');

        return $person;
    }

    /** Where the menu's line for the projects goes: here, or to the list of projects as before. */
    public static function home(?string $panel = null): string
    {
        return self::open() ? People::getUrl(panel: $panel ?? 'app') : ClientResource::getUrl('index', panel: $panel);
    }

    public static function fileUrl(string $id): string
    {
        return Person::getUrl(['project' => $id], panel: 'app');
    }
}

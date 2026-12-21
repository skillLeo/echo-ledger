<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Services\InterfaceFlags;

/**
 * The assistant's name per person (V23-04, plan CA-A7): "Call Assistant" where the `ca_names` interface flag is on,
 * "Live Assist" (the name people know) everywhere else, until the owner turns it on for everyone. The console asks for
 * the signed-in person; the public website, whose visitors are not signed in, follows only "everyone"
 * (InterfaceFlags::forEveryone). Admin and staff-only labels always say Call Assistant.
 *
 * Every customer-facing string is written with the new name; the old one is the same English with "Live Assist" in
 * its place, so both keys (and their Urdu) stay in lang/ur.json until the old name goes (V23-34).
 */
final class AssistName
{
    public const NEW = 'Call Assistant';

    public const OLD = 'Live Assist';

    /** Whether [$user] (the signed-in person when null) sees the new name. */
    public static function isNew(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && app(InterfaceFlags::class)->active(InterfaceFlags::CA_NAMES, $user);
    }

    /** Whether the public website says the new name: only once the flag is on for everyone. */
    public static function onSite(): bool
    {
        return app(InterfaceFlags::class)->forEveryone(InterfaceFlags::CA_NAMES);
    }

    /** The English key of [$new] (written with the new name) for [$user]: as it is, or with the old name. */
    public static function key(string $new, ?User $user = null): string
    {
        return self::isNew($user) ? $new : self::old($new);
    }

    /**
     * [$new] (written with the new name) for [$user], translated.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function t(string $new, array $replace = [], ?User $user = null): string
    {
        return __(self::key($new, $user), $replace);
    }

    /**
     * The website's [$new] (written with the new name), translated; [$old] when the name differs by more than the name
     * itself.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function site(string $new, ?string $old = null, array $replace = []): string
    {
        return __(self::onSite() ? $new : ($old ?? self::old($new)), $replace);
    }

    /** [$new] with the old name in place of the new one. */
    public static function old(string $new): string
    {
        return str_replace(self::NEW, self::OLD, $new);
    }
}

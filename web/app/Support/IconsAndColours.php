<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * The one list of icons and colours for labels and projects (contract 2.0.0-ce, docs/API.md "Icons and colours"). The
 * icons are Tabler outline names in the pickers' groups, with their English and Urdu search words, kept in
 * resources/data/icons.json (the server's copy: each app keeps its own, and a test checks each copy against the
 * contract). The colours are the presets a picker offers; a label's colour may be any other "#rrggbb" too.
 */
final class IconsAndColours
{
    public const FILE = 'data/icons.json';

    /**
     * The presets in the pickers' order: the twelve colours, then grey, as the "#rrggbb" the server keeps. Indigo and
     * purple are for people's own labels and projects only, never the interface's own colours.
     */
    public const COLOURS = [
        'red' => '#e15f56',
        'orange' => '#dc6718',
        'amber' => '#b3820f',
        'yellow' => '#c9a00c',
        'lime' => '#6d9b1e',
        'green' => '#2d9a63',
        'teal' => '#26978f',
        'cyan' => '#1d93b8',
        'blue' => '#458cde',
        'indigo' => '#5f6bd9',
        'purple' => '#9159d6',
        'pink' => '#d7609c',
        'grey' => '#8e8a80',
    ];

    /** @var array<string, true>|null every icon's name, read once */
    private static ?array $names = null;

    /**
     * The icons in the pickers' groups, each with its search words.
     *
     * @return list<array{name: string, icons: list<array{name: string, en: list<string>, ur: list<string>}>}>
     */
    public static function groups(): array
    {
        $raw = file_get_contents(resource_path(self::FILE));
        if ($raw === false) {
            throw new RuntimeException('The icon list is missing.');
        }
        /** @var array{groups: list<array{name: string, icons: list<array{name: string, en: list<string>, ur: list<string>, ...}>}>} $file */
        $file = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

        // The file also holds each icon's drawing (IconDrawings).
        return array_map(fn (array $group): array => ['name' => $group['name'], 'icons' => array_map(
            fn (array $icon): array => ['name' => $icon['name'], 'en' => $icon['en'], 'ur' => $icon['ur']], $group['icons'])], $file['groups']);
    }

    /** @return list<string> every icon's name, in the pickers' order */
    public static function icons(): array
    {
        return array_keys(self::names());
    }

    /** Whether [$name] is one of the icons, written exactly as the list writes it. */
    public static function isIcon(mixed $name): bool
    {
        return is_string($name) && isset(self::names()[$name]);
    }

    /** @return array<string, true> */
    private static function names(): array
    {
        if (self::$names === null) {
            $names = [];
            foreach (self::groups() as $group) {
                foreach ($group['icons'] as $icon) {
                    $names[$icon['name']] = true;
                }
            }
            self::$names = $names;
        }

        return self::$names;
    }
}

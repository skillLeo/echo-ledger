<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Projects\ProjectLooks;
use RuntimeException;

/**
 * The drawings of the shared label and project icons (contract 2.0.0-ce "Icons and colours"), for the console to draw
 * them (x-el.v2.list-icon): each icon's outline paths from the pinned Tabler release, its dots drawn filled, and
 * whether it points along the reading direction. They come in the same file as the server's list
 * (IconsAndColours::FILE, written by tokens/build.mjs from tokens/icons/labels.json), so the console draws exactly
 * what the desktop draws. A project takes 30 of them (ProjectLooks::ICONS, 2.0.0-cd).
 */
final class IconDrawings
{
    /** @var array<string, array{paths: list<string>, fills: list<string>, directional: bool, en: list<string>, ur: list<string>}>|null */
    private static ?array $icons = null;

    /**
     * An icon's drawing, or null for a name the list doesn't draw (the caller then draws the initials or the dot, as the
     * contract says an app that does not know an icon does).
     *
     * @return array{paths: list<string>, fills: list<string>, directional: bool}|null
     */
    public static function drawing(mixed $name): ?array
    {
        $icon = is_string($name) ? (self::icons()[$name] ?? null) : null;

        return $icon === null ? null : ['paths' => $icon['paths'], 'fills' => $icon['fills'], 'directional' => $icon['directional']];
    }

    /**
     * The icon as the console draws it (x-el.v2.list-icon, a project's mark, the pickers): an svg on x-el.v2.icon's base,
     * the 24-unit grid, one stroke, round ends, currentColor, its dots filled; one that points along the reading direction
     * turns over right to left (.v2-icon-flip). Null for a name the list doesn't draw.
     */
    public static function svg(mixed $name, string $class = ''): ?string
    {
        $drawing = self::drawing($name);
        if ($drawing === null) {
            return null;
        }
        $classes = trim('v2-icon'.($drawing['directional'] ? ' v2-icon-flip' : '').' '.$class);

        return '<svg class="'.e($classes).'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"'
            .' stroke-linejoin="round" aria-hidden="true" focusable="false" data-icon="'.e((string) $name).'">'
            .implode('', array_map(fn (string $d): string => '<path d="'.e($d).'"/>', $drawing['paths']))
            .implode('', array_map(fn (string $d): string => '<path d="'.e($d).'" fill="currentColor" stroke="none"/>', $drawing['fills'])).'</svg>';
    }

    /** Whether [$name] is one a project may take and the console draws (a mark draws its initials otherwise). */
    public static function isProjectIcon(mixed $name): bool
    {
        return is_string($name) && in_array($name, ProjectLooks::ICONS, true) && isset(self::icons()[$name]);
    }

    /**
     * The icons a project's picker offers, in the contract's order, with the word a screen reader and a tooltip say in
     * [$locale] and every word a search finds the icon by (its name and its English and Urdu words, folded).
     *
     * @return list<array{name: string, label: string, words: string}>
     */
    public static function projectChoices(string $locale): array
    {
        $choices = [];
        foreach (ProjectLooks::ICONS as $name) {
            $icon = self::icons()[$name] ?? null;
            if ($icon === null) {
                continue;
            }
            $label = ($locale === 'ur' ? ($icon['ur'][0] ?? null) : null) ?? $icon['en'][0] ?? $name;
            $choices[] = ['name' => $name, 'label' => $label, 'words' => self::fold(implode(' | ', [$name, ...$icon['en'], ...$icon['ur']]))];
        }

        return $choices;
    }

    /** A search's words as the picker compares them: lower case, a hyphen as a space (as the desktop's iconMatches). */
    public static function fold(string $text): string
    {
        return trim(str_replace('-', ' ', mb_strtolower($text, 'UTF-8')));
    }

    /** @return array<string, array{paths: list<string>, fills: list<string>, directional: bool, en: list<string>, ur: list<string>}> */
    private static function icons(): array
    {
        if (self::$icons === null) {
            $raw = file_get_contents(resource_path(IconsAndColours::FILE));
            if ($raw === false) {
                throw new RuntimeException('The icon list is missing.');
            }
            /** @var array{groups: list<array{icons: list<array<string, mixed>>}>} $file */
            $file = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            $icons = [];
            foreach ($file['groups'] as $group) {
                foreach ($group['icons'] as $icon) {
                    $icons[(string) $icon['name']] = [
                        'paths' => array_values(array_map('strval', (array) ($icon['paths'] ?? []))),
                        'fills' => array_values(array_map('strval', (array) ($icon['fills'] ?? []))),
                        'directional' => ($icon['directional'] ?? false) === true,
                        'en' => array_values(array_map('strval', (array) ($icon['en'] ?? []))),
                        'ur' => array_values(array_map('strval', (array) ($icon['ur'] ?? []))),
                    ];
                }
            }
            // A name with no drawing is not drawn (an older copy of the list held only names and words).
            self::$icons = array_filter($icons, fn (array $icon): bool => $icon['paths'] !== [] || $icon['fills'] !== []);
        }

        return self::$icons;
    }
}

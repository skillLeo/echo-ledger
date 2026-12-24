<?php

declare(strict_types=1);

namespace App\Support\Labels;

/**
 * Colours people choose for their own data: a label's colour and a project's colour token (contract 2.0.0-ce "Icons and
 * colours"), the same list as the desktop's lib/dataColours. The only place purple and indigo are allowed: as data
 * colours, never as accents. A preset draws with its role tokens (--el-role-label-<name>-fill, -text, -dot); a custom
 * colour with shades worked out here for the same contrast the presets have, in both themes.
 */
final class DataColours
{
    /** The 12 presets and grey, each as the #rrggbb the server stores (tokens/global/color.json's label ramps, 500). */
    public const PRESETS = [
        'red' => '#e15f56', 'orange' => '#dc6718', 'amber' => '#b3820f', 'yellow' => '#c9a00c', 'lime' => '#6d9b1e', 'green' => '#2d9a63',
        'teal' => '#26978f', 'cyan' => '#1d93b8', 'blue' => '#458cde', 'indigo' => '#5f6bd9', 'purple' => '#9159d6', 'pink' => '#d7609c',
        'grey' => '#8e8a80',
    ];

    /** The picker's order: the 12 presets, then grey. */
    public const ORDER = ['red', 'orange', 'amber', 'yellow', 'lime', 'green', 'teal', 'cyan', 'blue', 'indigo', 'purple', 'pink', 'grey'];

    /** The backgrounds a label draws on in each theme: canvas, surface and subtle (tokens.css). */
    public const BACKGROUNDS = [
        'light' => ['#fafaf9', '#ffffff', '#f4f4f2'],
        'dark' => ['#111113', '#18181b', '#1f1f23'],
    ];

    // A little over the rules (4.5 and 3), as tokens/ does, so rounding never takes a shade under.
    private const TEXT = 4.6;

    private const DOT = 3.1;

    /** Each colour's name in the console's language (a swatch's accessible name). */
    public static function words(): array
    {
        return [
            'red' => __('Red'), 'orange' => __('Orange'), 'amber' => __('Amber'), 'yellow' => __('Yellow'), 'lime' => __('Lime'), 'green' => __('Green'),
            'teal' => __('Teal'), 'cyan' => __('Cyan'), 'blue' => __('Blue'), 'indigo' => __('Indigo'), 'purple' => __('Purple'), 'pink' => __('Pink'),
            'grey' => __('Grey'),
        ];
    }

    /** A value the server keeps as a colour: "#" and six hex digits. */
    public static function isStored(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', trim($value)) === 1;
    }

    /** The preset a stored colour is (any letter case), or null for any other value. */
    public static function name(mixed $stored): ?string
    {
        if (! self::isStored($stored)) {
            return null;
        }
        $found = array_search(strtolower(trim((string) $stored)), self::PRESETS, true);

        return is_string($found) ? $found : null;
    }

    /**
     * How a label of this colour draws: the class of a preset (`v2-lbl--red`), or `v2-lbl--own` with its shades as CSS
     * properties for both themes. Null without a stored colour (the label draws grey).
     *
     * @return array{class: string, style: string|null}
     */
    public static function look(mixed $stored): array
    {
        $name = self::name($stored);
        if ($name !== null || ! self::isStored($stored)) {
            return ['class' => 'v2-lbl--'.($name ?? 'grey'), 'style' => null];
        }
        $shades = self::customShades((string) $stored);
        $style = '';
        foreach (['light' => 'l', 'dark' => 'd'] as $theme => $short) {
            foreach (['fill', 'text', 'dot'] as $part) {
                $style .= "--lbl-{$part}-{$short}: {$shades[$theme][$part]}; ";
            }
        }

        return ['class' => 'v2-lbl--own', 'style' => trim($style)];
    }

    /**
     * The preset a new label starts with: the first in the picker's order (grey left out) that the fewest labels have,
     * as the desktop's nextPreset.
     *
     * @param  iterable<mixed>  $colours  the person's labels' stored colours
     */
    public static function next(iterable $colours): string
    {
        $used = array_fill_keys(array_values(array_diff(self::ORDER, ['grey'])), 0);
        foreach ($colours as $colour) {
            $name = self::name($colour);
            if ($name !== null && isset($used[$name])) {
                $used[$name]++;
            }
        }
        $best = array_key_first($used);
        foreach ($used as $name => $count) {
            if ($count < $used[$best]) {
                $best = $name;
            }
        }

        return self::PRESETS[$best];
    }

    /** The WCAG contrast ratio of two #rrggbb colours (1 to 21). */
    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /**
     * A custom colour's shades for both themes, made as tokens/ makes the presets': a pale fill (dark: a deep one) in its
     * hue, the text darkened (dark: lightened) until it reads at 4.5:1 on that fill and on every background, and the dot
     * the colour itself when it shows at 3:1 on the backgrounds, else moved until it does.
     *
     * @return array{light: array{fill: string, text: string, dot: string}, dark: array{fill: string, text: string, dot: string}}
     */
    public static function customShades(string $stored): array
    {
        $own = strtolower(trim($stored));
        $base = self::toHsl($own);
        $lightFill = self::toHex(['h' => $base['h'], 's' => min($base['s'], 0.87), 'l' => 0.94]);
        $darkFill = self::toHex(['h' => $base['h'], 's' => min($base['s'] * 0.55, 0.47), 'l' => 0.17]);
        $dot = function (array $backgrounds, float $step) use ($own, $base): string {
            foreach ($backgrounds as $bg) {
                if (self::contrast($own, $bg) < self::DOT) {
                    return self::untilReadable($base, $step, self::DOT, $backgrounds);
                }
            }

            return $own;
        };

        return [
            'light' => ['fill' => $lightFill, 'text' => self::untilReadable($base, -0.005, self::TEXT, [$lightFill, ...self::BACKGROUNDS['light']]), 'dot' => $dot(self::BACKGROUNDS['light'], -0.005)],
            'dark' => ['fill' => $darkFill, 'text' => self::untilReadable($base, 0.005, self::TEXT, [$darkFill, ...self::BACKGROUNDS['dark']]), 'dot' => $dot(self::BACKGROUNDS['dark'], 0.005)],
        ];
    }

    private static function channel(string $hex, int $at): float
    {
        return hexdec(substr($hex, $at, 2)) / 255;
    }

    private static function luminance(string $hex): float
    {
        $linear = fn (float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        $hex = strtolower(trim($hex));

        return 0.2126 * $linear(self::channel($hex, 1)) + 0.7152 * $linear(self::channel($hex, 3)) + 0.0722 * $linear(self::channel($hex, 5));
    }

    /** @return array{h: float, s: float, l: float} */
    private static function toHsl(string $hex): array
    {
        [$r, $g, $b] = [self::channel($hex, 1), self::channel($hex, 3), self::channel($hex, 5)];
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return ['h' => 0.0, 's' => 0.0, 'l' => $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        $h = match (true) {
            $max === $r => (($g - $b) / $d + ($g < $b ? 6 : 0)) / 6,
            $max === $g => (($b - $r) / $d + 2) / 6,
            default => (($r - $g) / $d + 4) / 6,
        };

        return ['h' => $h, 's' => $s, 'l' => $l];
    }

    /** @param  array{h: float, s: float, l: float}  $hsl */
    private static function toHex(array $hsl): string
    {
        $light = min(1, max(0, $hsl['l']));
        $sat = min(1, max(0, $hsl['s']));
        $part = function (float $p, float $q, float $t0): float {
            $t1 = $t0 < 0 ? $t0 + 1 : ($t0 > 1 ? $t0 - 1 : $t0);

            return match (true) {
                $t1 < 1 / 6 => $p + ($q - $p) * 6 * $t1,
                $t1 < 1 / 2 => $q,
                $t1 < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t1) * 6,
                default => $p,
            };
        };
        if ($sat == 0) {
            $rgb = [$light, $light, $light];
        } else {
            $q = $light < 0.5 ? $light * (1 + $sat) : $light + $sat - $light * $sat;
            $p = 2 * $light - $q;
            $rgb = [$part($p, $q, $hsl['h'] + 1 / 3), $part($p, $q, $hsl['h']), $part($p, $q, $hsl['h'] - 1 / 3)];
        }

        return '#'.implode('', array_map(fn (float $v): string => str_pad(dechex((int) round($v * 255)), 2, '0', STR_PAD_LEFT), $rgb));
    }

    /**
     * The colour moved darker (step < 0) or lighter until it reaches $ratio against every background given.
     *
     * @param  array{h: float, s: float, l: float}  $from
     * @param  list<string>  $backgrounds
     */
    private static function untilReadable(array $from, float $step, float $ratio, array $backgrounds): string
    {
        $l = $from['l'];
        for ($i = 0; $i < 400; $i++) {
            $hex = self::toHex([...$from, 'l' => $l]);
            $readable = true;
            foreach ($backgrounds as $bg) {
                if (self::contrast($hex, $bg) < $ratio) {
                    $readable = false;
                    break;
                }
            }
            // Readable, or at black or white already: as far as it goes.
            if ($readable || ($step < 0 && $l <= 0) || ($step > 0 && $l >= 1)) {
                return $hex;
            }
            $l = min(1, max(0, $l + $step));
        }

        return self::toHex([...$from, 'l' => $l]);
    }
}

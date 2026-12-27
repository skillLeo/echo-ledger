<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Refused;

/**
 * What somebody signed with: lines drawn with a finger or a mouse, or their typed letters. A drawing comes as points and never as a
 * picture, so no file of a stranger is ever opened: we draw it again ourselves.
 *
 * @phpstan-type Strokes list<list<array{0: int, 1: int}>>
 */
final readonly class Handwriting
{
    /** The blue of a pen: a signature is not taken for a printed line. The field on the screen and the PDF have the same. */
    public const INK = '#2B4C8C';

    /** The field to draw in, in its own units. */
    public const WIDTH = 1000;

    public const HEIGHT = 320;

    public const MOST_LETTERS = 80;

    private const MOST_BYTES = 48 * 1024;

    private const MOST_STROKES = 80;

    private const MOST_POINTS = 3000;

    /** A dot or a slip of the finger is no signature. */
    private const SHORTEST = 120;

    /** @param  Strokes  $strokes */
    private function __construct(public array $strokes, public string $letters) {}

    /** From the field of a browser, `[[[x,y],[x,y]],…]`; null when it is empty, too short, or not a drawing. */
    public static function drawn(string $json): ?self
    {
        if ($json === '' || strlen($json) > self::MOST_BYTES) {
            return null;
        }
        $strokes = json_decode($json, true, 4);
        if (! is_array($strokes) || ! array_is_list($strokes) || count($strokes) > self::MOST_STROKES) {
            return null;
        }
        [$points, $length] = [0, 0.0];
        foreach ($strokes as $stroke) {
            if (! is_array($stroke) || ! array_is_list($stroke) || $stroke === []) {
                return null;
            }
            foreach ($stroke as $n => $point) {
                if (! is_array($point) || ! array_is_list($point) || count($point) !== 2 || ! is_int($point[0]) || ! is_int($point[1])
                    || $point[0] < 0 || $point[0] > self::WIDTH || $point[1] < 0 || $point[1] > self::HEIGHT || ++$points > self::MOST_POINTS) {
                    return null;
                }
                $length += $n === 0 ? 0 : hypot($point[0] - $stroke[$n - 1][0], $point[1] - $stroke[$n - 1][1]);
            }
        }

        return $length < self::SHORTEST ? null : new self($strokes, '');
    }

    /** Null when there are fewer than two letters in it, or too many. */
    public static function typed(string $text): ?self
    {
        try {
            $letters = PageText::typed($text);
        } catch (Refused) {
            return null;
        }

        return mb_strlen($letters) > self::MOST_LETTERS || preg_match_all('/\p{L}/u', $letters) < 2 ? null : new self([], $letters);
    }

    /** @param  array<string, mixed>  $saved  from toArray() */
    public static function saved(array $saved): ?self
    {
        return match ($saved['kind'] ?? null) {
            'drawn' => self::drawn((string) json_encode($saved['strokes'] ?? null)),
            'typed' => is_string($saved['letters'] ?? null) ? self::typed($saved['letters']) : null,
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->isDrawn() ? ['kind' => 'drawn', 'strokes' => $this->strokes] : ['kind' => 'typed', 'letters' => $this->letters];
    }

    public function isDrawn(): bool
    {
        return $this->strokes !== [];
    }

    /** The drawing as an SVG picture, cut to where something is drawn, and never wider than [$widest]. Only numbers of ours stand in it. */
    public function svg(string $colour = self::INK, int $height = 64, int $widest = PHP_INT_MAX): string
    {
        $all = array_merge(...$this->strokes);
        [$left, $top] = [min(array_column($all, 0)) - 8, min(array_column($all, 1)) - 8];
        [$wide, $high] = [max(array_column($all, 0)) + 8 - $left, max(array_column($all, 1)) + 8 - $top];
        $scale = min($height / $high, $widest / $wide);
        $lines = array_map(static function (array $stroke): string {
            $stroke = count($stroke) === 1 ? [$stroke[0], [$stroke[0][0] + 1, $stroke[0][1]]] : $stroke;

            return 'M'.implode(' L', array_map(static fn (array $point): string => $point[0].' '.$point[1], $stroke));
        }, $this->strokes);

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="%d %d %d %d" width="%d" height="%d"><path d="%s" fill="none" stroke="%s" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            $left, $top, $wide, $high, (int) round($wide * $scale), (int) round($high * $scale), implode(' ', $lines), $colour);
    }
}

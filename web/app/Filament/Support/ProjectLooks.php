<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Client;

/**
 * How a project looks in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md; contract 2.0.0-cd "Project looks
 * and Overview"): its colour and its initials, the same as the apps draw them (desktop/src/v2/projects/looks.ts). Until
 * the server keeps a project's own colour (`color_token`), every project has the default worked out from its name, so
 * it looks the same before and after.
 */
final class ProjectLooks
{
    /** The 8 colours a project can have, in the contract's order (the labels' colours of the same name). */
    public const COLOR_TOKENS = ['teal', 'blue', 'indigo', 'purple', 'pink', 'red', 'amber', 'green'];

    /**
     * The colour a project with none chosen has: the one at position CRC-32 (IEEE) of its name (trimmed, lower case,
     * UTF-8) modulo 8 in COLOR_TOKENS. "Acme" is amber, "Qureshi Textiles" red, as in the apps.
     */
    public static function defaultColor(string $name): string
    {
        return self::COLOR_TOKENS[crc32(mb_strtolower(trim($name), 'UTF-8')) % count(self::COLOR_TOKENS)];
    }

    /** The project's colour: its own once the server keeps one (one of the 8), else the default from its name. */
    public static function color(Client $project): string
    {
        $own = $project->getAttribute('color_token');

        return is_string($own) && in_array($own, self::COLOR_TOKENS, true) ? $own : self::defaultColor((string) $project->name);
    }

    /**
     * The project's initials while it has no icon: its own (`avatar`) when set, else the first letter of each of the
     * first two words of its name, in upper case (one word: its first two letters). "Acme Holdings" is AH, "Acme" AC.
     * A letter is what a reader sees as one (a grapheme), so an accented or Urdu letter keeps its marks.
     */
    public static function initials(string $name, ?string $avatar = null): string
    {
        $own = trim((string) $avatar);
        if ($own !== '') {
            return $own;
        }
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        $letters = static fn (string $word): array => preg_split('/(\X)/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $picked = count($words) > 1 ? [$letters($words[0])[0] ?? '', $letters($words[1])[0] ?? ''] : array_slice($letters($words[0]), 0, 2);

        return mb_strtoupper(implode('', $picked), 'UTF-8');
    }

    /**
     * The colour the mark is drawn in: the project's own, or the nearest the console draws for the two kept out of the
     * console's own looks (indigo as blue, purple as pink), until the labels' twelve colours bring theirs (LABELS.md
     * LB6), as in the apps (desktop lib/projectColours drawnAs). The project keeps its colour: only the drawing differs.
     */
    public static function drawn(string $color): string
    {
        return ['indigo' => 'blue', 'purple' => 'pink'][$color] ?? $color;
    }

    /** @return array{color: string, drawn: string, initials: string} what a project's mark needs */
    public static function of(Client $project): array
    {
        $color = self::color($project);

        return ['color' => $color, 'drawn' => self::drawn($color), 'initials' => self::initials((string) $project->name, $project->getAttribute('avatar'))];
    }
}

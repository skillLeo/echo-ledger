<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Client;
use App\Services\Projects\ProjectLooks as Looks;
use App\Support\IconDrawings;

/**
 * How a project looks in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md; contract 2.0.0-cd "Project looks
 * and Overview"): its colour and its initials, the same as the apps draw them (desktop/src/v2/projects/looks.ts). The
 * colours and the default picked from the name are the server's (App\Services\Projects\ProjectLooks), so a project
 * looks the same here, in the apps and in what the API answers.
 */
final class ProjectLooks
{
    /** Every colour a project can have, in the contract's order (the labels' colours of the same name, and grey). */
    public const COLOR_TOKENS = Looks::COLOR_TOKENS;

    /**
     * The colours the pickers offer, with their names, as the apps' (desktop PICKABLE_COLOURS): the six the console and
     * the apps draw as themselves among the eight a project's default is picked from.
     */
    public const PICKABLE = ['teal' => 'Teal', 'blue' => 'Blue', 'green' => 'Green', 'amber' => 'Amber', 'red' => 'Red', 'pink' => 'Pink'];

    /**
     * How the colours the console has no look of its own for are drawn: as their nearest (indigo as blue, purple as
     * pink, as in the apps; yellow, lime and cyan as amber, green and teal). Orange and grey are the labels' own.
     */
    public const DRAWN_AS = ['indigo' => 'blue', 'purple' => 'pink', 'yellow' => 'amber', 'lime' => 'green', 'cyan' => 'teal'];

    /**
     * The colour a project with none chosen has: the one at position CRC-32 (IEEE) of its name (trimmed, lower case,
     * UTF-8) modulo 8 among the first eight. "Acme" is amber, "Qureshi Textiles" red, as in the apps.
     */
    public static function defaultColor(string $name): string
    {
        return Looks::defaultToken($name);
    }

    /** The project's colour: its own when it has one the server knows, else the default from its name. */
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
        $written = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($written === []) {
            return '';
        }
        // "Ali & Sons" is AS: a sign is no letter. A name of signs alone keeps them.
        $spoken = array_map(static fn (string $word): string => (string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $word), $written);
        $words = array_values(array_filter($spoken, static fn (string $word): bool => $word !== '')) ?: $written;
        $letters = static fn (string $word): array => preg_split('/(\X)/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $picked = count($words) > 1 ? [$letters($words[0])[0] ?? '', $letters($words[1])[0] ?? ''] : array_slice($letters($words[0]), 0, 2);

        return mb_strtoupper(implode('', $picked), 'UTF-8');
    }

    /**
     * The colour the mark is drawn in: the project's own, or the nearest the console draws (DRAWN_AS). The project keeps
     * its colour: only the drawing differs.
     */
    public static function drawn(string $color): string
    {
        return self::DRAWN_AS[$color] ?? $color;
    }

    /**
     * What a project's mark needs: its colour, the colour it is drawn in, its initials, and its icon (one of the 30 a
     * project may take, 2.0.0-cd), or null to draw the initials, as for a name the console doesn't draw.
     *
     * @return array{color: string, drawn: string, initials: string, icon: ?string}
     */
    public static function of(Client $project): array
    {
        $color = self::color($project);
        $icon = $project->getAttribute('icon');

        return ['color' => $color, 'drawn' => self::drawn($color), 'initials' => self::initials((string) $project->name, $project->getAttribute('avatar')),
            'icon' => IconDrawings::isProjectIcon($icon) ? $icon : null];
    }
}

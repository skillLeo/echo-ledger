<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Client;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Sharing\ProjectMembers as Members;
use Illuminate\Support\Carbon;

/**
 * A project's Members tab (UX-09), as the apps' MembersTab: who can open it, in the console's words. Who that is comes
 * from App\Services\Sharing\ProjectMembers, the rule the apps read too (GET /api/clients/{id}/members): the teammates
 * it was sent to, or a project it sits in was; the people of its open share links and of those of the projects it sits
 * in (a project's link opens its folders too), one row per person with every way they have; then those links, each with
 * how often it was viewed. The member avatars of the project's header and of its card on All projects (MemberAvatars)
 * are drawn from the same rows.
 */
final class ProjectMembers
{
    /**
     * A person's `name` is theirs alone (null when they are known by an address only); `who` is what the tab writes.
     *
     * @return array{
     *     people: list<array{who: string, name: string|null, email: string|null, person: User|null, how: string}>,
     *     anyone: array{who: string, how: string}|null,
     *     links: list<array{id: string, who: string, about: string}>,
     *     shared: bool
     * }
     */
    public static function of(Client $project, User $me): array
    {
        return self::rows(app(Members::class)->of($project, $me));
    }

    /**
     * of() for many of the person's projects at once, by project id (the member avatars of All projects' cards): the
     * same rows, read in a few queries however many projects there are (Members::ofMany).
     *
     * @param  iterable<Client>  $projects
     * @return array<string, array{
     *     people: list<array{who: string, name: string|null, email: string|null, person: User|null, how: string}>,
     *     anyone: array{who: string, how: string}|null,
     *     links: list<array{id: string, who: string, about: string}>,
     *     shared: bool
     * }>
     */
    public static function ofMany(iterable $projects, User $me): array
    {
        return array_map(self::rows(...), app(Members::class)->ofMany($projects, $me));
    }

    /**
     * @param  array{
     *     people: list<array{name: string|null, email: string|null, user: User|null, ways: list<array{via: 'sent'|'link', project: array{id: string, name: string}|null}>}>,
     *     links: list<array{link: ShareLink, project: array{id: string, name: string}|null}>
     * }  $members
     * @return array{
     *     people: list<array{who: string, name: string|null, email: string|null, person: User|null, how: string}>,
     *     anyone: array{who: string, how: string}|null,
     *     links: list<array{id: string, who: string, about: string}>,
     *     shared: bool
     * }
     */
    private static function rows(array $members): array
    {
        $zone = app(SettingsRepository::class)->displayTimezone();
        $way = fn (array $w): string => match (true) {
            $w['via'] === 'sent' && $w['project'] === null => __('Sent to them · can open it until you stop sharing'),
            $w['via'] === 'sent' => __('Sent with :name · can open it until you stop sharing', ['name' => $w['project']['name']]),
            $w['project'] === null => __('Through a share link'),
            default => __('Through a share link of :name', ['name' => $w['project']['name']]),
        };
        $anyone = collect($members['links'])->first(fn (array $l): bool => $l['link']->audience !== 'people');

        return [
            // The ways in one line, in the page's language ("; ", Urdu "؛ ").
            'people' => array_map(fn (array $p): array => ['who' => (string) ($p['name'] ?? $p['email']), 'name' => $p['name'], 'email' => $p['name'] !== null ? $p['email'] : null,
                'person' => $p['user'], 'how' => implode(__('; '), array_map($way, $p['ways']))], $members['people']),
            'anyone' => $anyone !== null ? ['who' => self::audience($anyone['link']), 'how' => $way(['via' => 'link', 'project' => $anyone['project']])] : null,
            'links' => array_map(fn (array $l): array => ['id' => (string) $l['link']->id, 'who' => self::audience($l['link']),
                'about' => implode(' · ', array_filter([$l['project'] !== null ? __('A link of :name', ['name' => $l['project']['name']]) : null,
                    self::views($l['link'], $zone),
                    $l['link']->expires_at !== null ? __('until :date', ['date' => self::day($l['link']->expires_at, $zone)]) : null]))], $members['links']),
            'shared' => $members['people'] !== [] || $members['links'] !== [],
        ];
    }

    /** Who a link lets in, as the apps say it. */
    public static function audience(ShareLink $link): string
    {
        return match ($link->audience) {
            'people' => ($link->people ?? []) !== [] ? __('Only :people', ['people' => implode(', ', $link->people)]) : __('Only the people chosen'),
            'password' => __('Anyone with the link and the password'),
            default => __('Anyone with the link'),
        };
    }

    /** How often a link was viewed, and when last. */
    public static function views(ShareLink $link, string $zone): string
    {
        if ($link->view_count < 1) {
            return __('Not viewed yet');
        }
        $views = trans_choice(':count view|:count views', $link->view_count, ['count' => $link->view_count]);

        return $link->last_viewed_at !== null ? __(':views · last viewed :when', ['views' => $views, 'when' => self::day($link->last_viewed_at, $zone)]) : $views;
    }

    private static function day(Carbon $at, string $zone): string
    {
        $at = $at->copy()->setTimezone($zone);

        return RecordingRow::shortTime($at, $zone);
    }
}

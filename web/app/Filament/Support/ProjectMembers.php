<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Client;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\Projects\ProjectTree;
use App\Services\SettingsRepository;
use App\Services\Sharing\Teammates;
use Illuminate\Support\Carbon;

/**
 * A project's Members tab (UX-09), as the apps' MembersTab: who can open it. A project is private to the person who made
 * it, so its members are them; the teammates it was sent to (and, for a folder, those the projects it sits in were sent
 * to, as a send holds its folders); and whoever its open share links, or those of the projects it sits in, let in
 * (a project's link opens its folders too), one row per person with every way they have. Then those links, each with
 * how often it was viewed.
 */
final class ProjectMembers
{
    /**
     * @return array{
     *     people: list<array{who: string, email: string|null, person: User|null, how: string}>,
     *     anyone: array{who: string, how: string}|null,
     *     links: list<array{id: string, who: string, about: string}>,
     *     shared: bool
     * }
     */
    public static function of(Client $project, User $me): array
    {
        $zone = app(SettingsRepository::class)->displayTimezone();
        $nodes = Client::query()->where('workspace_id', $project->workspace_id)->where('user_id', $me->id)->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn (Client $c): array => [(string) $c->id => ['parent_id' => $c->parent_id, 'name' => $c->name]])->all();
        // This project's sends, then those of the projects it sits in.
        $owners = [['id' => (string) $project->id, 'from' => null],
            ...array_map(fn (array $p): array => ['id' => (string) $p['id'], 'from' => (string) $p['name']], ProjectTree::pathOf((string) $project->id, $nodes))];

        /** @var array<string, array{who: string, email: string|null, person: User|null, ways: list<string>}> $people */
        $people = [];
        $add = function (?string $email, ?string $name, string $way, ?User $person) use (&$people): void {
            $key = mb_strtolower((string) ($email ?? $name ?? ''));
            if ($key === '') {
                return;
            }
            $row = $people[$key] ?? ['who' => (string) ($name ?: $email), 'email' => $email, 'person' => $person, 'ways' => []];
            if (! in_array($way, $row['ways'], true)) {
                $row['ways'][] = $way;
            }
            if (filled($name) && $row['who'] === $email) {
                $row['who'] = $name;
            }
            $row['person'] ??= $person;
            $people[$key] = $row;
        };
        foreach ($owners as $owner) {
            foreach (app(Teammates::class)->sentOf($me, (int) $project->workspace_id, null, $owner['id']) as $item) {
                $add($item->recipient->email, $item->recipient->name, $owner['from'] === null
                    ? __('Sent to them · can open it until you stop sharing')
                    : __('Sent with :name · can open it until you stop sharing', ['name' => $owner['from']]), $item->recipient);
            }
        }
        // Open links of this project and of the projects it sits in: a project's link opens its folders too.
        $from = array_column($owners, 'from', 'id');
        $projects = Client::query()->whereIn('id', array_keys($from))->get()->keyBy(fn (Client $c): string => (string) $c->id);
        $links = ShareLink::query()->whereIn('client_id', array_keys($from))->latest()->get()
            ->each(fn (ShareLink $l) => $l->setRelation('client', $projects->get((string) $l->client_id)))
            ->filter(fn (ShareLink $l): bool => $l->isOpen())->values();
        $through = fn (ShareLink $l): string => ($name = $from[(string) $l->client_id] ?? null) === null
            ? __('Through a share link') : __('Through a share link of :name', ['name' => $name]);
        foreach ($links->where('audience', 'people') as $link) {
            foreach ($link->people ?? [] as $email) {
                $add((string) $email, null, $through($link), null);
            }
        }
        $anyone = $links->first(fn (ShareLink $l): bool => $l->audience !== 'people');

        return [
            // The ways in one line, in the page's language ("; ", Urdu "؛ ").
            'people' => array_values(array_map(fn (array $p): array => ['who' => $p['who'], 'email' => $p['who'] !== $p['email'] ? $p['email'] : null,
                'person' => $p['person'], 'how' => implode(__('; '), $p['ways'])], $people)),
            'anyone' => $anyone instanceof ShareLink ? ['who' => self::audience($anyone), 'how' => $through($anyone)] : null,
            'links' => $links->map(fn (ShareLink $l): array => ['id' => (string) $l->id, 'who' => self::audience($l),
                'about' => implode(' · ', array_filter([($name = $from[(string) $l->client_id] ?? null) !== null ? __('A link of :name', ['name' => $name]) : null,
                    self::views($l, $zone),
                    $l->expires_at !== null ? __('until :date', ['date' => self::day($l->expires_at, $zone)]) : null]))])->all(),
            'shared' => $people !== [] || $links->isNotEmpty(),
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

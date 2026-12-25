<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\Client;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\Projects\ProjectTree;
use Illuminate\Support\Collection;

/**
 * Who can open a project besides the person who made it (a project is private to them until it is shared): the
 * teammates it was sent to, and those a project it sits in was sent to (a send holds its folders); the people of its
 * open share links and of the open links of the projects it sits in (a project's link opens its folders too,
 * PublicShareController); and its open links themselves. One rule for the console's Members tab, the member avatars of
 * a project's header and of All projects' cards, and the apps' (GET /api/clients/{id}/members), so none of them shows
 * fewer people than can open it.
 */
final class ProjectMembers
{
    public function __construct(private readonly Teammates $teammates) {}

    /**
     * People one row each, by email (else name), with every way they have, in the order found: this project's sends,
     * then those of the projects it sits in from the top down, then the links' people. Links newest first.
     *
     * @return array{
     *     people: list<array{name: string|null, email: string|null, user: User|null, ways: list<array{via: 'sent'|'link', project: array{id: string, name: string}|null}>}>,
     *     links: list<array{link: ShareLink, project: array{id: string, name: string}|null}>
     * }
     */
    public function of(Client $project, User $maker): array
    {
        return $this->ofMany([$project], $maker)[(string) $project->id];
    }

    /**
     * of() for many of the maker's projects at once, by project id (All projects' cards): the same people and links for
     * each, read in a few queries however many projects there are (their trees, the sends, the projects that hold them,
     * the links), never a few per project.
     *
     * @param  iterable<Client>  $projects
     * @return array<string, array{
     *     people: list<array{name: string|null, email: string|null, user: User|null, ways: list<array{via: 'sent'|'link', project: array{id: string, name: string}|null}>}>,
     *     links: list<array{link: ShareLink, project: array{id: string, name: string}|null}>
     * }>
     */
    public function ofMany(iterable $projects, User $maker): array
    {
        $members = [];
        // A project's tree, sends and links are its workspace's.
        foreach (collect($projects)->groupBy(fn (Client $p): int => (int) $p->workspace_id) as $workspaceId => $group) {
            $nodes = Client::query()->where('workspace_id', $workspaceId)->where('user_id', $maker->id)->get(['id', 'parent_id', 'name'])
                ->mapWithKeys(fn (Client $c): array => [(string) $c->id => ['parent_id' => $c->parent_id, 'name' => $c->name]])->all();
            // By project: null for the project itself, else the project it sits in that holds it.
            $holdersOf = [];
            foreach ($group as $project) {
                $holders = [(string) $project->id => null];
                foreach (ProjectTree::pathOf((string) $project->id, $nodes) as $parent) {
                    $holders[(string) $parent['id']] = ['id' => (string) $parent['id'], 'name' => (string) $parent['name']];
                }
                $holdersOf[(string) $project->id] = $holders;
            }
            $ids = array_values(array_unique(array_merge(...array_map(fn (array $h): array => array_map('strval', array_keys($h)), array_values($holdersOf)))));
            $sent = $this->teammates->sentOfProjects($maker, (int) $workspaceId, $ids)->groupBy(fn (SentItem $item): string => (string) $item->client_id)->all();
            $clients = Client::query()->whereIn('id', $ids)->get()->keyBy(fn (Client $c): string => (string) $c->id);
            $links = ShareLink::query()->whereIn('client_id', $ids)->latest()->orderByDesc('id')->get()
                ->each(fn (ShareLink $l) => $l->setRelation('client', $clients->get((string) $l->client_id)))
                ->filter(fn (ShareLink $l): bool => $l->isOpen())->values();
            foreach ($holdersOf as $id => $holders) {
                $members[(string) $id] = self::members($holders, $sent, $links->filter(fn (ShareLink $l): bool => array_key_exists((string) $l->client_id, $holders))->values());
            }
        }

        return $members;
    }

    /**
     * One project's people and links from what was read for it: [$holders] the project (null) and the projects it sits
     * in from the top down, [$sent] the sends by project id (newest first), [$links] its open links (newest first).
     *
     * @param  array<string, array{id: string, name: string}|null>  $holders
     * @param  array<array-key, Collection<int, SentItem>>  $sent
     * @param  Collection<int, ShareLink>  $links
     * @return array{
     *     people: list<array{name: string|null, email: string|null, user: User|null, ways: list<array{via: 'sent'|'link', project: array{id: string, name: string}|null}>}>,
     *     links: list<array{link: ShareLink, project: array{id: string, name: string}|null}>
     * }
     */
    private static function members(array $holders, array $sent, Collection $links): array
    {
        /** @var array<string, array{name: string|null, email: string|null, user: User|null, ways: list<array{via: 'sent'|'link', project: array{id: string, name: string}|null}>}> $people */
        $people = [];
        $add = function (?string $email, ?string $name, array $way, ?User $user) use (&$people): void {
            $key = mb_strtolower((string) (filled($email) ? $email : $name));
            if ($key === '') {
                return;
            }
            $row = $people[$key] ?? ['name' => filled($name) ? $name : null, 'email' => filled($email) ? $email : null, 'user' => $user, 'ways' => []];
            if (! in_array($way, $row['ways'], true)) {
                $row['ways'][] = $way;
            }
            $row['name'] ??= filled($name) ? $name : null;
            $row['user'] ??= $user;
            $people[$key] = $row;
        };
        foreach ($holders as $id => $holder) {
            foreach ($sent[(string) $id] ?? [] as $item) {
                $add($item->recipient->email, $item->recipient->name, ['via' => 'sent', 'project' => $holder], $item->recipient);
            }
        }
        foreach ($links->where('audience', 'people') as $link) {
            foreach ($link->people ?? [] as $email) {
                $add((string) $email, null, ['via' => 'link', 'project' => $holders[(string) $link->client_id]], null);
            }
        }

        return [
            'people' => array_values($people),
            'links' => $links->map(fn (ShareLink $l): array => ['link' => $l, 'project' => $holders[(string) $l->client_id]])->all(),
        ];
    }
}

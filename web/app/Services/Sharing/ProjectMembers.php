<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\Client;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\Projects\ProjectTree;

/**
 * Who can open a project besides the person who made it (a project is private to them until it is shared): the
 * teammates it was sent to, and those a project it sits in was sent to (a send holds its folders); the people of its
 * open share links and of the open links of the projects it sits in (a project's link opens its folders too,
 * PublicShareController); and its open links themselves. One rule for the console's Members tab and the apps' (GET
 * /api/clients/{id}/members), so none of them shows fewer people than can open it.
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
        $nodes = Client::query()->where('workspace_id', $project->workspace_id)->where('user_id', $maker->id)->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn (Client $c): array => [(string) $c->id => ['parent_id' => $c->parent_id, 'name' => $c->name]])->all();
        // null: this project; else the project it sits in that holds it.
        $holders = [(string) $project->id => null];
        foreach (ProjectTree::pathOf((string) $project->id, $nodes) as $parent) {
            $holders[(string) $parent['id']] = ['id' => (string) $parent['id'], 'name' => (string) $parent['name']];
        }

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
            foreach ($this->teammates->sentOf($maker, (int) $project->workspace_id, null, $id) as $item) {
                $add($item->recipient->email, $item->recipient->name, ['via' => 'sent', 'project' => $holder], $item->recipient);
            }
        }
        $projects = Client::query()->whereIn('id', array_keys($holders))->get()->keyBy(fn (Client $c): string => (string) $c->id);
        $links = ShareLink::query()->whereIn('client_id', array_keys($holders))->latest()->get()
            ->each(fn (ShareLink $l) => $l->setRelation('client', $projects->get((string) $l->client_id)))
            ->filter(fn (ShareLink $l): bool => $l->isOpen())->values();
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

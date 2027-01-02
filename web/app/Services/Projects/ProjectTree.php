<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Exceptions\ApiError;
use App\Http\Controllers\Api\ConfigController;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementVoice;
use App\Models\ClientFile;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\Scopes\WorkspaceScope;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\Deletions\DeletedKinds;
use App\Services\Madad\PageFiles;
use App\Services\Madad\Voice\PageVoices;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\Workspaces;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Projects with subfolders (docs/API.md "Projects", since v1.5). A project (a `clients` row) sits at the top of its
 * workspace or inside another project, at most Client::MAX_DEPTH levels deep and never inside itself; names are
 * unique among the projects of one folder. Recordings in no project are the Inbox. Every lookup is by the explicit
 * workspace id, like the rest of the library, and since v1.5 by the person: projects are private to whoever made them,
 * so a tree is one person's projects in one workspace.
 */
final class ProjectTree
{
    public const NAME_TAKEN = 'A project with this name is already in this folder.';

    /** The same clash with an archived project, which the default list leaves out (since 2.0.0-ai). */
    public const NAME_TAKEN_ARCHIVED = 'An archived project has this name. Unarchive it or pick another name.';

    public function __construct(private readonly Workspaces $workspaces) {}

    /**
     * Parent of every project of one person in the workspace (every person's when none is named), by id.
     *
     * @return array<string, string|null>
     */
    public function parents(int $workspaceId, ?int $userId = null): array
    {
        return Client::acrossPeople()->where('workspace_id', $workspaceId)->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->pluck('parent_id', 'id')->map(fn ($p): ?string => $p === null ? null : (string) $p)->all();
    }

    /**
     * parents() of the trees the projects sit in (their maker's, in their workspace), in one query however many there
     * are: by workspace id, then user id.
     *
     * @param  list<Client>  $projects
     * @return array<int, array<int, array<string, string|null>>>
     */
    public function treesOf(array $projects): array
    {
        $owners = [];
        foreach ($projects as $project) {
            $owners[$project->workspace_id.':'.$project->user_id] = [$project->workspace_id, $project->user_id];
        }
        if ($owners === []) {
            return [];
        }
        $rows = Client::acrossPeople()->where(function ($q) use ($owners): void {
            foreach ($owners as [$workspaceId, $userId]) {
                $q->orWhere(fn ($tree) => $tree->where('workspace_id', $workspaceId)->where('user_id', $userId));
            }
        })->get(['id', 'parent_id', 'workspace_id', 'user_id']);
        $trees = [];
        foreach ($rows as $row) {
            $trees[$row->workspace_id][$row->user_id][(string) $row->id] = $row->parent_id === null ? null : (string) $row->parent_id;
        }

        return $trees;
    }

    /**
     * The project's subfolders at every level below it (not the project itself).
     *
     * @return list<string>
     */
    public function descendantIds(Client $project): array
    {
        return self::below($project->id, $this->parents($project->workspace_id, $project->user_id));
    }

    /**
     * The project and every subfolder below it.
     *
     * @return list<string>
     */
    public function withDescendants(Client $project): array
    {
        return [$project->id, ...$this->descendantIds($project)];
    }

    /**
     * @param  array<string, string|null>  $parents
     * @return list<string>
     */
    public static function below(string $id, array $parents): array
    {
        $children = [];
        foreach ($parents as $child => $parent) {
            if ($parent !== null) {
                $children[$parent][] = (string) $child;
            }
        }
        $found = [];
        $queue = $children[$id] ?? [];
        while ($queue !== []) {
            $next = array_shift($queue);
            if (in_array($next, $found, true) || $next === $id) {
                continue; // a cycle in stored data must not loop for ever
            }
            $found[] = $next;
            array_push($queue, ...($children[$next] ?? []));
        }

        return $found;
    }

    /**
     * The levels from the top down to this project: 1 for a top-level project.
     *
     * @param  array<string, string|null>  $parents
     */
    public static function depth(string $id, array $parents): int
    {
        $depth = 1;
        $seen = [$id];
        while (($parent = $parents[$id] ?? null) !== null && ! in_array($parent, $seen, true)) {
            $seen[] = $parent;
            $id = $parent;
            $depth++;
        }

        return $depth;
    }

    /**
     * How many levels the project and its subfolders take: 1 without subfolders.
     *
     * @param  array<string, string|null>  $parents
     */
    public static function height(string $id, array $parents): int
    {
        $height = 1;
        foreach (self::below($id, $parents) as $descendant) {
            $height = max($height, self::depth($descendant, $parents) - self::depth($id, $parents) + 1);
        }

        return $height;
    }

    /**
     * The ancestors from the top, as the API shows them: `[{"id", "name"}]`, empty for a top-level project.
     *
     * @param  array<string, array{parent_id: string|null, name: string}>  $nodes
     * @return list<array{id: string, name: string}>
     */
    public static function pathOf(string $id, array $nodes): array
    {
        $path = [];
        $seen = [$id];
        $parent = $nodes[$id]['parent_id'] ?? null;
        while ($parent !== null && isset($nodes[$parent]) && ! in_array($parent, $seen, true)) {
            $seen[] = $parent;
            array_unshift($path, ['id' => $parent, 'name' => $nodes[$parent]['name']]);
            $parent = $nodes[$parent]['parent_id'];
        }

        return $path;
    }

    /**
     * The project of the workspace a `parent_id` names, or null for the top level; another workspace's or an unknown
     * id is `404 client_not_found` (the same as every other client id).
     */
    public function parentFor(int $workspaceId, mixed $parentId): ?Client
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }
        $parent = Client::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $workspaceId)->ofPerson()->find((string) $parentId);
        if (! $parent instanceof Client) {
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }

        return $parent;
    }

    /**
     * Whether $project (null: a new one) may go into $parent: never into itself or one of its own subfolders
     * (`422 invalid_parent`), and never deeper than Client::MAX_DEPTH levels with its subfolders (`422 too_deep`).
     */
    public function assertCanPlace(?Client $project, ?Client $parent): void
    {
        if ($parent === null) {
            return;
        }
        // Nothing new goes into an archived project (UX-09), so a project in the default list never sits in one; one
        // that is already there keeps its place through a rename.
        if ($parent->archived_at !== null && $project?->parent_id !== $parent->id) {
            throw new ApiError(409, 'project_archived', 'That project is archived. Unarchive it first.');
        }
        $parents = $this->parents($parent->workspace_id, $parent->user_id);
        if ($project !== null && ($parent->id === $project->id || in_array($parent->id, self::below($project->id, $parents), true))) {
            throw self::invalidParent();
        }
        $height = $project !== null ? self::height($project->id, $parents) : 1;
        if (self::depth($parent->id, $parents) + $height > Client::MAX_DEPTH) {
            throw self::tooDeep();
        }
    }

    /**
     * Makes one change to the workspace's projects (a new one, a move, a rename) with every other change of them
     * waiting: the workspace row stays locked until the transaction ends, so the checks inside $change see every
     * change made before it. Then the project is checked where it ended up (never in a loop, at most MAX_DEPTH levels,
     * its name free in its folder), which refuses whatever still slipped past; a refusal rolls the change back.
     *
     * @param  Closure(): Client  $change
     */
    public function place(int $workspaceId, Closure $change): Client
    {
        return DB::transaction(function () use ($workspaceId, $change): Client {
            self::lock($workspaceId);
            $project = $change();
            $this->assertPlaced($project);

            return $project;
        });
    }

    /** Holds the other changes of the workspace's projects until the transaction ends (SQLite writes one at a time). */
    public static function lock(int $workspaceId): void
    {
        Workspace::query()->whereKey($workspaceId)->lockForUpdate()->first();
    }

    /** The checks of assertCanPlace() and assertNameFree() for a project just made, moved or renamed, where it now is. */
    public function assertPlaced(Client $project): void
    {
        $moved = $project->wasRecentlyCreated || $project->wasChanged('parent_id');
        if ($moved) {
            $parents = $this->parents($project->workspace_id, $project->user_id);
            if (self::inLoop($project->id, $parents)) {
                throw self::invalidParent();
            }
            if (self::depth($project->id, $parents) + self::height($project->id, $parents) - 1 > Client::MAX_DEPTH) {
                throw self::tooDeep();
            }
        }
        if ($moved || $project->wasChanged('name')) {
            $this->assertNameFree($project->workspace_id, $project->parent_id, $project->name, $project->id, $project->user_id);
        }
    }

    /**
     * True when the folders above the project never reach the top: going up comes back to one already passed.
     *
     * @param  array<string, string|null>  $parents
     */
    public static function inLoop(string $id, array $parents): bool
    {
        $seen = [$id];
        for ($parent = $parents[$id] ?? null; $parent !== null; $parent = $parents[$parent] ?? null) {
            if (in_array($parent, $seen, true)) {
                return true;
            }
            $seen[] = $parent;
        }

        return false;
    }

    private static function invalidParent(): ApiError
    {
        return new ApiError(422, 'invalid_parent', 'A project cannot go inside itself or one of its own subfolders.', ['errors' => ['parent_id' => ['Pick another folder.']]]);
    }

    private static function tooDeep(): ApiError
    {
        return new ApiError(422, 'too_deep', 'A project can be nested :levels levels deep at most.', ['errors' => ['parent_id' => ['Pick a higher folder.']]], values: ['levels' => Client::MAX_DEPTH]);
    }

    /**
     * True when another project of the same folder already has this name (capitals ignored): one person's projects
     * (the request's person when none is named), as each person's top level is their own.
     */
    public function nameTaken(int $workspaceId, ?string $parentId, string $name, ?string $ignoreId = null, ?int $userId = null): bool
    {
        return $this->nameClash($workspaceId, $parentId, $name, $ignoreId, $userId) !== null;
    }

    /**
     * Why the name is not free in the folder, in the words a person reads: NAME_TAKEN, or NAME_TAKEN_ARCHIVED when the
     * project with that name is archived (out of the default list, so the person may not see it); null when it is free.
     */
    public function nameClash(int $workspaceId, ?string $parentId, string $name, ?string $ignoreId = null, ?int $userId = null): ?string
    {
        $taken = Client::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $workspaceId)->ofPerson($userId)
            ->where(fn ($q) => $parentId === null ? $q->whereNull('parent_id') : $q->where('parent_id', $parentId))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get(['id', 'archived_at']);
        if ($taken->isEmpty()) {
            return null;
        }

        return $taken->every(fn (Client $c): bool => $c->archived_at !== null) ? self::NAME_TAKEN_ARCHIVED : self::NAME_TAKEN;
    }

    /**
     * `422 validation_failed` on `name` when the folder already has a project of that name; the message says so when
     * that project is archived (since 2.0.0-ai).
     */
    public function assertNameFree(int $workspaceId, ?string $parentId, string $name, ?string $ignoreId = null, ?int $userId = null): void
    {
        $clash = $this->nameClash($workspaceId, $parentId, $name, $ignoreId, $userId);
        if ($clash !== null) {
            throw new ApiError(422, 'validation_failed', $clash, ['errors' => ['name' => [$clash]]]);
        }
    }

    /** "Notes", or "Notes (2)" when the folder already has a "Notes" (moving subfolders up, saving a copy). */
    public function freeName(int $workspaceId, ?string $parentId, string $name, ?string $ignoreId = null, ?int $userId = null): string
    {
        $base = mb_substr(trim($name), 0, 110);
        $candidate = $base;
        for ($n = 2; $this->nameTaken($workspaceId, $parentId, $candidate, $ignoreId, $userId); $n++) {
            $candidate = "{$base} ({$n})";
        }

        return $candidate;
    }

    /**
     * Since v1.5 only the person who made a project deletes it (owners and admins do not see it), while they belong
     * to its workspace; never across workspaces.
     */
    public function canDelete(User $actor, Client $project): bool
    {
        return $this->workspaces->roleOf($actor, $project->workspace_id)?->records() === true && (int) $project->user_id === (int) $actor->getKey();
    }

    /**
     * Deletes a project. Its recordings go to the Inbox (nothing is deleted; tombstones too, so a restore lands in the
     * Inbox), its subfolders move up to its parent (renamed "Name (2)" when that folder has the name already), and its
     * files (with their encrypted originals), brief, call notes, memory, contacts, keyterms, rules and share links go
     * with it. `403 not_allowed` for a member.
     *
     * @return array{moved_sessions: int, moved_projects: int}
     */
    public function delete(Client $project, ?User $actor = null): array
    {
        if ($actor !== null && ! $this->canDelete($actor, $project)) {
            throw new ApiError(403, 'not_allowed', 'Only the person who made a project can delete it.');
        }
        if ($actor !== null) {
            $this->sentFilesBack($project); // an account or workspace that ends keeps nothing
        }
        $paths = $pageFiles = $pageVoices = [];

        $result = DB::transaction(function () use ($project, &$paths, &$pageFiles, &$pageVoices): array {
            // Its request links and what was sent through them lose their project with it: locked before the workspace, as
            // sending, filing and moving a message do (docs/runbooks/DATABASE_LOCKS.md).
            RequestLink::query()->withoutGlobalScopes()->where('client_id', $project->id)->orderBy('id')->lockForUpdate()->pluck('id');
            RequestSubmission::acrossPeople()->where('client_id', $project->id)->orderBy('id')->lockForUpdate()->pluck('id');
            // No subfolder, name or file of the project changes meanwhile (moving them up checks names in the parent).
            self::lock($project->workspace_id);
            // Read again: moved meanwhile, its subfolders go to the folder it is in now; deleted by the other device, `404`.
            $project->refresh();
            $now = now();
            $sessions = CaptureSession::query()->withoutGlobalScopes()->where('client_id', $project->id);
            $moved = (clone $sessions)->whereNull('deleted_at')->count();
            // Bumping updated_at makes every device pick the move up on its next sync.
            $sessions->update(['client_id' => null, 'filed_by' => null, 'link_waits' => false, 'updated_at' => $now]);
            // Locked: a file being stored is saved with its path before this reads it, or finds its row gone (storeFile).
            $files = ClientFile::query()->withoutGlobalScope(WorkspaceScope::class)->where('client_id', $project->id)->orderBy('id')->lockForUpdate()->pluck('path', 'id');
            $paths = $files->filter()->map(fn ($p): string => (string) $p)->values()->all();
            DeletedKinds::filesGone($files->keys());
            // The same for what other people added to their answers on its pages after a call.
            $pageFiles = ClientAgreementFile::acrossPeople()->where('client_id', $project->id)->orderBy('id')->lockForUpdate()->get()->all();
            $pageVoices = ClientAgreementVoice::acrossPeople()->where('client_id', $project->id)->orderBy('id')->lockForUpdate()->get()->all();

            /** @var Collection<int, Client> $children */
            $children = Client::acrossPeople()->where('parent_id', $project->id)->orderBy('name')->get();
            foreach ($children as $child) {
                $child->forceFill([
                    'parent_id' => $project->parent_id,
                    'name' => $this->freeName($project->workspace_id, $project->parent_id, $child->name, $child->id, $child->user_id),
                ])->save();
            }
            $project->delete();

            return ['moved_sessions' => $moved, 'moved_projects' => $children->count()];
        }, attempts: 3);

        app(ActivityFeed::class)->forgetAgreementsOf((int) $project->user_id, $project->id);
        // The rows are gone; the encrypted originals of the project's files go after the commit.
        app(RecordingFiles::class)->erase($paths);
        app(PageFiles::class)->eraseBytes($pageFiles);
        app(PageVoices::class)->eraseBytes($pageVoices);

        return $result;
    }

    /** What came with a request message goes back to it, before [$project] is deleted. */
    public function sentFilesBack(Client $project): void
    {
        // Every one of them: each() would stop at the first that cannot go back, and lose the others with the project.
        foreach (ClientFile::query()->withoutGlobalScopes()->where('client_id', $project->id)->whereNotNull('request_submission_id')->get() as $file) {
            app(RequestSubmissionChanges::class)->backToMessage($file);
        }
    }

    /**
     * Archives the project with every subproject in it, at one time (UX-09); those archived before keep their time.
     * Its recordings, files, notes, memory, rules and links stay as they are. Bumps updated_at so devices pick it up.
     */
    public function archive(Client $project): Client
    {
        return $this->place($project->workspace_id, function () use ($project): Client {
            $project->refresh();
            $now = now();
            Client::acrossPeople()->whereIn('id', $this->withDescendants($project))->whereNull('archived_at')
                ->update(['archived_at' => $now, 'updated_at' => $now]);

            return $project->refresh();
        });
    }

    /**
     * Brings the project back with every subproject in it and every archived project above it, so a project in the
     * default list never sits inside an archived one (UX-09).
     */
    public function unarchive(Client $project): Client
    {
        return $this->place($project->workspace_id, function () use ($project): Client {
            $project->refresh();
            $parents = $this->parents($project->workspace_id, $project->user_id);
            $above = [];
            for ($id = $parents[$project->id] ?? null; $id !== null && ! in_array($id, $above, true); $id = $parents[$id] ?? null) {
                $above[] = $id;
            }
            $now = now();
            Client::acrossPeople()->whereIn('id', [...$above, ...self::below($project->id, $parents), $project->id])->whereNotNull('archived_at')
                ->update(['archived_at' => null, 'updated_at' => $now]);

            return $project->refresh();
        });
    }

    /**
     * Every project of one person in the workspace (the request's person when none is named) as devices see it,
     * pinned first, then by name. Archived ones only with [$archived] (UX-09): the default list leaves them out, and
     * with them every subproject in them. The counts still see the whole tree (payloadIn).
     *
     * @return list<array<string, mixed>>
     */
    public function payloads(int $workspaceId, ?int $userId = null, bool $archived = false): array
    {
        $clients = ProjectLooks::withActivity(Client::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $workspaceId)->ofPerson($userId)
            ->withCount(['keyterms', 'captureSessions']))->orderByDesc('pinned')->orderBy('name')->get();
        $listed = $archived ? $clients : $clients->filter(fn (Client $c): bool => $c->archived_at === null);

        return array_values(array_map(fn (Client $c): array => self::payloadIn($c, $clients), $listed->all()));
    }

    /**
     * One project as devices see it, with its place in the tree.
     *
     * @return array<string, mixed>
     */
    public function payload(Client $client): array
    {
        $clients = ProjectLooks::withActivity(Client::acrossPeople()->where('workspace_id', $client->workspace_id)->where('user_id', $client->user_id)
            ->withCount(['keyterms', 'captureSessions']))->get();
        $fresh = $clients->firstWhere('id', $client->id) ?? ProjectLooks::loadActivity($client->loadCount('keyterms', 'captureSessions'));

        return self::payloadIn($fresh, $clients);
    }

    /**
     * @param  Collection<int, Client>  $all  every project of the person in the workspace, archived ones included,
     *                                        with `withCount` counts
     * @return array<string, mixed>
     */
    private static function payloadIn(Client $client, Collection $all): array
    {
        $nodes = [];
        $parents = [];
        $counts = [];
        $archived = [];
        foreach ($all as $c) {
            $nodes[$c->id] = ['parent_id' => $c->parent_id, 'name' => $c->name];
            $parents[$c->id] = $c->parent_id;
            $counts[$c->id] = (int) $c->getAttribute('capture_sessions_count');
            $archived[$c->id] = $c->archived_at !== null;
        }
        // Every recording below it, archived subfolders' too: what include_subfolders=1 lists for it.
        $nested = (int) $client->getAttribute('capture_sessions_count');
        foreach (self::below($client->id, $parents) as $descendant) {
            $nested += $counts[$descendant] ?? 0;
        }
        // Only the subfolders listed under it (UX-09): an archived one sits under Archived, not under a live project.
        $isArchived = $client->archived_at !== null;
        $children = array_filter($parents, fn (?string $p, int|string $id): bool => $p === $client->id && ($archived[$id] ?? false) === $isArchived, ARRAY_FILTER_USE_BOTH);

        return [
            ...ConfigController::clientPayload($client),
            // Since v1.5: its place in the tree, its subfolders and the recordings in it and below it.
            'parent_id' => $client->parent_id,
            'path' => self::pathOf($client->id, $nodes),
            'children_count' => count($children),
            'nested_session_count' => $nested,
        ];
    }
}

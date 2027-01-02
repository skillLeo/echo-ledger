<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\SharedWithMe;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use App\Models\SentItem;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * All projects in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 2, as the apps' AllProjects.tsx): the tabs
 * Your projects, Archived and Shared with me with their counts, and a tab's projects as cards or rows, pinned first,
 * then by Last activity (the default), Name or Date created. A project's counts and last call include its folders'. A
 * search looks through every level and says where a folder sits. Only the person's own projects in this workspace,
 * each with its member avatars while someone else can open it (MemberAvatars); Shared with me is what teammates sent
 * them.
 */
final class AllProjectsV2
{
    /** The sorts, in the order the Sort menu lists them. */
    public const SORTS = ['activity' => 'Last activity', 'name' => 'Name', 'created' => 'Date created'];

    public const VIEWS = ['grid', 'list'];

    public const TABS = ['mine', 'archived', 'shared'];

    /** At most this many of the person's projects are read (the panel's list stops at 200). */
    public const MAX = 500;

    /**
     * @return array{none: bool, tab: string, counts: array<string, int|null>, sharing: bool, tiles: list<array<string, mixed>>}
     */
    public static function data(string $tab, string $find, string $sort): array
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : 'activity';
        $sharing = SharedWithMe::canAccess();
        $tab = in_array($tab, self::TABS, true) && ($tab !== 'shared' || $sharing) ? $tab : 'mine';
        $projects = Client::query()->where('workspace_id', (int) CurrentWorkspace::id())->where('user_id', (int) CurrentWorkspace::userId())
            ->withCount(['captureSessions', 'files'])->withMax('captureSessions', 'started_at')
            ->orderBy('id')->limit(self::MAX)
            ->get(['id', 'parent_id', 'name', 'color', 'avatar', 'pinned', 'archived_at', 'created_at']);
        $byId = $projects->keyBy(fn (Client $p): string => (string) $p->id);
        $children = $projects->groupBy(fn (Client $p): string => (string) $p->parent_id);
        $shared = $sharing ? self::shared() : collect();

        $topOf = fn (bool $archived): Collection => $projects->filter(fn (Client $p): bool => ($p->archived_at !== null) === $archived
            && ($p->parent_id === null || ! $byId->has((string) $p->parent_id) || ($byId[(string) $p->parent_id]->archived_at !== null) !== $archived));
        $counts = ['mine' => $topOf(false)->count(), 'archived' => $topOf(true)->count(), 'shared' => $sharing ? $shared->count() : null];

        $query = trim($find);
        $tiles = $tab === 'shared'
            ? self::sharedTiles($shared, $query)
            : self::tiles($query === ''
                ? $topOf($tab === 'archived')
                : $projects->filter(fn (Client $p): bool => ($p->archived_at !== null) === ($tab === 'archived') && self::matches($query, $p->name, $p->description)),
                $byId, $children, $sort, $query !== '');

        return ['none' => $projects->isEmpty(), 'tab' => $tab, 'counts' => $counts, 'sharing' => $sharing, 'tiles' => $tiles];
    }

    /** Its name holds the search, capitals and accents aside. */
    public static function matches(string $query, ?string ...$texts): bool
    {
        $fold = fn (string $s): string => mb_strtolower(\Normalizer::normalize($s, \Normalizer::FORM_D) !== false
            ? (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($s, \Normalizer::FORM_D)) : $s);
        $q = $fold(trim($query));

        return $q === '' || collect($texts)->contains(fn (?string $t): bool => $t !== null && str_contains($fold($t), $q));
    }

    /**
     * The order of the cards: pinned first, then the latest activity (none last), the newest, or by name; ties by name.
     *
     * @param  array<string, array{count: int, files: int, last: ?string}>  $totals
     */
    public static function order(Collection $list, string $sort, array $totals): Collection
    {
        return $list->sort(function (Client $a, Client $b) use ($sort, $totals): int {
            if ($a->pinned !== $b->pinned) {
                return $a->pinned ? -1 : 1;
            }
            if ($sort === 'activity') {
                $x = $totals[(string) $a->id]['last'] ?? null;
                $y = $totals[(string) $b->id]['last'] ?? null;
                if ($x !== $y) {
                    return $x === null ? 1 : ($y === null ? -1 : strcmp((string) $y, (string) $x));
                }
            }
            if ($sort === 'created' && (string) $a->created_at !== (string) $b->created_at) {
                return strcmp((string) $b->created_at, (string) $a->created_at);
            }

            return strcmp(mb_strtolower($a->name), mb_strtolower($b->name)) ?: strcmp((string) $a->id, (string) $b->id);
        })->values();
    }

    /** "3 recordings · 1 file · Last call Today", in the console's language. */
    public static function line(int $count, int $files, ?string $last): string
    {
        $parts = [$count === 0 ? __('No recordings yet') : trans_choice(':count recording|:count recordings', $count, ['count' => Number::format($count)])];
        if ($files > 0) {
            $parts[] = trans_choice(':count file|:count files', $files, ['count' => Number::format($files)]);
        }
        if ($count > 0 && $last !== null) {
            // In the person's own day (their zone, else the site's), as everything else the console dates.
            $zone = app(SettingsRepository::class)->consoleTimezone();
            $parts[] = __('Last call :date', ['date' => self::day(Carbon::parse($last, 'UTC')->setTimezone($zone), Carbon::now($zone))]);
        }

        return implode(' · ', $parts);
    }

    /**
     * A last call's day as the apps' card writes it (desktop whenParts): "Today", "Yesterday", else the day and its short
     * month, "24 Dec" ("آج", "کل", "24 دسمبر"), of another year with that year.
     */
    public static function day(CarbonInterface $at, CarbonInterface $now): string
    {
        return match (true) {
            $at->isSameDay($now) => __('Today'),
            $at->isSameDay($now->copy()->subDay()) => __('Yesterday'),
            default => ConsoleDates::isOtherYear($at, $now) ? ConsoleDates::format($at, 'j M Y', 'j F Y') : ConsoleDates::format($at, 'j M', 'j F'),
        };
    }

    /**
     * @param  Collection<string, Client>  $byId
     * @param  Collection<string, Collection<int, Client>>  $children
     * @return list<array<string, mixed>>
     */
    private static function tiles(Collection $list, Collection $byId, Collection $children, string $sort, bool $searching): array
    {
        $totals = [];
        $total = function (Client $p, int $depth = 0) use (&$total, &$totals, $children): array {
            $id = (string) $p->id;
            if (isset($totals[$id])) {
                return $totals[$id];
            }
            $sum = ['count' => (int) $p->capture_sessions_count, 'files' => (int) $p->files_count, 'last' => $p->capture_sessions_max_started_at !== null ? (string) $p->capture_sessions_max_started_at : null];
            // Three levels at most (ProjectTree); the depth guard keeps a broken parent loop from running away.
            foreach ($depth < 5 ? $children->get($id, collect()) : [] as $child) {
                $c = $total($child, $depth + 1);
                $sum['count'] += $c['count'];
                $sum['files'] += $c['files'];
                $sum['last'] = $sum['last'] === null || ($c['last'] !== null && strcmp($c['last'], $sum['last']) > 0) ? ($c['last'] ?? $sum['last']) : $sum['last'];
            }

            return $totals[$id] = $sum;
        };
        $list->each(fn (Client $p) => $total($p));
        // Each card's member avatars: the people its Members tab shows, read for every card at once.
        $me = auth()->user();
        $members = $me instanceof User && $list->isNotEmpty() ? ProjectMembers::ofMany($list, $me) : [];

        return self::order($list, $sort, $totals)->map(function (Client $p) use ($totals, $byId, $searching, $members, $me): array {
            $t = $totals[(string) $p->id];
            $path = [];
            for ($up = $p->parent_id !== null ? $byId->get((string) $p->parent_id) : null, $n = 0; $up !== null && $n < 5; $n++) {
                array_unshift($path, $up->name);
                $up = $up->parent_id !== null ? $byId->get((string) $up->parent_id) : null;
            }

            return ['id' => (string) $p->id, 'name' => $p->name, 'url' => ClientResource::getUrl('view', ['record' => $p->id]),
                'looks' => ProjectLooks::of($p), 'description' => filled($p->description) ? (string) $p->description : null,
                'line' => self::line($t['count'], $t['files'], $t['last']), 'pinned' => (bool) $p->pinned,
                'archived' => $p->archived_at !== null, 'context' => $searching && $path !== [] ? __('In :name', ['name' => implode(' › ', $path)]) : null,
                'members' => $me instanceof User && isset($members[(string) $p->id]) ? MemberAvatars::of($members[(string) $p->id], $me) : null];
        })->all();
    }

    /** @return Collection<int, SentItem> the projects teammates sent the person, newest first */
    private static function shared(): Collection
    {
        $person = auth()->user();
        if (! $person instanceof User) {
            return collect();
        }

        return app(Teammates::class)->receivedQuery($person)->where('kind', 'project')->with(['sender', 'client'])
            ->latest('sent_at')->limit(self::MAX)->get();
    }

    /**
     * @param  Collection<int, SentItem>  $shared
     * @return list<array<string, mixed>>
     */
    private static function sharedTiles(Collection $shared, string $query): array
    {
        return $shared->filter(fn (SentItem $i): bool => $i->client instanceof Client && self::matches($query, $i->client->name, $i->note))
            ->map(function (SentItem $i): array {
                $from = filled($i->sender?->name) ? __('From :name', ['name' => $i->sender->name]) : __('Shared with me');

                // No member avatars: who else can open it is for its maker's Members tab only.
                return ['id' => 'shared-'.$i->id, 'name' => $i->client->name, 'url' => SharedWithMe::getUrl(),
                    'looks' => ProjectLooks::of($i->client), 'description' => filled($i->note) ? (string) $i->note : null,
                    'line' => $i->saved_at !== null ? $from.' · '.__('Saved') : $from,
                    'pinned' => false, 'archived' => false, 'context' => null, 'shared' => true, 'members' => null];
            })->values()->all();
    }
}

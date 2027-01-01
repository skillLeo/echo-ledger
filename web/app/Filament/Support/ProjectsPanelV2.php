<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SourceApp;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\Library\LibraryFilters;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Support\Carbon;

/**
 * The redesigned Projects panel (projects_v2, PROJECTS_REDESIGN.md 1; the desktop's ProjectsSidebar): All projects, then
 * Pinned, Projects (each project's folders nested in it) and Archived. Each project row has its mark, its name and, when
 * it holds anything, a chevron that shows its folders and its 5 newest recordings with "View all". The projects are the
 * panel's own (Shell::projects: the person's, in this workspace); the recordings are read in one query, the Library's
 * rows of the person in this workspace (its scopes and Trash rule), at most 5 for each project.
 */
final class ProjectsPanelV2
{
    /** How many of a project's newest recordings an open row shows. */
    public const NEWEST = 5;

    /**
     * @return array{all: array{url: string, active: bool}, sort: string, recording: string|null, create: string|null, pinned: list<array<string, mixed>>,
     *     projects: list<array<string, mixed>>, archived: list<array<string, mixed>>, archivedOpen: bool}
     */
    public static function data(): array
    {
        $empty = ['all' => ['url' => '', 'active' => false], 'sort' => 'name', 'recording' => null, 'create' => null, 'pinned' => [], 'projects' => [], 'archived' => [], 'archivedOpen' => false];
        if (! ClientResource::canAccess()) {
            return $empty;
        }
        $routes = request()->route()?->getName() !== null;
        $onList = $routes && request()->routeIs('filament.app.resources.clients.index');
        $show = $onList ? (string) request()->query('show', '') : null;
        // The project whose page is open (its row is marked), as the panel's other rows know it (ConsoleV2Nav::projects).
        $record = request()->route('record');
        $record = is_object($record) && isset($record->id) ? (string) $record->id : (is_scalar($record) ? (string) $record : null);
        $current = $routes && request()->routeIs('filament.app.resources.clients.view') ? $record : null;
        $projects = Shell::projects();
        $archivedProjects = Shell::projects(archived: true);
        // Each one's own colour and initials, when it has them (the server's project looks, 2.0.0-cd), in one query.
        $looks = Client::query()->whereIn('id', array_column([...$projects, ...$archivedProjects], 'id'))->get(['id', 'name', 'avatar', 'icon', 'color_token'])
            ->mapWithKeys(fn (Client $client): array => [(string) $client->id => ProjectLooks::of($client)])->all();
        $live = self::rows($projects, $current, $looks);
        $archived = self::rows($archivedProjects, $current, $looks);
        $newest = self::newest(array_merge(array_keys($live['byId']), array_keys($archived['byId'])));

        // A pinned project or folder is under Pinned only, never in its project as well (the desktop's rule).
        $pinned = array_values(array_filter($live['byId'], fn (array $p): bool => $p['pinned']));
        $top = array_values(array_filter($live['top'], fn (array $p): bool => ! $p['pinned']));
        $liveRow = fn (array $row): array => self::nest($row, $live['children'], $newest, 0, true);
        $archivedRow = fn (array $row): array => self::nest($row, $archived['children'], $newest, 0, false);

        // Sort projects: by name (the panel's order already), or Recent, the newest recording first (none after, by name).
        $recent = Shell::preferences()['projects_sort'] === 'recent';
        $order = function (array $rows) use ($recent): array {
            if ($recent) {
                $at = array_flip(array_column($rows, 'id'));
                usort($rows, fn (array $a, array $b): int => $b['activity'] <=> $a['activity'] ?: $at[$a['id']] <=> $at[$b['id']]);
            }

            return $rows;
        };

        return [
            'all' => ['url' => ClientResource::getUrl('index'), 'active' => $onList && $show === ''],
            'sort' => $recent ? 'recent' : 'name',
            'recording' => $routes && request()->routeIs('filament.app.resources.sessions.view') ? $record : null,
            'create' => ! ConsoleAccess::readOnly() && ClientResource::canCreate() ? ClientResource::getUrl('create') : null,
            'pinned' => $order(array_map($liveRow, $pinned)),
            'projects' => $order(array_map($liveRow, $top)),
            'archived' => $order(array_map($archivedRow, $archived['top'])),
            'archivedOpen' => $show === 'archived' || in_array(true, array_column($archived['byId'], 'active'), true),
        ];
    }

    /**
     * The panel's flat list (each folder after its project, with its depth) as a tree: the rows by id, the top ones and
     * each one's folders.
     *
     * @param  list<array{id: string, name: string, pinned: bool, depth: int, count: int, url: string}>  $flat
     * @param  array<string, array{color: string, drawn: string, initials: string}>  $looks  each project's look by id
     * @return array{byId: array<string, array<string, mixed>>, top: list<array<string, mixed>>, children: array<string, list<array<string, mixed>>>}
     */
    private static function rows(array $flat, ?string $current, array $looks): array
    {
        $byId = [];
        $top = [];
        $children = [];
        $parents = [];
        foreach ($flat as $p) {
            $row = ['id' => $p['id'], 'name' => $p['name'], 'count' => $p['count'], 'url' => $p['url'], 'active' => $current === $p['id'], 'pinned' => (bool) $p['pinned'],
                'looks' => $looks[$p['id']] ?? ProjectLooks::of(new Client(['name' => $p['name']]))];
            $byId[$p['id']] = $row;
            $depth = (int) $p['depth'];
            $parents[$depth] = $p['id'];
            if ($depth === 0) {
                $top[] = $row;
            } else {
                $children[$parents[$depth - 1]][] = $row;
            }
        }

        return ['byId' => $byId, 'top' => $top, 'children' => $children];
    }

    /**
     * Each project's newest recordings, the newest first, at most NEWEST each, in one query: the person's own rows in this
     * workspace that are not in Trash, as the Library lists them.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{id: string, title: string, icon: string, when: string, iso: string, url: string, activity: int}>>
     */
    private static function newest(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $columns = ['id', 'client_id', 'title', 'title_by_person', 'title_auto', 'caller_name', 'caller_number', 'caller_source', 'source_app', 'origin', 'file_name', 'started_at'];
        $ranked = CaptureSession::query()->where('workspace_id', (int) CurrentWorkspace::id())->ofPerson()->whereIn('client_id', $ids)
            ->select(array_map(fn (string $c): string => 'capture_sessions.'.$c, $columns))
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY capture_sessions.client_id ORDER BY capture_sessions.started_at DESC, capture_sessions.id DESC) AS el_rank');
        // The inner query keeps the model's scopes (workspace, person, Trash); the outer one only picks the first five.
        $rows = CaptureSession::query()->withoutGlobalScopes()->fromSub($ranked->toBase(), 'capture_sessions')
            ->where('el_rank', '<=', self::NEWEST)->orderBy('client_id')->orderBy('el_rank')->get($columns);
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $now = Carbon::now($zone);
        $out = [];
        foreach ($rows as $session) {
            $imported = LibraryFilters::source($session->source_app->value, $session->origin) === 'imported';
            $out[(string) $session->client_id][] = [
                'id' => (string) $session->id,
                'title' => $session->displayTitle(),
                'icon' => $imported ? 'file' : V2RecordingRow::glyph($session->source_app ?? SourceApp::Other),
                'when' => self::shortWhen($session->started_at->copy()->setTimezone($zone), $now),
                'iso' => $session->started_at->toIso8601ZuluString(),
                'url' => CaptureSessionResource::getUrl('view', ['record' => $session->id]),
                'activity' => (int) $session->started_at->getTimestampMs(),
            ];
        }

        return $out;
    }

    /**
     * A short time for a row (the desktop's shortWhen): the time today ("5:00 PM"), the day in the last week ("Tue"),
     * else the date ("20 Dec", of another year "20 Dec 2026"), in the console's language.
     */
    public static function shortWhen(Carbon $at, Carbon $now): string
    {
        if ($at->isSameDay($now)) {
            return ConsoleDates::time($at, Shell::timeFormat());
        }
        $days = (int) $at->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());

        return $at->copy()->locale(app()->getLocale())->translatedFormat(match (true) {
            $days > 0 && $days < 7 => 'D',
            ConsoleDates::isOtherYear($at, $now) => 'j M Y',
            default => 'j M',
        });
    }

    /**
     * A project's row with its folders (three levels at most, a pinned folder left out where Pinned shows it) and its
     * newest recordings; it opens when it holds either.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, list<array<string, mixed>>>  $children
     * @param  array<string, list<array<string, mixed>>>  $newest
     * @return array<string, mixed>
     */
    private static function nest(array $row, array $children, array $newest, int $depth, bool $skipPinned): array
    {
        $items = $newest[$row['id']] ?? [];
        $folders = $depth >= 3 ? [] : array_values(array_filter($children[$row['id']] ?? [], fn (array $c): bool => ! ($skipPinned && $c['pinned'])));
        $folders = array_map(fn (array $c): array => self::nest($c, $children, $newest, $depth + 1, $skipPinned), $folders);

        return $row + ['depth' => $depth, 'folders' => $folders, 'items' => $items, 'activity' => $items[0]['activity'] ?? 0,
            'more' => (int) $row['count'] > count($items), 'can_open' => $folders !== [] || $items !== []];
    }
}

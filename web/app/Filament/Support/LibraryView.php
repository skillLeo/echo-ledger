<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Titles\TitleSql;
use App\Stt\LanguageChoice;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Group by and Sort by in the console's Library (since v1.5, Phase 1C, D1–D4): the toolbar menus' choices, the groups
 * (a header with the name and how many recordings it holds, collapsible, sticky, with a select box for the whole group)
 * and the order within them, remembered per person and per view (Profile's `console_preferences`).
 */
final class LibraryView
{
    /** @var array<string, string> */
    public const GROUPS = [
        'date' => 'Date',
        'app' => 'App / Type',
        'project' => 'Project',
        'language' => 'Language',
        'status' => 'Status',
        'device' => 'Device',
        'none' => 'None',
    ];

    /** @var array<string, string> */
    public const SORTS = [
        'newest' => 'Newest',
        'oldest' => 'Oldest',
        'longest' => 'Longest',
        'shortest' => 'Shortest',
        'name' => 'Name A–Z',
        'opened' => 'Recently opened',
    ];

    public const DEFAULT_GROUP = 'date';

    /** A group title in the console's language (since W-213 the classic Library's too; English reads exactly as before). */
    private static function words(string $title): string
    {
        return __($title);
    }

    /**
     * Group by in the v2.0 Library, in the console's language (parity plan 3: date, source, project, language, status,
     * device, none). The app's group is named Source there, as its filter is.
     *
     * @return array<string, string>
     */
    public static function v2Groups(): array
    {
        return array_map(fn (string $label): string => __($label), array_replace(self::GROUPS, ['app' => 'Source']));
    }

    public const DEFAULT_SORT = 'newest';

    /** The day [$r] was recorded, in the console's time zone ("2026-11-15"): the Library's date groups. */
    public static function dayKey(CaptureSession $r): string
    {
        return $r->started_at->copy()->setTimezone(app(SettingsRepository::class)->consoleTimezone())->format('Y-m-d');
    }

    /**
     * The heading of [$r]'s day in the Library's date groups (and a project's Recordings tab): Today, Yesterday, else the
     * day in the console's language, since W-213 in the classic Library too ("اتوار، 15 نومبر"; English stays exactly as
     * before: "Sunday, Nov 15").
     */
    public static function dayTitle(CaptureSession $r): string
    {
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $at = $r->started_at->copy()->setTimezone($zone);
        $now = Carbon::now($zone);

        return match (true) {
            $at->isSameDay($now) => __('Today'),
            $at->isSameDay($now->copy()->subDay()) => __('Yesterday'),
            ConsoleV2::library() => $at->locale(app()->getLocale())->translatedFormat($at->year === $now->year ? 'l, j F' : 'l, j F Y'),
            default => ConsoleDates::dayHeading($at, $now),
        };
    }

    /** @return list<Group> */
    public static function groups(): array
    {
        $zone = fn (): string => app(SettingsRepository::class)->consoleTimezone();
        // Since v2.0 (ui_v2.library) pinned recordings head the date groups in a section of their own, "Pinned · 4",
        // as in the apps (parity plan 3); the days below hold the rest.
        $v2Pinned = fn (): bool => ConsoleV2::library();
        $dateKey = fn (CaptureSession $r): string => $v2Pinned() && $r->pinned ? self::PINNED : self::dayKey($r);

        return [
            self::group('date', $dateKey, fn (CaptureSession $r): string => $v2Pinned() && $r->pinned ? __('Pinned') : self::dayTitle($r), function (Builder $q, string $key) use ($zone, $v2Pinned): Builder {
                if ($v2Pinned() && $key === self::PINNED) {
                    return $q->where($q->qualifyColumn('pinned'), true);
                }
                $start = Carbon::parse($key, $zone())->startOfDay()->utc();
                if ($v2Pinned()) {
                    $q->where($q->qualifyColumn('pinned'), false);
                }

                return $q->where($q->qualifyColumn('started_at'), '>=', $start)->where($q->qualifyColumn('started_at'), '<', $start->copy()->addDay());
            }, fn (Builder $q, string $direction): Builder => ($v2Pinned() ? $q->orderByDesc($q->qualifyColumn('pinned')) : $q)->orderBy($q->qualifyColumn('started_at'), $direction)),
            self::group('app', fn (CaptureSession $r): string => $r->source_app->value, fn (CaptureSession $r): string => self::words((string) $r->source_app->getLabel()),
                fn (Builder $q, string $key): Builder => $q->where($q->qualifyColumn('source_app'), $key),
                fn (Builder $q, string $direction): Builder => $q->orderBy($q->qualifyColumn('source_app'), $direction)),
            self::group('project', fn (CaptureSession $r): string => $r->client_id ?? 'none', fn (CaptureSession $r): string => $r->client->name ?? self::words(ConsoleV2::library() ? 'No project' : 'Inbox'),
                fn (Builder $q, string $key): Builder => $key === 'none' ? $q->whereNull($q->qualifyColumn('client_id')) : $q->where($q->qualifyColumn('client_id'), $key),
                fn (Builder $q, string $direction): Builder => $q->orderBy(Client::query()->select('name')->whereColumn('clients.id', 'capture_sessions.client_id')->limit(1), $direction)),
            self::group('language', fn (CaptureSession $r): string => LanguageChoice::normalize($r->language) ?? 'auto',
                fn (CaptureSession $r): string => self::words(LanguageChoice::normalize($r->language) === null ? 'Automatic' : LanguageChoice::label($r->language)),
                fn (Builder $q, string $key): Builder => $key === 'auto'
                    ? $q->where(fn (Builder $w): Builder => $w->whereNull($q->qualifyColumn('language'))->orWhere($q->qualifyColumn('language'), '')->orWhere($q->qualifyColumn('language'), 'auto'))
                    : $q->where($q->qualifyColumn('language'), $key),
                fn (Builder $q, string $direction): Builder => $q->orderBy($q->qualifyColumn('language'), $direction)),
            self::group('status', fn (CaptureSession $r): string => $r->status->value, fn (CaptureSession $r): string => self::words((string) $r->status->getLabel()),
                fn (Builder $q, string $key): Builder => $q->where($q->qualifyColumn('status'), $key),
                fn (Builder $q, string $direction): Builder => $q->orderBy($q->qualifyColumn('status'), $direction)),
            self::group('device', fn (CaptureSession $r): string => $r->device_id !== null ? (string) $r->device_id : 'none:'.$r->source_device->value,
                fn (CaptureSession $r): string => self::words(CaptureSessionsTable::deviceLabel($r)),
                fn (Builder $q, string $key): Builder => str_starts_with($key, 'none:')
                    ? $q->whereNull($q->qualifyColumn('device_id'))->where($q->qualifyColumn('source_device'), substr($key, 5))
                    : $q->where($q->qualifyColumn('device_id'), $key),
                fn (Builder $q, string $direction): Builder => $q->orderBy(Device::query()->select('name')->whereColumn('devices.id', 'capture_sessions.device_id')->limit(1), $direction)
                    ->orderBy($q->qualifyColumn('source_device'), $direction)),
        ];
    }

    /**
     * One group: its key and title per recording, how to narrow the list to one key (for the count and the select
     * box) and how to order by it.
     *
     * @param  Closure(CaptureSession): string  $key
     * @param  Closure(CaptureSession): string  $title
     * @param  Closure(Builder<CaptureSession>, string): Builder<CaptureSession>  $scope
     * @param  Closure(Builder<CaptureSession>, string): Builder<CaptureSession>  $order
     */
    private static function group(string $id, Closure $key, Closure $title, Closure $scope, Closure $order): Group
    {
        return Group::make($id)
            ->label(__(self::GROUPS[$id]))
            // Since v2.0 the v2.0 Library's group headers are the day alone ("Today"), as in the apps.
            ->titlePrefixedWithLabel(! ConsoleV2::library())
            ->collapsible()
            ->getKeyFromRecordUsing(fn (CaptureSession $record): string => $key($record))
            ->getTitleFromRecordUsing(fn (CaptureSession $record): string => $title($record))
            // The count of the whole group (every page), as the select box selects it: one query for all the groups.
            ->getDescriptionFromRecordUsing(function (CaptureSession $record, HasTable $livewire) use ($id, $key): string {
                $count = count(self::buckets($id, $livewire)[$key($record)] ?? []);

                return trans_choice(':count recording|:count recordings', $count, ['count' => number_format($count)]);
            })
            ->scopeQueryByKeyUsing(fn (Builder $query, ?string $key): Builder => $scope($query, (string) $key))
            ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $order($query, $direction));
    }

    /** The key of the v2.0 Library's Pinned section (never a day). */
    public const PINNED = 'pinned';

    /** The columns each group's key is made from. */
    private const COUNT_COLUMNS = [
        'date' => ['started_at', 'pinned'], 'app' => ['source_app'], 'project' => ['client_id'], 'language' => ['language'],
        'status' => ['status'], 'device' => ['device_id', 'source_device'],
    ];

    /** @var array<string, array<string, list<string>>> group => key => its recordings' ids, for the render under way */
    private static array $buckets = [];

    public static function forgetCounts(): void
    {
        self::$buckets = [];
    }

    /**
     * The ids of the filtered list's recordings per key of the group, read with one query for all the groups (their
     * counts and their select boxes; a day in the console's time zone is worked out here).
     *
     * @return array<string, list<string>>
     */
    public static function buckets(string $id, HasTable $livewire): array
    {
        if (isset(self::$buckets[$id])) {
            return self::$buckets[$id];
        }
        $key = self::keyOf($id);
        $raw = self::rawKeyOf($id);
        $query = $livewire->getFilteredTableQuery();
        $buckets = [];
        if ($query !== null && $key !== null) {
            $columns = array_map(fn (string $c): string => 'capture_sessions.'.$c, ['id', ...self::COUNT_COLUMNS[$id]]);
            foreach ((clone $query)->withoutEagerLoads()->reorder()->toBase()->select($columns)->get() as $row) {
                $values = (array) $row;
                // Since U9b (2,000+ recordings): the key straight from the row, as the group itself works it out, rather
                // than a model and Filament's evaluation for each one (seconds on a large library).
                $buckets[$raw !== null ? $raw($values) : $key((new CaptureSession)->setRawAttributes($values))][] = (string) $values['id'];
            }
        }

        return self::$buckets[$id] = $buckets;
    }

    /**
     * A group's key from a row's raw columns (COUNT_COLUMNS), the same as the group's own key (keyOf) without a model:
     * the day in the console's time zone, or Pinned first in the new Library; the app; the project or none; the
     * language or auto; the status; the device or none:<kind>. LibraryViewTest holds the two to the same keys.
     *
     * @return (Closure(array<string, mixed>): string)|null
     */
    public static function rawKeyOf(string $id): ?Closure
    {
        $stored = new DateTimeZone((string) config('app.timezone', 'UTC'));
        $zone = new DateTimeZone(app(SettingsRepository::class)->consoleTimezone());
        $pinnedFirst = ConsoleV2::library();

        return match ($id) {
            'date' => fn (array $v): string => $pinnedFirst && (bool) $v['pinned'] ? self::PINNED
                : (new DateTimeImmutable((string) $v['started_at'], $stored))->setTimezone($zone)->format('Y-m-d'),
            'app' => fn (array $v): string => (string) $v['source_app'],
            'project' => fn (array $v): string => $v['client_id'] !== null ? (string) $v['client_id'] : 'none',
            'language' => fn (array $v): string => LanguageChoice::normalize(is_string($v['language']) ? $v['language'] : null) ?? 'auto',
            'status' => fn (array $v): string => (string) $v['status'],
            'device' => fn (array $v): string => $v['device_id'] !== null ? (string) $v['device_id'] : 'none:'.$v['source_device'],
            default => null,
        };
    }

    /** @return (Closure(CaptureSession): string)|null */
    public static function keyOf(string $id): ?Closure
    {
        foreach (self::groups() as $group) {
            if ($group->getId() === $id) {
                return fn (CaptureSession $record): string => (string) $group->getStringKey($record);
            }
        }

        return null;
    }

    /**
     * The order within the groups (or of the whole list without them).
     *
     * @param  Builder<CaptureSession>  $query
     * @return Builder<CaptureSession>
     */
    public static function applySort(Builder $query, string $sort, ?int $userId): Builder
    {
        $started = $query->qualifyColumn('started_at');
        $length = $query->qualifyColumn('duration_ms');

        return match ($sort) {
            'oldest' => $query->orderBy($started),
            'longest' => $query->orderByRaw("CASE WHEN {$length} IS NULL THEN 1 ELSE 0 END")->orderByDesc($length)->orderByDesc($started),
            'shortest' => $query->orderByRaw("CASE WHEN {$length} IS NULL THEN 1 ELSE 0 END")->orderBy($length)->orderByDesc($started),
            // Since 2.0.0-k by the title shown (TitleSql): the person's own, the person called, the stored title, the app.
            'name' => TitleSql::orderByShown($query)->orderByDesc($started),
            'opened' => $query->orderByRaw('CASE WHEN (SELECT MAX(opened_at) FROM session_opens WHERE session_opens.capture_session_id = capture_sessions.id AND session_opens.user_id = ?) IS NULL THEN 1 ELSE 0 END', [(int) $userId])
                ->orderByRaw('(SELECT MAX(opened_at) FROM session_opens WHERE session_opens.capture_session_id = capture_sessions.id AND session_opens.user_id = ?) DESC', [(int) $userId])
                ->orderByDesc($started),
            // The new Library breaks a tie by id, as the recording page's Previous / Next walk it.
            default => ConsoleV2::library() ? $query->orderByDesc($started)->orderByDesc($query->qualifyColumn('id')) : $query->orderByDesc($started),
        };
    }

    /** The direction the groups go in: the newest day first unless the list is sorted oldest first; names A–Z. */
    public static function groupDirection(string $group, string $sort): string
    {
        return $group === 'date' && $sort !== 'oldest' ? 'desc' : 'asc';
    }

    /**
     * The person's choice for one view of the Library, or the defaults.
     *
     * @return array{group: string, sort: string}
     */
    public static function remembered(?User $user, string $view): array
    {
        $saved = is_array($user?->console_preferences) ? ($user->console_preferences['library'][$view] ?? null) : null;
        $group = is_array($saved) && is_string($saved['group'] ?? null) && isset(self::GROUPS[$saved['group']]) ? $saved['group'] : self::DEFAULT_GROUP;
        $sort = is_array($saved) && is_string($saved['sort'] ?? null) && isset(self::SORTS[$saved['sort']]) ? $saved['sort'] : self::DEFAULT_SORT;

        return ['group' => $group, 'sort' => $sort];
    }

    public static function remember(User $user, string $view, string $group, string $sort): void
    {
        $preferences = is_array($user->console_preferences) ? $user->console_preferences : [];
        $library = is_array($preferences['library'] ?? null) ? $preferences['library'] : [];
        $library[mb_substr($view, 0, 64)] = ['group' => $group, 'sort' => $sort];
        // A handful of views at most; the oldest choices go first.
        $preferences['library'] = array_slice($library, -40, null, true);
        $user->forceFill(['console_preferences' => $preferences])->save();
    }
}

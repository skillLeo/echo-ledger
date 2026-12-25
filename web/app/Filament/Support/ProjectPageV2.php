<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SourceApp;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CaptureSession;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Library\LibraryFilters;
use App\Services\SettingsRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A project's page in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 3; the apps' ProjectOverview.tsx):
 * its Overview's summary, read from its own brief and memory (what it is, its open questions, its last decisions),
 * which costs nothing to read and shows only while its AI is on; and its newest recordings as short rows. The tabs and
 * the header are the page's (ViewClient).
 */
final class ProjectPageV2
{
    /** At most this many recent recordings, open questions and decisions (the contract's Overview). */
    public const MAX = 5;

    /**
     * The Recordings tab's groups, newest first (the apps' dayGroup, desktop/src/lib/library.ts): English, as the keys of
     * their words in the console's language.
     */
    public const PERIODS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'earlier' => 'Earlier'];

    /**
     * The group a recording made at [$at] sits in on the Recordings tab, by calendar days in the console's time zone, as
     * the apps count them: today, yesterday, the 5 days before (This week), else Earlier.
     */
    public static function period(CarbonInterface $at, ?CarbonInterface $now = null): string
    {
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $day = Carbon::instance($at)->setTimezone($zone)->startOfDay();
        $today = Carbon::instance($now ?? now())->setTimezone($zone)->startOfDay();
        // Whole days, so a day of 23 or 25 hours (a clock change) still counts as one.
        $days = (int) round($day->diffInDays($today, false));

        return match (true) {
            $days <= 0 => 'today',
            $days === 1 => 'yesterday',
            $days < 7 => 'week',
            default => 'earlier',
        };
    }

    /**
     * The Overview's summary as the page draws it, from the server's (ProjectOverview, docs/API.md "GET
     * /api/clients/{id}/overview"): what the project is, its open questions and its decisions (with their day), each
     * line from a call linked to that moment of it. Null while its AI can't run; `working` while its first brief is
     * written; null too when it has nothing to say yet.
     *
     * @param  array<string, mixed>|null  $summary
     * @return array{status: string, what: ?string, open: list<array{text: string, day: ?string, url: ?string, from: ?string}>, decisions: list<array{text: string, day: ?string, url: ?string, from: ?string}>}|null
     */
    public static function summary(?array $summary, ?CarbonInterface $now = null): ?array
    {
        if ($summary === null) {
            return null;
        }
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $year = Carbon::instance($now ?? now())->setTimezone($zone)->year;
        $line = function (array $item) use ($year): array {
            $source = is_array($item['source'] ?? null) ? $item['source'] : [];
            $call = ($source['type'] ?? null) === 'call' && is_string($source['id'] ?? null) ? $source['id'] : null;
            $ms = is_int($source['at_ms'] ?? null) ? $source['at_ms'] : null;
            $day = is_string($item['happened_on'] ?? null) ? Carbon::parse($item['happened_on']) : null;

            return ['text' => (string) ($item['text'] ?? ''),
                'day' => $day?->locale(app()->getLocale())->translatedFormat($day->year === $year ? 'j M' : 'j M Y'),
                'url' => $call !== null ? CaptureSessionResource::getUrl('view', ['record' => $call]).($ms !== null ? '?t='.$ms : '') : null,
                'from' => $call === null ? null : ($ms !== null ? __('From the call at :time', ['time' => ClientWorkspace::clock($ms)]) : __('From the call'))];
        };
        $drawn = ['status' => (string) ($summary['status'] ?? 'none'), 'what' => is_string($summary['what_it_is'] ?? null) ? $summary['what_it_is'] : null,
            'open' => array_map($line, array_values((array) ($summary['open_items'] ?? []))),
            'decisions' => array_map($line, array_values((array) ($summary['decisions'] ?? [])))];

        return $drawn['status'] === 'working' || $drawn['what'] !== null || $drawn['open'] !== [] || $drawn['decisions'] !== [] ? $drawn : null;
    }

    /**
     * The newest recordings as the Overview lists them: the type's glyph, the title, when (a time today, the weekday
     * this week, else the date) and the recording's page.
     *
     * @param  Collection<int, CaptureSession>  $sessions
     * @return list<array{id: string, title: string, icon: string, when: string, iso: string, url: string}>
     */
    public static function recent(Collection $sessions, ?Carbon $now = null): array
    {
        // As the panel's rows (ProjectsPanelV2): the console's own time zone.
        $zone = app(SettingsRepository::class)->consoleTimezone();
        $now = ($now ?? now())->copy()->setTimezone($zone);

        return $sessions->map(function (CaptureSession $s) use ($zone, $now): array {
            $at = Carbon::parse($s->started_at)->setTimezone($zone);

            return ['id' => (string) $s->id, 'title' => $s->displayTitle(),
                'icon' => LibraryFilters::source(($s->source_app ?? SourceApp::Other)->value, $s->origin) === 'imported' ? 'file' : V2RecordingRow::glyph($s->source_app ?? SourceApp::Other),
                'when' => ProjectsPanelV2::shortWhen($at, $now), 'iso' => $at->toIso8601String(),
                'url' => CaptureSessionResource::getUrl('view', ['record' => $s->id])];
        })->values()->all();
    }
}

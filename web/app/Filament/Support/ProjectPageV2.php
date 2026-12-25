<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SourceApp;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Models\CaptureSession;
use App\Models\ClientBrief;
use App\Models\ClientMemoryItem;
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
     * What the project is (the brief's goal) and its open questions and decisions, pinned first, then the newest; null
     * when there is nothing to say.
     *
     * @param  Collection<int, ClientMemoryItem>  $memory
     * @return array{what: ?string, open: list<string>, decisions: list<string>}|null
     */
    public static function summary(?ClientBrief $brief, Collection $memory): ?array
    {
        $goal = is_array($brief?->sections) && is_string($brief->sections['goal'] ?? null) ? trim($brief->sections['goal']) : '';
        $pick = fn (string $kind): array => $memory->where('kind', $kind)
            ->sortBy([fn (ClientMemoryItem $a, ClientMemoryItem $b): int => ((int) $b->pinned <=> (int) $a->pinned)
                ?: strcmp((string) $b->happened_on, (string) $a->happened_on)])
            ->take(self::MAX)->map(fn (ClientMemoryItem $i): string => (string) $i->text)->values()->all();
        $summary = ['what' => $goal !== '' ? $goal : null, 'open' => $pick('question'), 'decisions' => $pick('decision')];

        return $summary['what'] !== null || $summary['open'] !== [] || $summary['decisions'] !== [] ? $summary : null;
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

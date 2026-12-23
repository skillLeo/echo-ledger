<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\V2RecordingRow;
use App\Models\CaptureSession;
use App\Services\RetentionPolicy;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Collection;

/**
 * Home's "Recent recordings" in the new design, as the apps' Home has them (HomeV2): the person's last five recordings
 * in this workspace, newest first, each opening its page, and Open Library. The rows are the Library's own words
 * (V2RecordingRow): the source's mark, the title, the time and the length.
 */
class V2RecentRecordingsWidget extends Widget
{
    public const COUNT = 5;

    protected static ?int $sort = -8;

    /** Rendered with the page, as the lines above it: a card that pops in later would move the cards below it. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.v2.home-recent';

    /** Only for someone the Library is open to (ConsoleAccess: not a member or viewer while Settings closes the console). */
    public static function canView(): bool
    {
        return ConsoleV2::shell() && ConsoleV2::library() && CaptureSessionResource::canAccess();
    }

    /** @return array{rows: list<array<string, mixed>>, library: string} */
    protected function getViewData(): array
    {
        /** @var Collection<int, CaptureSession> $recent */
        $recent = RetentionPolicy::withTranscribing(CaptureSessionResource::getEloquentQuery())->orderByDesc('started_at')->orderByDesc('id')->limit(self::COUNT)->get();

        return [
            'rows' => $recent->map(fn (CaptureSession $session): array => V2RecordingRow::for($session) + ['url' => CaptureSessionResource::getUrl('view', ['record' => $session])])->values()->all(),
            'library' => CaptureSessionResource::getUrl('index'),
        ];
    }
}

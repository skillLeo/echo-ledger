<?php

declare(strict_types=1);

namespace App\Filament\Resources\CaptureSessions\Widgets;

use App\Filament\Support\ConsoleV2;
use App\Filament\Support\FirstDay;
use App\Filament\Support\OnTheWay;
use App\Models\User;
use App\Services\Workspaces\ConsoleAccess;
use Filament\Widgets\Widget;

/**
 * Get started above the new Library on a person's first day, as the apps' Library has it (LibraryTop): what EchoLedger
 * is for (Calls, Meetings or Interviews, or Not now), then the steps, with a sample recording to explore. Only where
 * the person can record and upload (not the small console), and gone once every step is done or × hides it.
 */
class FirstDayWidget extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.first-day';

    public static function canView(): bool
    {
        $user = auth()->user();

        if (! ConsoleV2::library() || ! $user instanceof User || ConsoleAccess::readOnly() || FirstDay::state($user)['hidden'] || ! FirstDay::decide($user)) {
            return false;
        }

        return FirstDay::steps($user, FirstDay::state($user)) !== null;
    }

    public function answer(string $use): void
    {
        if ($user = $this->person()) {
            FirstDay::answer($user, $use);
        }
    }

    public function notNow(): void
    {
        if ($user = $this->person()) {
            FirstDay::answer($user, 'skipped');
        }
    }

    /** Opened is enough: closing the sample ticks its step (ticking on open would close it with the card when it is the last). */
    public function sampleSeen(): void
    {
        if ($user = $this->person()) {
            FirstDay::sampleSeen($user);
        }
    }

    public function hide(): void
    {
        if ($user = $this->person()) {
            FirstDay::hide($user);
        }
    }

    /** @return array{way: bool, counts: array{now: string, begun: string}, steps: list<array{id: string, title: string, done: bool, action: string, url: string|null}>|null, ask: bool, uses: list<array{id: string, icon: string, title: string, line: string}>} */
    protected function getViewData(): array
    {
        $user = $this->person();
        $state = FirstDay::state($user);
        $steps = $user !== null && $state['eligible'] === true && ! $state['hidden'] ? FirstDay::steps($user, $state) : null;

        $done = count(array_filter($steps ?? [], fn (array $step): bool => $step['done']));
        $uploaded = collect($steps ?? [])->firstWhere('id', 'first')['done'] ?? true;
        $count = fn (int $n): string => __(':done of :total done', ['done' => $n, 'total' => count($steps ?? [])]);

        return [
            // Folded to one line while a file is on its way under it: what the page then needs the room for (filament.v2.importing).
            'way' => $steps !== null && OnTheWay::any(),
            'counts' => ['now' => $count($done), 'begun' => $count($done + ($uploaded ? 0 : 1))],
            'steps' => $steps,
            'ask' => $steps !== null && $state['use'] === null,
            'uses' => [
                ['id' => 'calls', 'icon' => 'heroicon-o-phone', 'title' => __('Calls'), 'line' => __('WhatsApp, phone and Zoom calls')],
                ['id' => 'meetings', 'icon' => 'heroicon-o-user-group', 'title' => __('Meetings'), 'line' => __('Teams, Meet and Zoom meetings')],
                ['id' => 'interviews', 'icon' => 'heroicon-o-briefcase', 'title' => __('Interviews'), 'line' => __('Practice, and get ready for the real one')],
            ],
        ];
    }

    /** The signed-in person, only where Get started shows (the small console changes nothing). */
    private function person(): ?User
    {
        $user = auth()->user();

        return $user instanceof User && ConsoleV2::library() && ! ConsoleAccess::readOnly() ? $user : null;
    }
}

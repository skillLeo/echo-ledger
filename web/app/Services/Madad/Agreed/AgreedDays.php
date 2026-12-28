<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Models\Client;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\Pack\AgreedInPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\SettingsRepository;
use App\Support\ServerNames;
use Illuminate\Support\Facades\Cache;

/**
 * Once an hour: a day that stands on a page both sides said yes to is today, where the owner is. Their bell says so, once for each
 * page and day, and leads to the page. It has no name, no price and no word of the page: a bell is saved as plain text and is read on
 * lock screens. Nobody else is told, and nothing is sent.
 */
final class AgreedDays
{
    /** Between these hours of the owner's clock: nobody is woken by it. */
    private const FROM = 8;

    private const UNTIL = 20;

    public function __construct(private readonly ActivityFeed $feed, private readonly SettingsRepository $settings, private readonly SignSwitch $signs) {}

    /** @return int how many bells rang */
    public function ring(): int
    {
        $rang = 0;
        foreach (ProjectFacts::withAgreedPages() as $project) {
            // One page that cannot be read never keeps the others waiting.
            $rang += rescue(fn (): int => $this->ringFor($project['client_id'], $project['user_id']), 0);
        }

        return $rang;
    }

    private function ringFor(string $projectId, int $userId): int
    {
        $owner = User::query()->whereNull('suspended_at')->whereNull('deletes_at')->find($userId);
        $now = now($this->settings->timezoneFor($owner));
        $looked = "madad-agreed-day:{$projectId}:{$now->toDateString()}";
        // Every project is read once on a day; the bell itself holds that it rings once, also when this is forgotten.
        if ($owner === null || $now->hour < self::FROM || $now->hour >= self::UNTIL || Cache::has($looked)) {
            return 0;
        }
        $file = Client::acrossPeople()->find($projectId);
        if ($file === null) {
            return 0;
        }
        $known = Known::of($file);
        $pages = array_unique(array_column(AgreedInPack::due($known, $now->toDateString(), $now->toDateString()), 'page'));
        $rang = 0;
        foreach ($pages as $page) {
            $isToSign = array_find($known->pages, static fn (AgreedPage $one): bool => $one->id === $page)?->page->kind === Kind::Agreement;
            if ($isToSign && ! $this->signs->isOn($owner, (int) $file->workspace_id)) {
                continue; // It has no address then, and a bell always leads somewhere.
            }
            $rang += (int) $this->feed->once($owner, ActivityFeed::PAGE_WAITS, implode(':', [ActivityFeed::PAGE_WAITS, 'day', $page, $now->toDateString()]),
                ActivityFeed::line('A day that you both agreed on is today'), ActivityFeed::line('Open the page to see what it is.'), 'heroicon-o-calendar-days',
                ServerNames::onMain(static fn (): string => route($isToSign ? 'madad.pages.send' : 'madad.pages.answer', ['page' => $page])), extra: ['agreement_id' => $page, 'client_id' => $projectId]);
        }
        Cache::put($looked, true, 86_400);

        return $rang;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\RequestLinksPage;
use App\Filament\Pages\SentByMe;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Pages\Shares;

/**
 * Shared as one view (UX-05): its page tabs With me · By me, and under By me what kind of sharing (My links · Request
 * links · Sent to people). Each is a page of its own; only the ones the person can open are offered.
 */
final class SharedTabs
{
    /** @var array<string, class-string> By me's kinds, in their order; the first open one is where By me lands */
    public const BY_ME = ['links' => Shares::class, 'requests' => RequestLinksPage::class, 'sent' => SentByMe::class];

    /** @return list<class-string> every page of Shared */
    public static function pages(): array
    {
        return [SharedWithMe::class, ...array_values(self::BY_ME)];
    }

    /**
     * With me · By me, for [$page]. When By me has kinds of its own to choose from, the open kind is the page and
     * By me is marked as the tab it is under (`current` "true").
     *
     * @return list<array{key: string, label: string, url: string, active: bool, current?: string}>
     */
    public static function tabs(mixed $page): array
    {
        $tabs = [];
        if (SharedWithMe::canAccess()) {
            $tabs[] = ['key' => 'with-me', 'label' => __('With me'), 'url' => SharedWithMe::getUrl(), 'active' => $page instanceof SharedWithMe];
        }
        $byMe = self::byMe($page);
        if ($byMe !== []) {
            $tabs[] = ['key' => 'by-me', 'label' => __('By me'), 'url' => $byMe[0]['url'], 'active' => collect($byMe)->contains('active', true),
                'current' => count($byMe) > 1 ? 'true' : 'page'];
        }

        return $tabs;
    }

    /** @return list<array{key: string, label: string, url: string, active: bool}> By me's kinds the person can open */
    public static function byMe(mixed $page): array
    {
        $labels = ['links' => __('My links'), 'requests' => __('Request links'), 'sent' => __('Sent to people')];
        $kinds = [];
        foreach (self::BY_ME as $key => $class) {
            if ($class::canAccess()) {
                $kinds[] = ['key' => $key, 'label' => $labels[$key], 'url' => $class::getUrl(), 'active' => $page instanceof $class];
            }
        }

        return $kinds;
    }
}

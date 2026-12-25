<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * The quiet link under the sign-in card's button ("Email me a code instead", "Send a new code") keeps clear of the button in
 * Urdu. Nastaliq's letters rise out of the 20 px line Filament gives a link, so they filled the 8 px between the two and
 * all but touched the button (BW-100).
 */
it('gives the link under the sign-in button Nastaliq\'s line and more room above it in Urdu', function () {
    $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/filament/admin/theme.css'))));

    expect($css)
        ->toContain("html[lang='ur'] .fi-simple-main .fi-sc-actions > .fi-ac.fi-width-full { row-gap: var(--space-4); }")
        ->toContain("html[lang='ur'] .fi-simple-main .fi-sc-actions > .fi-ac.fi-width-full > .fi-link { line-height: 28px; }");
});

it('draws that link right under the button\'s row, under the classes the rule names', function () {
    Filament::setCurrentPanel('app');
    app()->setLocale('ur');
    $user = User::factory()->create();

    $html = Livewire::test(Login::class)->fillForm(['email' => $user->email])->call('authenticate')->html();

    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $has = fn (string $class): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
    $links = (new DOMXPath($page))->query("//*[{$has('fi-sc-actions')}]/*[{$has('fi-ac')} and {$has('fi-width-full')}]/*[{$has('fi-link')}]");

    expect($links)->toHaveCount(1)
        ->and(trim((string) $links->item(0)?->textContent))->toBe(__('Email me a code instead', [], 'ur'));
});

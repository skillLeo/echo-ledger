<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Support\SettingsContext;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * An empty list says one sentence and offers one main button (C10 item 3). Share links and Sent by me are filled
 * from the Library, so their empty state leads there.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->person = Fx::user(['name' => 'Nida Shah']);
});

it('leads an empty list of share links or of things sent to the Library', function (string $url, string $sentence) {
    SettingsContext::forget();
    $html = (string) $this->actingAs($this->person, 'web')->get($url)->assertOk()->getContent();
    preg_match('~<div[^>]*class="[^"]*fi-ta-empty-state\b.*?</div>\s*</div>\s*</div>~s', $html, $empty);

    expect($empty[0] ?? '')->toContain(e($sentence))
        ->toMatch('~<a[^>]+href="'.preg_quote(e(CaptureSessionResource::getUrl('index')), '~').'"[^>]*>.*?Go to your Library~s');
})->with([
    'share links' => ['/app/shares', 'Use Share on a recording or a project to make a view-only link.'],
    'sent by me' => ['/app/shared-by-me', 'When you send a recording or a project to someone in this workspace, it appears here.'],
]);

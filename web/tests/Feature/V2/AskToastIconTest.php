<?php

declare(strict_types=1);

use App\Filament\Pages\Ask;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Blade;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * Three things the design pass saw: Ask's button stays off while Ask is not set up (the line under it says why), the
 * Assistant's glyph is the apps' headset and not Record's dot, and an Urdu toast's lines keep Nastaliq's room.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->person = $this->signInAsAdmin(['name' => 'Bilal Qureshi']);
    $this->isolatedStorage();
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [$this->person->id]);
    $this->project = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Acme']);
});

/** Whether the Ask form's own submit button in [$html] (by its class) is drawn turned off. */
function askSubmitOff(string $html, string $class): bool
{
    preg_match('~<button type="submit" class="'.preg_quote($class, '~').'"[^>]*>~', $html, $tag);
    expect($tag)->not->toBeEmpty();

    return preg_match('~\sdisabled(?:[\s=>])~', $tag[0]) === 1;
}

it('keeps the Ask page\'s button off while Ask is not set up, and on once it is', function () {
    $html = $this->panelComponent(Ask::class)->html();
    expect(askSubmitOff($html, 'v2-btn v2-btn-primary'))->toBeTrue()->and($html)->toContain('Ask is not available yet.');

    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $html = $this->panelComponent(Ask::class)->html();
    expect(askSubmitOff($html, 'v2-btn v2-btn-primary'))->toBeFalse()->and($html)->not->toContain('Ask is not available yet.');
});

it('keeps a project\'s Ask tab button off while Ask is not set up, and on once it is', function () {
    $tab = fn (): string => $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->set('tab', 'ask')->html();
    expect(askSubmitOff($tab(), 'el-pill el-pill-primary'))->toBeTrue();

    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    expect(askSubmitOff($tab(), 'el-pill el-pill-primary'))->toBeFalse();
});

it('draws the Assistant as the apps\' headset, outlined at rest and filled while it is open', function () {
    $rest = Blade::render('<x-el.v2.icon name="live" />');
    $open = Blade::render('<x-el.v2.icon name="live" :filled="true" />');
    $headset = 'M3 11a9 9 0 1 1 18 0';

    expect($rest)->toContain($headset)->not->toContain('r="8.5"')->toContain('fill="none"')
        ->and($open)->toContain($headset)->toContain('fill="currentColor"');
});

it('gives an Urdu toast\'s title and lines the Urdu caption\'s line height', function () {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/console.css')));

    expect(preg_match('~html\[lang=\'ur\'\]\s*:is\(\.fi-no-notification-title,\s*\.fi-no-notification-body\)\s*\{\s*line-height:\s*var\(--el-text-urdu-caption-line\);~', $css))->toBe(1);
});

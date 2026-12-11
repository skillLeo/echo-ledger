<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Services\InterfaceFlags;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PIN-01 (docs/PLAN_BUGS_PILL.md 6) on the new console: an on/off action says and draws what a press does. A pinned
 * recording offers Unpin with the pin slashed (the row's button and its tooltip, the right-click menu, the selection's
 * ⋮, the recording page); one not pinned Pin with the plain pin. The same for Mark as important ↔ Not important (the
 * star slashed) and Keep forever ↔ Delete with plan (the infinity slashed). Classic stays as it was (ClassicGoldenTest).
 */

/** The slash an "off" glyph is drawn with, corner to corner (resources/views/components/el/v2/icon.blade.php). */
const ON_OFF_SLASH = '<path d="M3 3l18 18"/>';
/** The console's pin (the row's button and the menus' Pin), never the star it used to borrow. */
const ON_OFF_PIN = '<path d="M9 4h6M10 4v5.5L7 13v1.5h10V13l-3-3.5V4M12 14.5V20"/>';

beforeEach(function () {
    $this->owner = Fx::user();
    $device = Fx::device($this->owner);
    $this->pinned = Fx::session($this->owner, $device, ['title' => 'Rate for 12 mm rebar', 'pinned' => true, 'important' => true, 'keep_forever' => true]);
    Fx::transcript($this->pinned, 'Rate per ton.');
    $this->plain = Fx::session($this->owner, $device, ['title' => 'Payment terms']);
    Fx::transcript($this->plain, 'Forty percent advance.');
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** The first <button> in $html whose opening tag has $marker, as drawn. */
function onOffButton(string $html, string $marker): string
{
    preg_match('~<button\b[^>]*'.preg_quote($marker, '~').'[^>]*>.*?</button>~s', $html, $m);

    return $m[0] ?? '';
}

/** An action's glyph as HTML (Filament takes an Htmlable for the console's own glyphs). */
function onOffIcon(mixed $icon): string
{
    return $icon instanceof Htmlable ? $icon->toHtml() : (string) (is_object($icon) && property_exists($icon, 'value') ? $icon->value : $icon);
}

it('draws a pinned row\'s button as Unpin with the pin slashed (the pin itself at rest), and another\'s as Pin with the plain pin', function () {
    $html = Livewire::test(ListCaptureSessions::class)->html();
    $unpin = onOffButton($html, 'data-pin="'.$this->pinned->id.'"');
    expect($unpin)->toContain('aria-label="Unpin"')->toContain('title="Unpin"')
        ->toContain(ON_OFF_SLASH)->toContain('v2-row-pin-off')
        // At rest a pinned row still shows that it is pinned: the pin, the slashed one only on hover or focus.
        ->toContain('v2-row-pin-on')->toContain(ON_OFF_PIN);
    $pin = onOffButton($html, 'data-pin="'.$this->plain->id.'"');
    expect($pin)->toContain('aria-label="Pin to the top"')->toContain(ON_OFF_PIN)->not->toContain(ON_OFF_SLASH);
    // The rows say what the selection's ⋮ reads: pinned and kept.
    expect($html)->toContain('data-recording="'.$this->pinned->id.'" data-important="1" data-pinned="1" data-kept="1"')
        ->toContain('data-recording="'.$this->plain->id.'" data-important="0" data-pinned="0" data-kept="0"');
});

it('gives the right-click menu the slashed pin and star and the open envelope, and the pin for Pin', function () {
    $html = Livewire::test(ListCaptureSessions::class)->html();
    $glyph = function (string $icon) use ($html): string {
        preg_match('~<template data-icon="'.$icon.'">(.*?)</template>~s', $html, $m);

        return $m[1] ?? '';
    };
    expect($glyph('PinIcon'))->toContain(ON_OFF_PIN)->not->toContain(ON_OFF_SLASH)
        ->and($glyph('PinOffIcon'))->toContain(ON_OFF_PIN)->toContain(ON_OFF_SLASH)
        ->and($glyph('StarIcon'))->not->toBe('')->not->toContain(ON_OFF_SLASH)
        ->and($glyph('StarOffIcon'))->toContain(ON_OFF_SLASH)
        ->and($glyph('MailOpenIcon'))->not->toBe('');
});

it('words and draws the selection\'s ⋮ by what each does, and shows each only where it fits, as the apps do', function () {
    $page = Livewire::test(ListCaptureSessions::class)->selectTableRecords([$this->pinned->id]);
    $more = collect($page->instance()->getTable()->getToolbarActions())->last();
    $organise = collect(collect($more->getActions())->first()->getActions())->keyBy(fn ($a): string => (string) $a->getName());
    $shown = fn (string $name): array => [(string) $organise[$name]->getLabel(), str_contains(onOffIcon($organise[$name]->getIcon()), ON_OFF_SLASH)];
    expect($shown('pinInMenu'))->toBe(['Pin', false])
        ->and($shown('unpinInMenu'))->toBe(['Unpin', true])
        ->and($shown('importantInMenu'))->toBe(['Mark as important', false])
        ->and($shown('unimportantInMenu'))->toBe(['Not important', true])
        ->and($shown('keepInMenu'))->toBe(['Keep forever', false])
        ->and($shown('unkeepInMenu'))->toBe(['Delete with plan', true]);
    expect(onOffIcon($organise['pinInMenu']->getIcon()))->toContain(ON_OFF_PIN);
    // Pin unless every one is pinned, Unpin unless none is (the rows' data-pinned); Keep forever and Delete with plan the same.
    foreach (['pin', 'unpin', 'important', 'unimportant', 'keep', 'unkeep'] as $which) {
        expect($organise[$which.'InMenu']->getExtraAttributes())
            ->toHaveKey('x-show', "window.elV2Selection && window.elV2Selection.shows('{$which}', selectedRecords, isTrackingDeselectedRecords)");
    }
    $page->callTableBulkAction('unpinInMenu', [$this->pinned->id]);
    expect($this->pinned->fresh()->pinned)->toBeFalse();
    $page->callTableBulkAction('unkeepInMenu', [$this->pinned->id]);
    expect($this->pinned->fresh()->keep_forever)->toBeFalse();
});

it('words the recording page\'s Pin, Keep and Mark as important by what a press does, with the slashed glyph while on', function () {
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->pinned->id]);
    $html = $page->html();
    expect(onOffButton($html, 'wire:click="togglePin"'))->toContain('Unpin')->toContain(ON_OFF_SLASH)->not->toContain('aria-pressed')
        ->and(onOffButton($html, 'wire:click="toggleKeep"'))->toContain('Delete with plan')->toContain(ON_OFF_SLASH)->not->toContain('aria-pressed');
    $page->assertActionExists('important', fn (Action $a): bool => $a->getLabel() === 'Not important' && str_contains(onOffIcon($a->getIcon()), ON_OFF_SLASH));
    $page->call('togglePin');
    expect($this->pinned->fresh()->pinned)->toBeFalse();

    $plain = Livewire::test(ViewCaptureSession::class, ['record' => $this->plain->id]);
    $html = $plain->html();
    expect(onOffButton($html, 'wire:click="togglePin"'))->toContain('Pin')->not->toContain('Unpin')->toContain(ON_OFF_PIN)->not->toContain(ON_OFF_SLASH)
        ->and(onOffButton($html, 'wire:click="toggleKeep"'))->toContain('Keep forever')->not->toContain(ON_OFF_SLASH);
    $plain->assertActionExists('important', fn (Action $a): bool => $a->getLabel() === 'Mark as important' && ! str_contains(onOffIcon($a->getIcon()), ON_OFF_SLASH));
});

it('says Unpin, Not important and Delete with plan in Urdu when the console is', function () {
    $prefs = $this->owner->console_preferences ?? [];
    $prefs['shell'] = ['app_language' => 'ur'];
    $this->owner->forceFill(['console_preferences' => $prefs])->save();
    $this->actingAs($this->owner->fresh(), 'web');
    app()->setLocale('ur');

    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->pinned->id]);
    expect(onOffButton($page->html(), 'wire:click="togglePin"'))->toContain('پن ہٹائیں')
        ->and(onOffButton($page->html(), 'wire:click="toggleKeep"'))->toContain('پلان کے مطابق حذف ہونے دیں');
    $page->assertActionExists('important', fn (Action $a): bool => $a->getLabel() === 'اہم کا نشان ہٹائیں');
});

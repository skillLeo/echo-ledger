<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Support\LibraryFilterBar;
use App\Filament\Support\Shell;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PIN-01, plan 6, on every console page that pins: Pin is the pin and Unpin the pin slashed (never a star or a
 * bookmark, the star is important's), a button says what a press does instead of being pressed, and Keep forever's
 * chip and its toast say what Delete with plan does. The classic console follows the same glyphs.
 */

const PIN_GLYPH = '<path d="M9 4h6M10 4v5.5L7 13v1.5h10V13l-3-3.5V4M12 14.5V20"/>';
const PIN_SLASH = '<path d="M3 3l18 18"/>';

/** An action's or column's glyph as HTML. */
function pinGlyphOf(mixed $icon): string
{
    return $icon instanceof Htmlable ? $icon->toHtml() : (string) (is_object($icon) && property_exists($icon, 'value') ? $icon->value : $icon);
}

/** The first element in $html with $marker in its opening tag, through its closing tag. */
function pinElement(string $html, string $tag, string $marker): string
{
    preg_match('~<'.$tag.'\b[^>]*'.preg_quote($marker, '~').'[^>]*>.*?</'.$tag.'>~s', $html, $m);

    return $m[0] ?? '';
}

function pinConsole(bool $v2): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $v2, 0, [], [], $v2 ? 'everyone' : 'off');
    }
}

beforeEach(function () {
    $this->owner = Fx::user();
    $device = Fx::device($this->owner);
    $this->pinned = Fx::session($this->owner, $device, ['title' => 'Rate for 12 mm rebar', 'pinned' => true, 'keep_forever' => true]);
    Fx::transcript($this->pinned, 'Rate per ton.');
    $this->plain = Fx::session($this->owner, $device, ['title' => 'Payment terms']);
    Fx::transcript($this->plain, 'Forty percent advance.');
    Filament::setCurrentPanel('app');
    $this->actingAs($this->owner->fresh(), 'web');
});

it('says an empty Pinned view with the pin, in English and Urdu', function () {
    pinConsole(false);
    $this->pinned->forceFill(['pinned' => false])->save();
    $page = Livewire::test(ListCaptureSessions::class)->set('activeTab', 'pinned');
    $state = CaptureSessionsTable::emptyState($page->instance(), $page->instance()->getTable());
    expect($state['icon'])->toBe('el-pin')->and($state['description'])->toBe('Pin a recording to keep it here and at the top of the list.');
    expect(pinElement($page->html(), 'div', 'fi-ta-empty-state-icon-bg'))->toContain(PIN_GLYPH)->not->toContain('heroicon');
    app()->setLocale('ur');
    expect(__('Pin a recording to keep it here and at the top of the list.'))->toBe('کسی ریکارڈنگ کو یہاں اور فہرست میں سب سے اوپر رکھنے کے لیے اسے پن کریں۔');
});

it('keeps the icon set\'s pin the same glyph as the console\'s own', function () {
    $file = (string) file_get_contents(resource_path('svg/el/pin.svg'));
    expect($file)->toContain(PIN_GLYPH)
        ->and(Blade::render('<x-el.v2.icon name="pin" />'))->toContain(PIN_GLYPH);
});

it('draws the classic console\'s pins as the pin: the Pinned place, the recording\'s chip and the selection\'s Unpin', function () {
    pinConsole(false);
    expect(Shell::VIEW_ICONS['pinned'])->toBe('pin');
    $column = view('filament.shell.column', ['places' => [['key' => 'pinned', 'label' => 'Pinned', 'icon' => 'pin', 'count' => 1, 'url' => '/app/sessions?tab=pinned', 'tab' => 'pinned', 'folder' => null, 'drop' => null]],
        'active' => 'all', 'placeAction' => null, 'canMove' => false])->render();
    expect(pinElement($column, 'a', 'data-place="pinned"'))->toContain(PIN_GLYPH)->not->toContain('heroicon');

    // Classic keeps its pressed chip: the pin, lit while pinned.
    $chip = pinElement(Livewire::test(ViewCaptureSession::class, ['record' => $this->pinned->id])->html(), 'button', 'wire:click="togglePin"');
    expect($chip)->toContain('Pinned')->toContain('aria-pressed="true"')->toContain('el-on')->toContain(PIN_GLYPH)->not->toContain(PIN_SLASH)->not->toContain('star');
    $chip = pinElement(Livewire::test(ViewCaptureSession::class, ['record' => $this->plain->id])->html(), 'button', 'wire:click="togglePin"');
    expect($chip)->toContain('Pin')->toContain('aria-pressed="false"')->not->toContain('el-on')->toContain(PIN_GLYPH)->not->toContain('star');

    $actions = collect(CaptureSessionsTable::bulkActions())->keyBy(fn ($a): string => (string) $a->getName());
    expect(pinGlyphOf($actions['unpin']->getIcon()))->toContain(PIN_GLYPH)->toContain(PIN_SLASH);
});

it('says Keep forever\'s chip by what a press does: Delete with plan lets the plan delete it', function () {
    pinConsole(true);
    $kept = pinElement(Livewire::test(ViewCaptureSession::class, ['record' => $this->pinned->id])->html(), 'button', 'wire:click="toggleKeep"');
    expect($kept)->toContain('Delete with plan')->toContain('title="Lets your plan delete it after the usual time"')
        ->not->toContain('never deleted automatically');
    $plain = pinElement(Livewire::test(ViewCaptureSession::class, ['record' => $this->plain->id])->html(), 'button', 'wire:click="toggleKeep"');
    expect($plain)->toContain('Keep forever')->toContain('title="Kept recordings are never deleted automatically"');
});

it('words the new Library row\'s pin as Pin or Unpin, never pressed, and draws Unread as Mark as unread\'s envelope', function () {
    pinConsole(true);
    $html = Livewire::test(ListCaptureSessions::class)->html();
    expect(pinElement($html, 'button', 'data-pin="'.$this->plain->id.'"'))->toContain('aria-label="Pin"')->toContain('title="Pin"')->not->toContain('aria-pressed')
        ->and(pinElement($html, 'button', 'data-pin="'.$this->pinned->id.'"'))->toContain('aria-label="Unpin"')->not->toContain('aria-pressed');
    expect(collect(LibraryFilterBar::sidebar('/app/sessions')['places'])->pluck('icon', 'key')->all())->toMatchArray(['unread' => 'mail']);
});

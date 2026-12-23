<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Auth\Settings\ManagesAppPages;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The recording commands' keys on the web, as the apps' (bugs/PARITY.md, recording keys): the keys themselves are
 * decided in resources/js/library-keys-core.cjs (tests/js/library-keys-core.test.mjs); here, that what they run is
 * there: the recording page's own actions by name, the Library menu's ids, and the keys in Help & shortcuts.
 */

beforeEach(function () {
    Storage::fake('recordings');
    $this->owner = Fx::user();
    $this->device = Fx::device($this->owner);
    $this->session = Fx::session($this->owner, $this->device, ['title' => 'Supplier call', 'status' => SessionStatus::Completed]);
    Fx::readyRecording($this->session);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

it('finds on the recording page every action its keys open, by the names the page script uses', function () {
    $html = (string) $this->get(CaptureSessionResource::getUrl('view', ['record' => $this->session]))->assertOk()->getContent();
    expect($html)->toContain('data-recording-page="'.$this->session->id.'"')->toContain('core.commandKey(');
    preg_match('/const PAGE_ACTIONS = \{([^}]*)\}/', $html, $map);
    preg_match_all("/'([a-zA-Z.]+)': '([a-z]+)'/", $map[1] ?? '', $pairs, PREG_SET_ORDER);
    $names = array_column($pairs, 2, 1);
    expect($names)->toBe(['recording.important' => 'important', 'recording.unread' => 'unread', 'file.export' => 'download',
        'file.rename' => 'rename', 'recording.moveToTrash' => 'delete']);

    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id]);
    foreach ($names as $name) {
        $page->assertActionExists($name)->assertActionVisible($name);
    }
    // ⇧⌘L and ⇧⌘U run at once, as the menu's own items.
    $page->callAction('important');
    expect((bool) CaptureSession::query()->find($this->session->id)?->important)->toBeTrue();
});

it('runs the Library\'s keys through the menu\'s own ids, for the recordings they name', function () {
    expect(ListCaptureSessions::MENU_ACTIONS)->toContain('recording.important', 'recording.unread', 'file.rename');
    $other = Fx::session($this->owner, $this->device, ['title' => 'Second call', 'status' => SessionStatus::Completed]);

    Livewire::test(ListCaptureSessions::class)->call('menuAction', 'recording.important', [$this->session->id, $other->id], null, false);
    expect(CaptureSession::query()->whereIn('id', [$this->session->id, $other->id])->pluck('important')->map(fn ($v): bool => (bool) $v)->all())->toBe([true, true]);

    Livewire::test(ListCaptureSessions::class)->call('menuAction', 'file.rename', [$this->session->id], null, false)->assertActionMounted('menuRename');
});

it('lists the keys in Help & shortcuts, ⌘ on a Mac and Ctrl elsewhere', function () {
    $keys = function (string $agent): array {
        request()->headers->set('User-Agent', $agent);
        $out = [];
        foreach (ManagesAppPages::shortcuts() as $place => $rows) {
            foreach ($rows as [$key, $what]) {
                $out[$place][$what] = $key;
            }
        }

        return $out;
    };
    $mac = $keys('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 Safari/605.1.15');
    $pc = $keys('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0 Safari/537.36');

    expect($mac['Everywhere'])->toContain('⌘ /')
        ->and($mac['In the Library'])->toMatchArray(['Mark as important, or not' => '⇧⌘ L', 'Mark as unread, or read' => '⇧⌘ U', 'Rename the recording' => 'F2',
            'Show the recording on the right' => '⌘ I', 'Open or close the filters' => '⌥⌘ F'])
        ->and($mac['On a recording'])->toMatchArray(['Download' => '⇧⌘ E', 'Delete the recording (Undo in the notice)' => '⌘ ⌫'])
        ->and($pc['Everywhere'])->toContain('Ctrl /')
        ->and($pc['In the Library'])->toMatchArray(['Mark as important, or not' => 'Ctrl Shift L', 'Show the recording on the right' => 'Alt Enter', 'Open or close the filters' => 'Ctrl Shift F'])
        ->and($pc['On a recording'])->toMatchArray(['Download' => 'Ctrl Shift E', 'Delete the recording (Undo in the notice)' => 'Delete']);
});

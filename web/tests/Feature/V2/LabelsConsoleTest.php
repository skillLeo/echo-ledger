<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Support\NavFrame;
use App\Livewire\Labels\LabelSettings;
use App\Livewire\Labels\LabelWindows;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\LabelList;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Lists\LabelLists;
use App\Services\Workspaces\Workspaces;
use App\Support\IconsAndColours;
use App\Support\Labels\DataColours;
use App\Support\Labels\LabelsV2;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The console's labels behind labels_v2 (LABELS.md "Web console", contract 2.0.0-ce): the sidebar's Labels (colour,
 * name, count, one menu, drag to reorder, + New label), the label editor (a name of at most 30, unique in any letter
 * case; 12 presets and grey or a custom colour), Delete's question, and Settings › Labels. Off: the console as before.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->ws = (int) $this->owner->current_workspace_id;
    $this->device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    $this->call = Fx::session($this->owner, $this->device, ['title' => 'Payment terms', 'started_at' => now()->subHour()]);
    $this->call->labels()->create(['label' => 'Clients']);
    LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'clients', 'name' => 'Clients', 'color' => '#e15f56', 'position' => 0]);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

function labelsOn(): void
{
    app(InterfaceFlags::class)->set(LabelsV2::FLAG, true, 0, [], [], 'everyone');
}

/** The notice sent with this title, as its array (its actions and duration), or a failure when none was. */
function sentNotice(string $title): array
{
    app(NotificationMailbox::class)->flush();
    $box = new Notifications;
    $box->mount();
    $box->pullNotifications();
    $notice = $box->notifications->first(fn (Notification $n): bool => $n->getTitle() === $title);
    expect($notice)->not->toBeNull('no notice "'.$title.'"');

    return $notice->toArray();
}

/** The person's labels as the server keeps them: key => colour. */
function labelRow(object $test): array
{
    return LabelList::query()->where('workspace_id', $test->ws)->where('user_id', $test->owner->id)->orderBy('position')->pluck('color', 'label_key')->all();
}

describe('with labels_v2 off', function () {
    it('keeps the sidebar\'s labels, their menu and + New label as they were, with no label windows or Settings › Labels', function () {
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

        expect($html)->toContain('data-label="clients"')->toContain('v2-label-dot--red')->toContain("wire:click=\"mountAction('newLabel')\"")
            ->not->toContain('data-labels-v2')->not->toContain('data-label-windows')->not->toContain('v2-lbl-dot');
        expect(Livewire::test(Sidebar::class)->instance()->objectMenus()['runnable']['label'])->toBe(Sidebar::OBJECT_ACTIONS['label']);
        expect(collect(NavFrame::settingsGroups())->pluck('key')->all())->not->toContain('labels');
        $this->get(EditProfile::settingsUrl('labels'))->assertStatus(404);
    });
});

describe('the sidebar', function () {
    beforeEach(fn () => labelsOn());

    it('draws each label with its colour, name and count, a chevron for its menu, and + New label', function () {
        LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'family', 'name' => 'Family', 'color' => '#123456', 'position' => 1]);
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        $labels = (string) preg_replace('~^.*?(<div class="v2-sb-group" data-labels-v2>.*?</details>).*$~s', '$1', $html);

        expect($labels)->toContain('data-label-key="clients"')->toContain('v2-lbl v2-lbl-dot v2-lbl--red')
            ->toMatch('~data-label="clients">.*?<span class="v2-sb-label" dir="auto">Clients</span>.*?<span class="v2-sb-subcount">1</span>~s')
            // A custom colour draws with its own shades, for light and dark.
            ->toMatch('~v2-lbl--own" aria-hidden="true"\s+style="--lbl-fill-l: #[0-9a-f]{6}; --lbl-text-l: #[0-9a-f]{6}; --lbl-dot-l: #123456; --lbl-fill-d: #[0-9a-f]{6};~')
            ->toContain('data-label-menu="clients"')->toContain('aria-haspopup="menu"')
            ->toContain("Livewire.dispatch('el-label-new')")->toContain('data-new-label')
            // The first can't move up, the last can't move down; both can be dragged.
            ->toContain('data-v2-object-id="clients" data-v2-object-not="view.moveUp"')->toContain('data-v2-object-id="family" data-v2-object-not="view.moveDown"')
            ->toContain('draggable="true"')
            ->not->toContain("mountAction('newLabel')")->not->toContain('No labels yet.');
        // The label windows are on the page once.
        expect(substr_count($html, 'data-label-windows'))->toBe(1);
    });

    it('says what labels are for when there are none, with + New label under it', function () {
        LabelList::query()->delete();
        $this->call->labels()->delete();
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

        // Livewire marks its blocks with comments between the two.
        expect($html)->toMatch('~data-labels-empty>Labels help you sort recordings\.</li>(?:\s|<!--\[if [A-Z]+\]><!\[endif\]-->)*<li>\s*<button type="button" class="v2-sb-subitem v2-sb-new-label"~');
    });

    it('opens one menu: Show recordings, Edit label…, Move up, Move down, Delete label…', function () {
        $menus = Livewire::test(Sidebar::class)->instance()->objectMenus();

        expect($menus['runnable']['label'])->toBe(['label.showRecordings', 'label.edit', 'view.moveUp', 'view.moveDown', 'label.delete'])
            ->and(collect($menus['actions'])->firstWhere('id', 'label.edit'))->toMatchArray(['label' => 'Edit label…', 'icon' => 'RenameIcon'])
            ->and($menus['colours'])->toBe([]);
        // The apps' list of actions holds the same line in both copies.
        $web = json_decode((string) file_get_contents(resource_path('js/actions.json')), true)['actions'];
        $desktop = json_decode((string) file_get_contents(base_path('../desktop/src/v2/actions/actions.json')), true)['actions'];
        expect(collect($web)->firstWhere('id', 'label.edit'))->toBe(collect($desktop)->firstWhere('id', 'label.edit'));
        expect((string) file_get_contents(resource_path('js/context-menu-core.cjs')))
            ->toContain("const LABEL = ['label.showRecordings', '-', 'label.edit', 'file.rename', 'label.colour', 'view.moveUp', 'view.moveDown', '-', 'label.delete'];");
    });

    it('sends Edit and Delete to the label windows, moves a label, and runs no old pick', function () {
        LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'family', 'name' => 'Family', 'color' => '#2d9a63', 'position' => 1]);
        $sidebar = Livewire::test(Sidebar::class);

        $sidebar->call('objectAction', 'label', 'label.edit', 'clients')->assertDispatched('el-label-edit', key: 'clients');
        $sidebar->call('objectAction', 'label', 'label.delete', 'clients')->assertDispatched('el-label-delete', key: 'clients');
        $sidebar->call('objectAction', 'label', 'view.moveDown', 'clients');
        expect(array_keys(labelRow($this)))->toBe(['family', 'clients']);
        $sidebar->call('orderLabels', ['clients', 'family']);
        expect(array_keys(labelRow($this)))->toBe(['clients', 'family']);
        // Colour › is the editor's now.
        $sidebar->call('objectAction', 'label', 'label.colour', 'clients', 'teal');
        expect(labelRow($this)['clients'])->toBe('#e15f56');
    });
});

describe('the label editor', function () {
    beforeEach(fn () => labelsOn());

    it('makes a label in the next colour no label has, and says so', function () {
        $editor = Livewire::test(LabelWindows::class)->call('openNew')->assertDispatched('open-modal', id: LabelWindows::EDITOR);
        expect($editor->get('preset'))->toBe('orange');

        $editor->set('name', '  Family   time ')->call('save')->assertHasNoErrors()
            ->assertDispatched('close-modal', id: LabelWindows::EDITOR)->assertDispatched(LabelWindows::CHANGED)->assertDispatched(Sidebar::LIVE_EVENT);
        expect(labelRow($this))->toBe(['clients' => '#e15f56', 'family time' => '#dc6718']);
    });

    it('asks for a name, at most 30 characters, not a fixed chip\'s and not another label\'s in any letter case', function () {
        $editor = Livewire::test(LabelWindows::class)->call('openNew');

        $editor->set('name', '   ')->call('save')->assertHasErrors(['name'])->assertSee('Give the label a name.');
        $editor->set('name', str_repeat('a', 31))->call('save')->assertSee('Use at most 30 characters.');
        $editor->set('name', 'important')->call('save')->assertSee('important is one of the Library&#039;s views. Choose another name.', false);
        $editor->set('name', 'CLIENTS')->call('save')->assertSee('You already have a label called Clients.');
        expect(labelRow($this))->toBe(['clients' => '#e15f56']);
    });

    it('changes a label\'s colour and keeps an older name longer than 30 as it is', function () {
        $long = 'Quarterly planning with the full team';
        LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => mb_strtolower($long), 'name' => $long, 'color' => '#458cde', 'position' => 1]);
        $editor = Livewire::test(LabelWindows::class)->call('openEdit', mb_strtolower($long));
        expect($editor->get('name'))->toBe($long)->and($editor->get('preset'))->toBe('blue');
        $editor->assertSeeHtml('maxlength="'.mb_strlen($long).'"');

        $editor->set('preset', 'green')->call('save')->assertHasNoErrors();
        expect(labelRow($this)[mb_strtolower($long)])->toBe('#2d9a63');

        Livewire::test(LabelWindows::class)->call('openEdit', 'clients')->set('name', 'Key clients')->call('save')->assertHasNoErrors();
        expect(LabelList::query()->where('user_id', $this->owner->id)->where('label_key', 'key clients')->exists())->toBeTrue()
            ->and($this->call->labels()->pluck('label')->all())->toBe(['Key clients']);
    });

    it('takes a custom colour as # and six digits or letters', function () {
        $editor = Livewire::test(LabelWindows::class)->call('openNew')->set('name', 'Family')->set('preset', 'custom');
        expect($editor->get('code'))->toBe('#E15F56');

        $editor->set('code', '#12zz56')->call('save')->assertHasErrors(['code'])->assertSee('Type the colour as # and 6 digits or letters.');
        $editor->set('code', '1A2b3C');
        expect($editor->instance()->colour())->toBe('#1a2b3c');
        $editor->assertSeeHtml('v2-lbl v2-lbl-chip v2-lbl--own')->assertSeeHtml('--lbl-dot-l: #1a2b3c;');

        $editor->call('save')->assertHasNoErrors();
        expect(labelRow($this))->toBe(['clients' => '#e15f56', 'family' => '#1a2b3c']);
    });

    it('ties Create and Save to the editor\'s form, so a click saves as Enter does', function () {
        // The footer sits outside the form: Filament 4 writes the HTML form link from form-id, not form.
        Livewire::test(LabelWindows::class)->call('openNew')->assertSeeHtml('form="el-label-editor-form"')
            ->assertSeeHtml('<form wire:submit="save" class="v2-label-editor" id="el-label-editor-form"');
    });

    it('keeps a suggested label\'s icon when its name or colour changes', function () {
        app(LabelLists::class)->addDefaults($this->ws, $this->owner->id, 'en');

        Livewire::test(LabelWindows::class)->call('openEdit', 'urgent')->set('name', 'Very urgent')->set('preset', 'blue')->call('save')->assertHasNoErrors();
        expect(LabelList::query()->where('user_id', $this->owner->id)->where('label_key', 'very urgent')->sole())
            ->color->toBe('#458cde')->icon->toBe('flame');
    });

    it('refuses a 101st label in plain words, making nothing', function () {
        $rows = [];
        foreach (range(1, LabelLists::MAX_LISTS - 1) as $n) {
            $rows[] = ['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'label '.$n, 'name' => 'Label '.$n, 'color' => '#2d9a63',
                'position' => $n, 'created_at' => now(), 'updated_at' => now()];
        }
        LabelList::query()->insert($rows);

        Livewire::test(LabelWindows::class)->call('openNew')->set('name', 'One more')->call('save')
            ->assertSee('You can have at most 100 labels.')->assertNotDispatched(LabelWindows::CHANGED);
        expect(LabelList::query()->where('user_id', $this->owner->id)->count())->toBe(LabelLists::MAX_LISTS);
    });

    it('offers the server\'s presets in its order, yellow and lime with shades of their own', function () {
        expect(DataColours::PRESETS)->toBe(IconsAndColours::COLOURS)->and(DataColours::ORDER)->toBe(array_keys(IconsAndColours::COLOURS));
        $tokens = (string) file_get_contents(resource_path('css/tokens.css'));
        foreach (['yellow', 'lime', 'cyan', 'indigo', 'purple'] as $name) {
            expect($tokens)->toContain("--el-role-label-{$name}-fill")->toContain("--el-role-label-{$name}-text")->toContain("--el-role-label-{$name}-dot");
        }
        Livewire::test(LabelWindows::class)->call('openNew')->assertSeeHtml('v2-lbl v2-lbl-dot v2-lbl--yellow')->assertSeeHtml('v2-lbl v2-lbl-dot v2-lbl--lime');
    });

    it('draws yellow\'s dot with a ring in its text shade, a chip\'s dot in the text shade, and the colours in two rows of seven', function () {
        $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/console.css'))));
        expect($css)->toContain('.v2-lbl--yellow.v2-lbl-dot, .v2-lbl--yellow .v2-lbl-dot { box-shadow: inset 0 0 0 var(--el-border-hairline) var(--lbl-text); }')
            ->toContain('.v2-lbl-chip .v2-lbl-dot { background-color: var(--lbl-text); }')
            ->toContain('.v2-swatches { display: grid; grid-template-columns: repeat(7, max-content);');
        // The 12 presets, grey and Custom: the two rows are full.
        expect(DataColours::ORDER)->toHaveCount(13);
    });

    it('opens nothing for a label that is not the person\'s', function () {
        $other = Fx::user();
        app(LabelLists::class)->create((int) $other->current_workspace_id, $other->id, 'Secret', '#e15f56');

        Livewire::test(LabelWindows::class)->call('openEdit', 'secret')->assertNotDispatched('open-modal')
            ->call('askDelete', 'secret')->assertNotDispatched('open-modal')->assertSet('deleting', null);
    });
});

describe('a row\'s Labels › New label…', function () {
    beforeEach(fn () => labelsOn());

    it('opens the label editor for the row, and puts only the person\'s own recordings in the label it makes', function () {
        Livewire::test(ListCaptureSessions::class)->call('menuAction', 'label.new', [$this->call->id])
            ->assertDispatched('el-label-new', for: [(string) $this->call->id]);

        $theirs = Fx::session($other = Fx::user(), Fx::device($other), ['title' => 'Not mine']);
        $editor = Livewire::test(LabelWindows::class)->call('openNew', '', [$this->call->id, $theirs->id]);
        expect($editor->get('for'))->toBe([(string) $this->call->id]);
        $editor->set('name', 'Follow up')->call('save')->assertHasNoErrors()->assertDispatched('el-library-changed');

        expect($this->call->labels()->pluck('label')->sort()->values()->all())->toBe(['Clients', 'Follow up'])
            ->and($theirs->labels()->count())->toBe(0)
            ->and(Livewire::test(LabelWindows::class)->get('for'))->toBe([]);
    });
});

describe('Delete', function () {
    beforeEach(fn () => labelsOn());

    it('says how many recordings the label is on, then removes only the label', function () {
        $windows = Livewire::test(LabelWindows::class)->call('askDelete', 'clients')->assertDispatched('open-modal', id: LabelWindows::DELETE);
        $windows->assertSeeHtml('Delete “<bdi>Clients</bdi>”?')->assertSee("It's on 1 recording. The recording stays; only the label is removed.");

        $windows->call('delete')->assertDispatched('close-modal', id: LabelWindows::DELETE)->assertDispatched(LabelWindows::CHANGED);
        expect(labelRow($this))->toBe([])
            ->and(CaptureSession::query()->whereKey($this->call->id)->exists())->toBeTrue();
    });

    it('offers Undo, which brings the label back with its colour, place and recordings', function () {
        LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'family', 'name' => 'Family', 'color' => '#2d9a63', 'position' => 1]);
        Livewire::test(LabelWindows::class)->call('askDelete', 'clients')->call('delete');
        $sent = sentNotice('Clients deleted · its recordings are still in your Library');
        expect($sent['duration'])->toBe(LabelsV2::UNDO_SECONDS * 1000)
            ->and(json_encode($sent['actions']))->toContain('"name":"undo"')->toContain('el-label-restore')->toContain('clients');
        expect(labelRow($this))->toBe(['family' => '#2d9a63']);

        Livewire::test(LabelWindows::class)->call('restore', 'clients')->assertNotified('Clients is back')->assertDispatched(LabelWindows::CHANGED);
        expect(labelRow($this))->toBe(['clients' => '#e15f56', 'family' => '#2d9a63'])
            ->and($this->call->labels()->pluck('label')->all())->toBe(['Clients']);
    });

    it('says a label can no longer be brought back once the server\'s minute is over', function () {
        Livewire::test(LabelWindows::class)->call('askDelete', 'clients')->call('delete');
        Carbon::setTestNow(now()->addSeconds(LabelLists::UNDO_SECONDS + 1));

        Livewire::test(LabelWindows::class)->call('restore', 'clients')->assertNotified('It can no longer be brought back.')->assertNotDispatched(LabelWindows::CHANGED);
        expect(labelRow($this))->toBe([]);
    });

    it('says a label on no recording is on none', function () {
        LabelList::query()->create(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'label_key' => 'empty', 'name' => 'Empty', 'color' => '#2d9a63', 'position' => 1]);

        Livewire::test(LabelWindows::class)->call('askDelete', 'empty')->assertSee("It isn't on any recording.");
    });
});

describe('Settings › Labels', function () {
    beforeEach(fn () => labelsOn());

    it('is a group after Storage, with the labels, their counts, Edit and Delete', function () {
        $keys = collect(NavFrame::settingsGroups())->pluck('key')->all();
        expect(array_search('labels', $keys, true))->toBe(array_search('storage', $keys, true) + 1);

        $html = (string) $this->get(EditProfile::settingsUrl('labels'))->assertOk()->getContent();
        expect($html)->toContain('data-label-settings')->toContain('Your labels')->toContain('data-label-row="clients"')->toContain('1 recording')
            ->toContain('Edit Clients')->toContain('Delete Clients')->toContain('Restore default labels')
            ->toContain('Drag labels in the sidebar to change their order.');
    });

    it('offers the suggested labels and New label when there are none', function () {
        LabelList::query()->delete();
        $this->call->labels()->delete();

        Livewire::test(LabelSettings::class)->assertSee('Labels help you sort recordings.')->assertSeeHtml('data-labels-suggest')->assertSeeHtml('data-labels-new');
    });

    it('adds the five suggested labels once, and Restore default labels adds back only those missing', function () {
        Livewire::test(LabelSettings::class)->call('addSuggested')->assertNotified('5 suggested labels added');
        expect(LabelList::query()->where('user_id', $this->owner->id)->orderBy('position')->get(['label_key', 'color', 'icon'])->toArray())->toBe([
            ['label_key' => 'clients', 'color' => '#e15f56', 'icon' => null],
            ['label_key' => 'urgent', 'color' => '#e15f56', 'icon' => 'flame'],
            ['label_key' => 'pending', 'color' => '#b3820f', 'icon' => 'clock-hour-4'],
            ['label_key' => 'in progress', 'color' => '#458cde', 'icon' => 'progress'],
            ['label_key' => 'follow up', 'color' => '#9159d6', 'icon' => 'arrow-back-up'],
            ['label_key' => 'done', 'color' => '#2d9a63', 'icon' => 'circle-check'],
        ]);

        Livewire::test(LabelSettings::class)->call('addSuggested')->assertNotified('You already have every suggested label.');
        LabelList::query()->where('label_key', 'pending')->delete();
        Livewire::test(LabelSettings::class)->call('addSuggested')->assertNotified('1 suggested label added');
        expect(array_keys(labelRow($this)))->toBe(['clients', 'urgent', 'in progress', 'follow up', 'done', 'pending']);
    });

    it('names the suggested labels in Urdu for an Urdu console', function () {
        LabelList::query()->delete();
        $this->call->labels()->delete();
        app()->setLocale('ur');

        Livewire::test(LabelSettings::class)->call('addSuggested');
        expect(LabelList::query()->where('user_id', $this->owner->id)->orderBy('position')->pluck('name')->all())->toBe(['فوری', 'زیر التوا', 'جاری', 'فالو اپ', 'مکمل']);
    });
});

describe('Urdu and a read-only console', function () {
    beforeEach(fn () => labelsOn());

    it('reads in Urdu, the names isolated', function () {
        $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $this->actingAs($this->owner->fresh(), 'web');
        app()->setLocale('ur');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        expect($html)->toContain('dir="rtl"')->toContain('>نیا لیبل</span>');
        Livewire::test(LabelWindows::class)->call('openNew')->assertSee('نیا لیبل')->assertSee('لیبل کا نام')->assertSee('اپنا رنگ')->assertSee('گہرا نیلا');
        Livewire::test(LabelWindows::class)->call('askDelete', 'clients')->assertSeeHtml('<bdi>Clients</bdi>')->assertSee('حذف کریں؟')->assertSee('ریکارڈنگ پر ہے۔ ریکارڈنگ رہے گی؛ صرف لیبل ہٹے گا۔');
        Livewire::test(LabelSettings::class)->assertSee('آپ کے لیبلز')->assertSee('پہلے سے طے شدہ لیبل بحال کریں');
    });

    it('keeps each name beside its dot in Urdu: the name takes its own direction and keeps the right edge', function () {
        // dir="auto" skips a bdi: a span holding only the name's bdi went left to right and put an Urdu name at the far end.
        $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
        $this->actingAs($this->owner->fresh(), 'web');
        app()->setLocale('ur');
        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        $labels = (string) preg_replace('~^.*?(<div class="v2-sb-group" data-labels-v2>.*?</details>).*$~s', '$1', $html);
        expect($labels)->toContain('<span class="v2-sb-label" dir="auto">Clients</span>')->not->toContain('<bdi>Clients</bdi>');
        Livewire::test(LabelSettings::class)->assertSeeHtml('<span class="el-set-title" dir="auto">Clients</span>')->assertDontSeeHtml('<bdi>Clients</bdi>');
        $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/console.css'))));
        expect($css)->toContain("html[dir='rtl'] [data-labels-v2] .v2-sb-label[dir='auto'], html[dir='rtl'] .v2-label-settings__row .el-set-title[dir='auto'] { text-align: right; }")
            // An Urdu name on an English page keeps the left edge, beside its dot.
            ->toContain("html[dir='ltr'] [data-labels-v2] .v2-sb-label[dir='auto'], html[dir='ltr'] .v2-label-settings__row .el-set-title[dir='auto'] { text-align: left; }");
    });

    it('draws + New label at the size of the label names: its own rule sets no font, so the sub-item\'s size and line height stand', function () {
        // `font: inherit` came after .v2-sb-subitem and gave the row the list's larger size and line height; the button
        // takes the family from the base styles' button reset, as every other sidebar button does.
        $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/console.css'))));
        expect(preg_match('~\.v2-sb-new-label \{([^}]*)\}~', $css, $rule))->toBe(1)
            ->and($rule[1])->toContain('text-align: start;')->not->toMatch('~(^|[;\s])(font(-size|-family)?|line-height)\s*:~');
    });

    it('changes nothing from a read-only console', function () {
        $workspace = Workspace::query()->findOrFail($this->ws);
        $member = Fx::user();
        app(Workspaces::class)->addMember($workspace, $member, WorkspaceRole::Member);
        $member->forceFill(['current_workspace_id' => $this->ws])->save();
        app(LabelLists::class)->create($this->ws, $member->id, 'Calls', '#26978f');
        $this->actingAs($member->fresh(), 'web');

        $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
        expect($html)->toContain('data-label-key="calls"')->toContain('draggable="false"')->not->toContain('data-new-label')->not->toContain('data-label-menu=');
        Livewire::test(LabelWindows::class)->call('openEdit', 'calls')->assertNotDispatched('open-modal')
            ->set('name', 'Other')->call('save');
        Livewire::test(Sidebar::class)->call('orderLabels', ['calls']);
        expect(LabelList::query()->where('user_id', $member->id)->pluck('name')->all())->toBe(['Calls']);
    });
});

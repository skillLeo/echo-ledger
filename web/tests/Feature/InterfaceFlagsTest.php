<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\InterfaceFlagsPage;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Models\InterfaceFlag;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

/*
 * Interface flags (contract 2.0.0-a, docs/API.md "Interface flags"): the redesigned screens and Live Assist, off by
 * default, on for everyone, a share of accounts, a workspace or a person, and "Switch back to classic".
 */

/** GET /api/config's `ui_flags` and `ui_classic` for [$user]'s own device. */
function uiFlagsOf(User $user): array
{
    $answer = test()->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])))->getJson('/api/config')->assertOk();

    return [$answer->json('ui_flags'), $answer->json('ui_classic')];
}

/**
 * Every flag false but [$on], the ones on by default (since 2.0.0-be, aud_win10_follow) and the ones the run turns on
 * for everyone (every ca_ flag in the flags-on run).
 */
function flagsWith(array $on = []): array
{
    $on = [...$on, ...InterfaceFlags::ON_BY_DEFAULT, ...flagsOnInRun()];

    return array_combine(InterfaceFlags::names(), array_map(fn (string $f): bool => in_array($f, $on, true), InterfaceFlags::names()));
}

it('answers every flag by default, off but aud_win10_follow, in the contract\'s order', function () {
    [$flags, $classic] = uiFlagsOf(Fx::user());

    expect($flags)->toBe(flagsWith())->and(array_keys($flags))->toBe([
        'ui_v2.shell', 'ui_v2.home', 'ui_v2.library', 'ui_v2.recording_controls', 'ui_v2.after_call', 'ui_v2.live',
        'ui_v2.ask', 'ui_v2.settings', 'ui_v2.setup_health', 'ui_v2.admin', 'ui_v2.website', 'live_assist',
        // Since 2.0.0-r: v2.1's five.
        'v21_aftercall_notify', 'v21_aftercall_card', 'v21_panel_flyout', 'v21_zoom', 'v21_preview_pane',
        // Since 2.0.0-s.
        'v21_win_titlebar',
        // Since 2.0.0-v (an addition).
        'v21_urdu',
        // Since 2.0.0-w.
        'call_rules',
        // Since 2.0.0-au.
        'ca_screen_help',
        // Since 2.0.0-av.
        'ca_names',
        // Since 2.0.0-aw.
        'ca_tiers',
        // Since 2.0.0-bd: the Call Assistant's switches the apps read.
        'ca_project_folder', 'ca_mic_prompt_v2', 'ca_privacy_v2', 'ca_card_v2', 'ca_prep_v2',
        // Since 2.0.0-bb.
        'ca_phone_view',
        // Since 2.0.0-be: on by default.
        'aud_win10_follow',
        // Since 2.0.0-bm.
        'ui_compact_floating',
        // Since 2.0.0-bq.
        'export_proof',
        // Since 2.0.0-cc.
        'request_messages',
        // Since 2.0.0-cf.
        'row_menu_v2',
        // Since 2.0.0-cg.
        'sidebar_custom',
        // Since 2.0.0-cj.
        'projects_v2',
        // Since 2.0.0-ce.
        'labels_v2',
    ])->and($classic)->toBeFalse();
});

it('lists every ca_ flag on the admin page with a plain description, off or everyone, never opt-in, off by default', function () {
    $ca = array_values(array_filter(InterfaceFlags::names(), fn (string $f): bool => str_starts_with($f, 'ca_')));
    [$flags] = uiFlagsOf(Fx::user());

    expect($ca)->toBe(['ca_screen_help', 'ca_names', 'ca_tiers', 'ca_project_folder', 'ca_mic_prompt_v2', 'ca_privacy_v2', 'ca_card_v2', 'ca_prep_v2', 'ca_phone_view']);
    foreach ($ca as $flag) {
        expect(InterfaceFlags::LABELS[$flag] ?? '')->not->toBe('')->not->toContain('_')
            ->and(InterfaceFlags::hasOptIn($flag))->toBeFalse()
            ->and($flags[$flag])->toBeFalse();
    }
})->skip(fn (): bool => flagsOnRun(), FLAGS_ON_RUN);

it('turns every ca_ flag on for everyone in the flags-on run, in the server and in GET /api/config', function () {
    $ca = array_values(array_filter(InterfaceFlags::names(), fn (string $f): bool => str_starts_with($f, 'ca_')));
    [$flags] = uiFlagsOf(Fx::user());

    expect($ca)->not->toBe([])->and(flagsOnInRun())->toBe($ca);
    foreach ($ca as $flag) {
        expect(app(InterfaceFlags::class)->forEveryone($flag))->toBeTrue($flag)->and($flags[$flag] ?? null)->toBeTrue($flag);
    }
})->skip(fn (): bool => ! flagsOnRun(), 'only in the flags-on run (TEST_FLAGS_ON=ca_)');

describe('the Windows 10 Their voice flag (contract 2.0.0-be)', function () {
    it('starts on for everyone with no row, in GET /api/config and GET /api/account/ui, the only flag that does', function () {
        $user = Fx::user();
        $flags = app(InterfaceFlags::class);
        expect(InterfaceFlag::query()->where('flag', 'aud_win10_follow')->exists())->toBeFalse()
            ->and(InterfaceFlags::ON_BY_DEFAULT)->toBe(['aud_win10_follow'])
            ->and(InterfaceFlags::defaultAvailability('aud_win10_follow'))->toBe('everyone')
            ->and($flags->forEveryone('aud_win10_follow'))->toBeTrue()
            ->and($flags->active('aud_win10_follow', $user))->toBeTrue()
            ->and(uiFlagsOf($user)[0]['aud_win10_follow'])->toBeTrue();
        $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])))->getJson('/api/account/ui')->assertOk()
            ->assertJsonPath('ui_flags.aud_win10_follow', true);
        foreach (array_diff(InterfaceFlags::names(), ['aud_win10_follow']) as $flag) {
            expect(InterfaceFlags::defaultAvailability($flag))->toBe('off', $flag);
        }
    });

    it('turns off for everyone but the admin\'s lists, and on again', function () {
        [$listed, $teammate, $other] = [Fx::user(), Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);

        $flags->set('aud_win10_follow', false, 0, [$teammate->current_workspace_id], [$listed->id], 'off');
        expect($flags->forEveryone('aud_win10_follow'))->toBeFalse()
            ->and(uiFlagsOf($other)[0]['aud_win10_follow'])->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['aud_win10_follow'])->toBeTrue()
            ->and(uiFlagsOf($teammate)[0]['aud_win10_follow'])->toBeTrue();

        // Off with nobody listed: off for everyone, every other flag as it was.
        $flags->set('aud_win10_follow', false, 0, [], [], 'off');
        expect(uiFlagsOf($listed)[0])->toBe(array_merge(flagsWith(), ['aud_win10_follow' => false]));

        $flags->set('aud_win10_follow', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['aud_win10_follow'])->toBeTrue()->and($flags->forEveryone('aud_win10_follow'))->toBeTrue();
    });

    it('keeps off once saved off: a later save of another flag (availability null) does not turn it on again', function () {
        $flags = app(InterfaceFlags::class);
        $flags->set('aud_win10_follow', false, 0, [], [], 'off');
        // 2.0.0-a's callers pass no availability: "everyone" false leaves an off flag off.
        $flags->set('aud_win10_follow', false, 0, [], []);
        expect(InterfaceFlag::query()->where('flag', 'aud_win10_follow')->value('availability'))->toBe('off')
            ->and(uiFlagsOf(Fx::user())[0]['aud_win10_follow'])->toBeFalse();
    });

    it('is neither the design nor a Call Assistant flag: classic and the flags-on run leave it as it is', function () {
        $user = Fx::user();
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        expect(InterfaceFlags::hasOptIn('aud_win10_follow'))->toBeFalse()
            ->and('aud_win10_follow')->not->toStartWith('ca_')
            ->and(flagsOnInRun())->not->toContain('aud_win10_follow');

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.aud_win10_follow', true);
        app(InterfaceFlags::class)->set('aud_win10_follow', false, 0, [], [], 'off');
        $api->getJson('/api/config')->assertOk()->assertJsonPath('ui_flags.aud_win10_follow', false);
        $api->putJson('/api/account/ui', ['design' => null])->assertOk()->assertJsonPath('ui_flags.aud_win10_follow', false);
    });

    it('says what it does in plain words, in English and Urdu, with no technical words', function () {
        $english = InterfaceFlags::LABELS['aud_win10_follow'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Desktop on Windows 10: Their voice recorded from the speaker or headphones the call app plays on (on by default)')
            ->and($urdu)->toBe('ڈیسک ٹاپ، Windows 10: ان کی آواز اسی اسپیکر یا ہیڈفون سے ریکارڈ ہوتی ہے جس پر کال ایپ کی آواز آتی ہے (شروع سے آن)');
        foreach ([$english, $urdu] as $line) {
            expect($line)->not->toMatch('/output|input|endpoint|loopback|render|device|aud_|آؤٹ پٹ|ان پٹ|ڈیوائس/i');
        }
    });
});

describe('request messages (contract 2.0.0-cc)', function () {
    it('starts off for everyone, turns on for the admin\'s lists or everyone, never opt-in', function () {
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);

        expect(InterfaceFlags::names())->toContain('request_messages')
            ->and(InterfaceFlags::defaultAvailability('request_messages'))->toBe('off')
            ->and(InterfaceFlags::hasOptIn('request_messages'))->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['request_messages'])->toBeFalse();

        $flags->set('request_messages', false, 0, [], [$listed->id], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'request_messages')->value('availability'))->toBe('off')
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith(['request_messages']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());

        $flags->set('request_messages', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['request_messages'])->toBeTrue()->and($flags->active('request_messages', $other))->toBeTrue();
    });

    it('is not the design: "Switch back to classic" leaves it as it is', function () {
        $user = Fx::user();
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        app(InterfaceFlags::class)->set('request_messages', true, 0, [], []);

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.request_messages', true);
    });

    it('says what it does in plain words, in English and Urdu', function () {
        $english = InterfaceFlags::LABELS['request_messages'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Request links: the sender writes a message, records voice notes and adds screenshots and files, sent together')
            ->and($urdu)->not->toBe($english)->toContain('وائس نوٹس');
        foreach ([$english, $urdu] as $line) {
            expect($line)->not->toContain('_')->not->toMatch('/submission|payload|html/i');
        }
    });
});

describe('the desktop\'s small windows in calls (contract 2.0.0-bm)', function () {
    it('starts off for everyone, turns on for the admin\'s lists or everyone, never opt-in', function () {
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);

        expect(InterfaceFlags::names())->toContain('ui_compact_floating')
            ->and(InterfaceFlags::defaultAvailability('ui_compact_floating'))->toBe('off')
            ->and(InterfaceFlags::hasOptIn('ui_compact_floating'))->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['ui_compact_floating'])->toBeFalse();

        $flags->set('ui_compact_floating', false, 0, [], [$listed->id], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'ui_compact_floating')->value('availability'))->toBe('off')
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith(['ui_compact_floating']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());

        $flags->set('ui_compact_floating', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['ui_compact_floating'])->toBeTrue()->and($flags->forEveryone('ui_compact_floating'))->toBeTrue();
    });

    it('is not the design: "Switch back to classic" leaves it as it is', function () {
        $user = Fx::user();
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        app(InterfaceFlags::class)->set('ui_compact_floating', true, 0, [], []);

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.ui_compact_floating', true);
    });

    it('says what it does in plain words, in English and Urdu', function () {
        $english = InterfaceFlags::LABELS['ui_compact_floating'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Desktop: the windows shown in calls (captions and the Call Assistant card) small by default, in sizes S, M and L')
            ->and($urdu)->not->toBe($english)->toContain('کال اسسٹنٹ');
        foreach ([$english, $urdu] as $line) {
            expect($line)->not->toContain('_')->not->toMatch('/floating|compact|overlay/i');
        }
    });
});

describe('the v2.1 flags (contract 2.0.0-r)', function () {
    it('starts each off with empty lists, so it is off for everyone until the admin lists someone', function () {
        foreach (InterfaceFlags::V21 as $flag) {
            expect(InterfaceFlag::query()->where('flag', $flag)->exists())->toBeFalse($flag);
        }
        $user = Fx::user();
        foreach (InterfaceFlags::V21 as $flag) {
            expect(uiFlagsOf($user)[0][$flag])->toBeFalse($flag);
        }
    });

    it('turns each on for the people, the workspaces or the share the admin lists, and for nobody else', function () {
        [$owner, $teammate, $other] = [Fx::user(), Fx::user(), Fx::user()];
        foreach (InterfaceFlags::V21 as $i => $flag) {
            app(InterfaceFlags::class)->set($flag, false, 0, $i === 0 ? [$teammate->current_workspace_id] : [], [$owner->id]);
        }

        expect(uiFlagsOf($owner)[0])->toBe(flagsWith(InterfaceFlags::V21))
            ->and(uiFlagsOf($teammate)[0])->toBe(flagsWith(['v21_aftercall_notify']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());
        app(InterfaceFlags::class)->set('v21_zoom', true, 0, [], []);
        expect(uiFlagsOf($other)[0])->toBe(flagsWith(['v21_zoom']));
    });

    it('has v21_urdu, the desktop\'s Urdu: off or everyone like the others, never opt-in (2.0.0-v, an addition)', function () {
        expect(InterfaceFlags::V21)->toContain('v21_urdu')
            ->and(InterfaceFlags::LABELS['v21_urdu'])->toBe('v2.1 desktop: the app in the account\'s language (Urdu)')
            ->and(InterfaceFlags::hasOptIn('v21_urdu'))->toBeFalse()
            ->and(array_slice(InterfaceFlags::V21, -1))->toBe(['v21_urdu']);

        [$admin, $other] = [Fx::user(), Fx::user()];
        expect(uiFlagsOf($admin)[0]['v21_urdu'])->toBeFalse();
        app(InterfaceFlags::class)->set('v21_urdu', false, 0, [], [$admin->id]);
        expect(uiFlagsOf($admin)[0])->toBe(flagsWith(['v21_urdu']))->and(uiFlagsOf($other)[0])->toBe(flagsWith());
        app(InterfaceFlags::class)->set('v21_urdu', true, 0, [], []);
        expect(uiFlagsOf($other)[0])->toBe(flagsWith(['v21_urdu']));
    });

    it('has no opt-in, and the person\'s design choice neither turns one on nor off', function () {
        $flags = app(InterfaceFlags::class);
        foreach (InterfaceFlags::UI_V2 as $flag) {
            $flags->set($flag, false, 0, [], [], 'opt_in');
        }
        $flags->set('v21_preview_pane', false, 0, [], [], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'v21_preview_pane')->value('availability'))->toBe('off');

        $tries = Fx::user();
        $flags->setDesign($tries, 'v2');
        expect($flags->for($tries->fresh()))->toMatchArray(['ui_v2.home' => true, 'v21_preview_pane' => false]);

        $listed = Fx::user();
        $flags->set('v21_panel_flyout', false, 0, [], [$listed->id]);
        $flags->setDesign($listed, 'classic');
        expect($flags->for($listed->fresh()))->toMatchArray(['ui_v2.home' => false, 'v21_panel_flyout' => true]);
    });

    it('is in GET /api/account/ui as in GET /api/config', function () {
        $owner = Fx::user();
        app(InterfaceFlags::class)->set('v21_aftercall_card', false, 0, [], [$owner->id]);
        $ui = test()->api(Fx::token(Fx::device($owner, ['workspace_id' => $owner->current_workspace_id])))->getJson('/api/account/ui')->assertOk()->json('ui_flags');

        expect($ui)->toBe(flagsWith(['v21_aftercall_card']))->and($ui['v21_aftercall_card'] ?? null)->toBeTrue();
    });
});

it('turns a flag on for everyone', function () {
    app(InterfaceFlags::class)->set('ui_v2.home', true, 0, [], []);

    expect(uiFlagsOf(Fx::user())[0])->toBe(flagsWith(['ui_v2.home']))
        ->and(uiFlagsOf(Fx::user())[0])->toBe(flagsWith(['ui_v2.home']));
});

it('turns a flag on for one person only', function () {
    [$sana, $omar] = [Fx::user(), Fx::user()];
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [$sana->id]);

    expect(uiFlagsOf($sana)[0])->toBe(flagsWith(['ui_v2.library']))
        ->and(uiFlagsOf($omar)[0])->toBe(flagsWith());
});

it('turns a flag on for one workspace, by the device\'s workspace', function () {
    [$sana, $omar] = [Fx::user(), Fx::user()];
    app(InterfaceFlags::class)->set('live_assist', false, 0, [$sana->current_workspace_id], []);

    expect(uiFlagsOf($sana)[0])->toBe(flagsWith(['live_assist']))
        ->and(uiFlagsOf($omar)[0])->toBe(flagsWith());
});

it('turns a flag on for a share of accounts, the same accounts every time', function () {
    $people = collect(range(1, 40))->map(fn () => Fx::user());
    $flags = app(InterfaceFlags::class);
    $flags->set('ui_v2.ask', false, 30, [], []);

    foreach ($people->take(12) as $person) {
        $expected = InterfaceFlags::bucket('ui_v2.ask', $person->id) < 30;
        expect(uiFlagsOf($person)[0]['ui_v2.ask'])->toBe($expected)
            ->and(uiFlagsOf($person)[0]['ui_v2.ask'])->toBe($expected);
    }
    // About the share asked for, and a larger share keeps everyone who had it.
    $on = $people->filter(fn (User $p): bool => $flags->active('ui_v2.ask', $p));
    expect($on->count())->toBeGreaterThan(2)->toBeLessThan(25);
    $flags->set('ui_v2.ask', false, 60, [], []);
    expect($on->every(fn (User $p): bool => $flags->active('ui_v2.ask', $p)))->toBeTrue();
    // 100 is everyone, 0 nobody.
    $flags->set('ui_v2.ask', false, 100, [], []);
    expect($people->every(fn (User $p): bool => $flags->active('ui_v2.ask', $p)))->toBeTrue();
    $flags->set('ui_v2.ask', false, 0, [], []);
    expect($people->contains(fn (User $p): bool => $flags->active('ui_v2.ask', $p)))->toBeFalse();
});

it('turns every ui_v2 flag off with Switch back to classic, but not live_assist, the v2.1 flags or call_rules, and back on', function () {
    $user = Fx::user();
    $flags = app(InterfaceFlags::class);
    foreach (InterfaceFlags::names() as $name) {
        $flags->set($name, true, 0, [], []);
    }
    $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));

    $api->putJson('/api/account/ui', ['classic' => true])->assertOk()
        // Since 2.0.0-r the v2.1 flags are not the design either: classic leaves them as the admin set them (since
        // 2.0.0-w call_rules too, since 2.0.0-bm ui_compact_floating, 2.0.0-bq export_proof, 2.0.0-cc request_messages, 2.0.0-cf row_menu_v2, 2.0.0-cg sidebar_custom,
        // 2.0.0-cj projects_v2, 2.0.0-ce labels_v2).
        ->assertExactJson(['ui_flags' => flagsWith(['live_assist', ...InterfaceFlags::V21, InterfaceFlags::CALL_RULES, InterfaceFlags::CA_SCREEN_HELP, InterfaceFlags::CA_NAMES, InterfaceFlags::CA_TIERS, ...InterfaceFlags::CA_APPS, InterfaceFlags::CA_PHONE_VIEW, InterfaceFlags::UI_COMPACT_FLOATING, InterfaceFlags::EXPORT_PROOF, InterfaceFlags::REQUEST_MESSAGES, InterfaceFlags::ROW_MENU_V2, InterfaceFlags::SIDEBAR_CUSTOM, InterfaceFlags::PROJECTS_V2, InterfaceFlags::LABELS_V2]), 'ui_classic' => true,
            // A person who went back to classic can try the new design again.
            'ui_design' => ['choice' => 'classic', 'current' => 'classic', 'can_try' => true, 'can_switch_back' => false]]);
    expect($api->getJson('/api/config')->json('ui_flags'))->toBe(flagsWith(['live_assist', ...InterfaceFlags::V21, InterfaceFlags::CALL_RULES, InterfaceFlags::CA_SCREEN_HELP, InterfaceFlags::CA_NAMES, InterfaceFlags::CA_TIERS, ...InterfaceFlags::CA_APPS, InterfaceFlags::CA_PHONE_VIEW, InterfaceFlags::UI_COMPACT_FLOATING, InterfaceFlags::EXPORT_PROOF, InterfaceFlags::REQUEST_MESSAGES, InterfaceFlags::ROW_MENU_V2, InterfaceFlags::SIDEBAR_CUSTOM, InterfaceFlags::PROJECTS_V2, InterfaceFlags::LABELS_V2]))
        ->and($user->fresh()->ui_classic)->toBeTrue();

    $api->putJson('/api/account/ui', ['classic' => false])->assertOk()->assertJsonPath('ui_classic', false);
    expect($api->getJson('/api/config')->json('ui_flags'))->toBe(flagsWith(InterfaceFlags::names()));
    $api->putJson('/api/account/ui', ['classic' => 'maybe'])->assertStatus(422);
    $api->putJson('/api/account/ui', [])->assertStatus(422);
});

it('ignores a flag it does not know', function () {
    $flags = app(InterfaceFlags::class);
    $flags->set('ui_v3.everything', true, 100, [], []);
    expect(InterfaceFlag::query()->where('flag', 'ui_v3.everything')->exists())->toBeFalse();
    // A row made some other way is not answered either.
    InterfaceFlag::query()->create(['flag' => 'ui_v3.everything', 'everyone' => true]);
    $flags->forget();

    expect(uiFlagsOf(Fx::user())[0])->toBe(flagsWith())
        ->and($flags->active('ui_v3.everything', Fx::user()))->toBeFalse();
});

it('needs config:read to switch back to classic', function () {
    $device = Fx::device();
    $this->api(Fx::token($device, ['sessions:write']))->putJson('/api/account/ui', ['classic' => true])->assertForbidden();
    expect($device->user->fresh()->ui_classic)->toBeFalse();
});

describe('the console', function () {
    beforeEach(fn () => Filament::setCurrentPanel('app'));

    it('offers Try the new design in classic Appearance and Switch back to classic in the new one, both ways', function () {
        $user = Fx::user();
        $this->actingAs($user, 'web');
        $page = fn (): string => (string) $this->get('/app/settings/appearance')->assertOk()->getContent();
        foreach (InterfaceFlags::CONSOLE as $flag) {
            app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
        }
        SettingsContext::forget();
        // Nothing open to try: neither row.
        expect($page())->not->toContain('Try the new design')->not->toContain('Switch back to classic');

        // Opt-in: classic offers Try the new design.
        foreach (InterfaceFlags::CONSOLE as $flag) {
            app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'opt_in');
        }
        SettingsContext::forget();
        expect($page())->toContain('Try the new design')->not->toContain('Switch back to classic');

        Livewire::test(EditProfile::class, ['subpage' => 'appearance'])->call('tryNewDesign')->assertRedirect('/app/settings/appearance');
        expect($user->fresh()->ui_design)->toBe('v2')
            ->and(app(InterfaceFlags::class)->active('ui_v2.shell', $user->fresh()))->toBeTrue();
        SettingsContext::forget();
        expect($page())->toContain('Switch back to classic')->not->toContain('Try the new design');

        // And back.
        Livewire::test(EditProfile::class, ['subpage' => 'appearance'])->call('switchBackToClassic')->assertRedirect('/app/settings/appearance');
        expect($user->fresh()->ui_design)->toBe('classic')->and($user->fresh()->ui_classic)->toBeTrue()
            ->and(app(InterfaceFlags::class)->active('ui_v2.shell', $user->fresh()))->toBeFalse();
        SettingsContext::forget();
        expect($page())->toContain('Try the new design');
    });

    it('does nothing when Try the new design is not open to the person', function () {
        $user = Fx::user();
        $this->actingAs($user, 'web');
        foreach (InterfaceFlags::CONSOLE as $flag) {
            app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
        }

        Livewire::test(EditProfile::class, ['subpage' => 'appearance'])->call('tryNewDesign')->assertNoRedirect();
        expect($user->fresh()->ui_design)->toBeNull();
    });
});

describe('the admin panel', function () {
    beforeEach(fn () => Filament::setCurrentPanel('admin'));

    it('lets the super admin set each flag, and nobody else open the page', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $sana = Fx::user();
        $this->actingAs($admin, 'web');

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('Call Assistant')
            ->set('data.ui_v2__home.availability', 'everyone')
            ->set('data.live_assist.people', [$sana->id])
            ->set('data.ui_v2__library.percent', 25)
            ->call('save')->assertHasNoErrors()->assertNotified('Saved');

        expect(InterfaceFlag::query()->where('flag', 'ui_v2.home')->value('everyone'))->toBeTrue()
            ->and(InterfaceFlag::query()->where('flag', 'ui_v2.library')->value('percent'))->toBe(25)
            ->and(app(InterfaceFlags::class)->for($sana))->toMatchArray(['ui_v2.home' => true, 'live_assist' => true]);

        // Since 2.0.0-r v2.1's five flags are there too (off or everyone, like Live Assist), set here for one person.
        $page = Livewire::test(InterfaceFlagsPage::class);
        foreach (InterfaceFlags::V21 as $flag) {
            $page->assertSee($flag)->assertSee(InterfaceFlags::LABELS[$flag]);
        }
        $page->set('data.v21_panel_flyout.people', [$sana->id])->call('save')->assertHasNoErrors();
        expect(app(InterfaceFlags::class)->for($sana))->toMatchArray(['v21_panel_flyout' => true, 'v21_zoom' => false])
            ->and(app(InterfaceFlags::class)->for(Fx::user()))->toMatchArray(['v21_panel_flyout' => false]);

        $this->actingAs(Fx::user(), 'web');
        expect(InterfaceFlagsPage::canAccess())->toBeFalse();
        $this->get(InterfaceFlagsPage::getUrl(panel: 'admin'))->assertForbidden();
    });

    it('lists aud_win10_follow with its line, on Everyone until the admin turns it off, and on again', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');
        $on = fn (): bool => app(InterfaceFlags::class)->active('aud_win10_follow', $person);

        // Saving the page as it opens keeps it on.
        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('aud_win10_follow')->assertSee(InterfaceFlags::LABELS['aud_win10_follow'])
            ->assertSet('data.aud_win10_follow.availability', 'everyone')->call('save')->assertHasNoErrors();
        expect(InterfaceFlag::query()->where('flag', 'aud_win10_follow')->value('availability'))->toBe('everyone')->and($on())->toBeTrue();

        Livewire::test(InterfaceFlagsPage::class)->set('data.aud_win10_follow.availability', 'off')->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(InterfaceFlag::query()->where('flag', 'aud_win10_follow')->value('availability'))->toBe('off')->and($on())->toBeFalse();

        Livewire::test(InterfaceFlagsPage::class)->assertSet('data.aud_win10_follow.availability', 'off')
            ->set('data.aud_win10_follow.availability', 'everyone')->call('save')->assertHasNoErrors();
        expect($on())->toBeTrue();
    });

    it('lists ui_compact_floating with its line, Off until the admin switches it on for everyone', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');
        $on = fn (): bool => app(InterfaceFlags::class)->active('ui_compact_floating', $person);

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('ui_compact_floating')->assertSee(InterfaceFlags::LABELS['ui_compact_floating'])
            ->assertSet('data.ui_compact_floating.availability', 'off')->call('save')->assertHasNoErrors();
        expect($on())->toBeFalse();

        Livewire::test(InterfaceFlagsPage::class)->set('data.ui_compact_floating.availability', 'everyone')->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(InterfaceFlag::query()->where('flag', 'ui_compact_floating')->value('availability'))->toBe('everyone')->and($on())->toBeTrue();
    });
});

describe('rows with one menu, kept inside the window (contract 2.0.0-cf)', function () {
    it('starts off for everyone, turns on for the admin\'s lists or everyone, never opt-in', function () {
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);

        expect(InterfaceFlags::names())->toContain('row_menu_v2')
            ->and(InterfaceFlags::defaultAvailability('row_menu_v2'))->toBe('off')
            ->and(InterfaceFlags::hasOptIn('row_menu_v2'))->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['row_menu_v2'])->toBeFalse();

        $flags->set('row_menu_v2', false, 0, [], [$listed->id], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'row_menu_v2')->value('availability'))->toBe('off')
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith(['row_menu_v2']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());

        $flags->set('row_menu_v2', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['row_menu_v2'])->toBeTrue()->and($flags->forEveryone('row_menu_v2'))->toBeTrue();
    });

    it('is not the design: "Switch back to classic" leaves it as it is', function () {
        $user = Fx::user();
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        app(InterfaceFlags::class)->set('row_menu_v2', true, 0, [], []);

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.row_menu_v2', true);
    });

    it('says what it does in plain words, in English and Urdu', function () {
        $english = InterfaceFlags::LABELS['row_menu_v2'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Desktop: rows with one menu (an arrow and a right-click), kept inside the window, and selection mode')
            ->and($urdu)->not->toBe($english)->toContain('ڈیسک ٹاپ');
    });

    it('is listed on the admin page with its line, Off until the admin switches it on for everyone', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');
        $on = fn (): bool => app(InterfaceFlags::class)->active('row_menu_v2', $person);

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('row_menu_v2')->assertSee(InterfaceFlags::LABELS['row_menu_v2'])
            ->assertSet('data.row_menu_v2.availability', 'off')->call('save')->assertHasNoErrors();
        expect($on())->toBeFalse();

        Livewire::test(InterfaceFlagsPage::class)->set('data.row_menu_v2.availability', 'everyone')->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(InterfaceFlag::query()->where('flag', 'row_menu_v2')->value('availability'))->toBe('everyone')->and($on())->toBeTrue();
    });
});

describe('the redesigned Projects (contract 2.0.0-cj, proposed in 2.0.0-cd)', function () {
    it('starts off for everyone, turns on for the admin\'s lists or everyone, never opt-in', function () {
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);

        expect(InterfaceFlags::names())->toContain('projects_v2')
            ->and(InterfaceFlags::defaultAvailability('projects_v2'))->toBe('off')
            ->and(InterfaceFlags::hasOptIn('projects_v2'))->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['projects_v2'])->toBeFalse();

        $flags->set('projects_v2', false, 0, [], [$listed->id], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'projects_v2')->value('availability'))->toBe('off')
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith(['projects_v2']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());

        $flags->set('projects_v2', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['projects_v2'])->toBeTrue()->and($flags->forEveryone('projects_v2'))->toBeTrue();
    });

    it('is not the design: "Switch back to classic" leaves it as it is', function () {
        $user = Fx::user();
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        app(InterfaceFlags::class)->set('projects_v2', true, 0, [], []);

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.projects_v2', true);
    });

    it('says what it does in plain words, in English and Urdu', function () {
        $english = InterfaceFlags::LABELS['projects_v2'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Apps and console: the redesigned Projects (the sidebar list, All projects, the project page and the New project dialog)')
            ->and($urdu)->not->toBe($english)->toContain('پروجیکٹ');
    });

    it('is listed on the admin page with its line, Off until the admin switches it on for everyone', function () {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');
        $on = fn (): bool => app(InterfaceFlags::class)->active('projects_v2', $person);

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('projects_v2')->assertSee(InterfaceFlags::LABELS['projects_v2'])
            ->assertSet('data.projects_v2.availability', 'off')->call('save')->assertHasNoErrors();
        expect($on())->toBeFalse();

        Livewire::test(InterfaceFlagsPage::class)->set('data.projects_v2.availability', 'everyone')->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(InterfaceFlag::query()->where('flag', 'projects_v2')->value('availability'))->toBe('everyone')->and($on())->toBeTrue();
    });
});

describe('labels v2: suggested labels, the label editor, the limit and Undo (contract 2.0.0-ce)', function () {
    it('starts off for everyone, turns on for the admin\'s lists or everyone, never opt-in', function () {
        [$listed, $other] = [Fx::user(['name' => 'Listed Person', 'email' => 'listed.labels@example.test']), Fx::user(['name' => 'Other Person', 'email' => 'other.labels@example.test'])];
        $flags = app(InterfaceFlags::class);

        expect(InterfaceFlags::names())->toContain('labels_v2')
            ->and(InterfaceFlags::defaultAvailability('labels_v2'))->toBe('off')
            ->and(InterfaceFlags::hasOptIn('labels_v2'))->toBeFalse()
            ->and(uiFlagsOf($listed)[0]['labels_v2'])->toBeFalse();

        $flags->set('labels_v2', false, 0, [], [$listed->id], 'opt_in');
        expect(InterfaceFlag::query()->where('flag', 'labels_v2')->value('availability'))->toBe('off')
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith(['labels_v2']))
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());

        $flags->set('labels_v2', true, 0, [], []);
        expect(uiFlagsOf($other)[0]['labels_v2'])->toBeTrue()->and($flags->forEveryone('labels_v2'))->toBeTrue();
    });

    it('is not the design: "Switch back to classic" leaves it as it is', function () {
        $user = Fx::user(['name' => 'Classic Person', 'email' => 'classic.labels@example.test']);
        $api = $this->api(Fx::token(Fx::device($user, ['workspace_id' => $user->current_workspace_id])));
        app(InterfaceFlags::class)->set('labels_v2', true, 0, [], []);

        $api->putJson('/api/account/ui', ['design' => 'classic'])->assertOk()->assertJsonPath('ui_flags.labels_v2', true);
    });

    it('says what it does in plain words, in English and Urdu', function () {
        $english = InterfaceFlags::LABELS['labels_v2'];
        app()->setLocale('ur');
        $urdu = __($english);
        app()->setLocale('en');

        expect($english)->toBe('Labels: suggested labels, the label editor with icons and more colours, at most 100 labels, and Undo after a delete')
            ->and($urdu)->not->toBe($english)->toContain('لیبل');
    });

    it('is listed on the admin page with its line, Off until the admin switches it on for everyone', function () {
        $admin = Fx::user(['name' => 'Server Admin', 'email' => 'server.admin.labels@example.test']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user(['name' => 'Some Person', 'email' => 'some.person.labels@example.test']);
        $this->actingAs($admin, 'web');
        $on = fn (): bool => app(InterfaceFlags::class)->active('labels_v2', $person);

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('labels_v2')->assertSee(InterfaceFlags::LABELS['labels_v2'])
            ->assertSet('data.labels_v2.availability', 'off')->call('save')->assertHasNoErrors();
        expect($on())->toBeFalse();

        Livewire::test(InterfaceFlagsPage::class)->set('data.labels_v2.availability', 'everyone')->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(InterfaceFlag::query()->where('flag', 'labels_v2')->value('availability'))->toBe('everyone')->and($on())->toBeTrue();
    });
});

describe('the eleven Madad flags, outside the apps\' own list (gt_ and md_)', function () {
    $eleven = ['gt_captions', 'gt_doubt', 'gt_voice', 'gt_read_only', 'md_window', 'md_ear2', 'md_check', 'md_people', 'md_agreed', 'md_page', 'md_sign'];

    it('starts every one off, turns each on by itself for the admin\'s lists or everyone, never opt-in', function () use ($eleven) {
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);
        $on = fn (User $person): array => array_values(array_filter($eleven, fn (string $flag): bool => $flags->active($flag, $person)));

        expect([InterfaceFlags::GT_CAPTIONS, InterfaceFlags::GT_DOUBT, InterfaceFlags::GT_VOICE, InterfaceFlags::GT_READ_ONLY, InterfaceFlags::MD_WINDOW,
            InterfaceFlags::MD_EAR2, InterfaceFlags::MD_CHECK, InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_AGREED, InterfaceFlags::MD_PAGE, InterfaceFlags::MD_SIGN])->toBe($eleven)
            ->and(array_values(array_diff($eleven, InterfaceFlags::SERVER_ONLY)))->toBe([])
            ->and(array_values(array_intersect($eleven, InterfaceFlags::names())))->toBe([])
            ->and($on($listed))->toBe([]);
        foreach ($eleven as $flag) {
            expect(InterfaceFlags::defaultAvailability($flag))->toBe('off', $flag)->and($flags->forEveryone($flag))->toBeFalse($flag);

            $flags->set($flag, false, 0, [], [$listed->id], 'opt_in');
            expect(InterfaceFlag::query()->where('flag', $flag)->value('availability'))->toBe('off', $flag)
                ->and($on($listed))->toBe([$flag])->and($on($other))->toBe([]);

            $flags->set($flag, true, 0, [], []);
            expect($on($other))->toBe([$flag])->and($flags->forEveryone($flag))->toBeTrue($flag);
            $flags->set($flag, false, 0, [], [], 'off');
        }
    });

    it('never sends one to the apps while Madad is shut, not even with all eleven on for everyone', function () use ($eleven) {
        $person = Fx::user();
        $api = $this->api(Fx::token(Fx::device($person, ['workspace_id' => $person->current_workspace_id])));
        $expectNone = function () use ($api, $eleven): void {
            foreach ([$api->getJson('/api/config'), $api->getJson('/api/account/ui'), $api->putJson('/api/account/ui', ['design' => null])] as $answer) {
                expect($answer->assertOk()->json('ui_flags'))->toBe(flagsWith());
                foreach ($eleven as $flag) {
                    expect((string) $answer->getContent())->not->toContain($flag);
                }
            }
        };

        $expectNone();
        foreach ($eleven as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], []);
        }
        $expectNone();
    });

    it('tells a person\'s app the ones an app draws, once Madad is open and only while each is on for that person', function () use ($eleven) {
        config(['madad.open' => true]);
        [$listed, $other] = [Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);
        $inside = ['md_ear2', 'md_sign', 'md_ear2_me', 'md_every_line', 'madad_trial'];
        $all = [...array_diff($eleven, $inside), ...$inside];
        $told = ['gt_captions', 'gt_doubt', 'gt_voice', 'gt_read_only', 'md_window', 'md_check', 'md_people', 'md_agreed', 'md_page'];

        expect(InterfaceFlags::MADAD_TOLD)->toBe($told)
            ->and(uiFlagsOf($listed)[0])->toBe(flagsWith());
        foreach ($all as $flag) {
            $flags->set($flag, false, 0, [], [$listed->id]);
        }
        // The listed person's app hears the nine it draws, at the end of the list; nobody else's hears a name of Madad.
        expect(uiFlagsOf($listed)[0])->toBe([...flagsWith(), ...array_fill_keys($told, true)])
            ->and(uiFlagsOf($other)[0])->toBe(flagsWith());
        $api = $this->api(Fx::token(Fx::device($listed, ['workspace_id' => $listed->current_workspace_id])));
        expect($api->getJson('/api/account/ui')->assertOk()->json('ui_flags'))->toBe([...flagsWith(), ...array_fill_keys($told, true)]);

        // Off again, one by one: a switch that is off is not in the answer, not even as `false`.
        foreach ($told as $i => $flag) {
            $flags->set($flag, false, 0, [], []);
            expect(uiFlagsOf($listed)[0])->toBe([...flagsWith(), ...array_fill_keys(array_slice($told, $i + 1), true)]);
        }

        // The door shut again takes all of it away, whatever the switches say.
        $flags->set('md_window', true, 0, [], []);
        expect(uiFlagsOf($other)[0])->toBe([...flagsWith(), 'md_window' => true]);
        config(['madad.open' => false]);
        expect(uiFlagsOf($other)[0])->toBe(flagsWith());
    });

    it('tells every app that numbers are kept from the engines while that is on for everyone, with Madad open or shut', function () {
        $person = Fx::user();
        $flags = app(InterfaceFlags::class);
        foreach ([false, true] as $open) {
            config(['madad.open' => $open]);
            $flags->set('gt_numbers', false, 0, [], [$person->id]);
            expect(uiFlagsOf($person)[0])->toBe(flagsWith());
            $flags->set('gt_numbers', true, 0, [], []);
            expect(uiFlagsOf($person)[0])->toBe([...flagsWith(), 'gt_numbers' => true]);
        }
    });

    it('lists each on the admin page with its own line, Off until the admin switches it on', function () use ($eleven) {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');
        $on = fn (): array => array_values(array_filter($eleven, fn (string $flag): bool => app(InterfaceFlags::class)->active($flag, $person)));

        $page = Livewire::test(InterfaceFlagsPage::class)->assertOk();
        foreach ($eleven as $flag) {
            expect(InterfaceFlags::LABELS[$flag] ?? '')->toStartWith('Madad: ')->not->toContain('_');
            $page->assertSee($flag)->assertSee(InterfaceFlags::LABELS[$flag])->assertSet("data.{$flag}.availability", 'off');
        }
        // Saving the page as it opens leaves all nine off.
        $page->call('save')->assertHasNoErrors();
        expect($on())->toBe([]);

        Livewire::test(InterfaceFlagsPage::class)->set('data.gt_doubt.people', [$person->id])->set('data.md_window.availability', 'everyone')
            ->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect($on())->toBe(['gt_doubt', 'md_window']);
    });
});

describe('the people of Madad\'s trial (madad_trial), only by the admin\'s lists', function (): void {
    it('is on for a person or a workspace of the lists, and nothing else can switch it on', function (): void {
        [$listed, $colleague, $other] = [Fx::user(), Fx::user(), Fx::user()];
        $flags = app(InterfaceFlags::class);
        $on = fn (User $person): bool => $flags->active(InterfaceFlags::MADAD_TRIAL, $person);
        expect($on($listed))->toBeFalse()->and(InterfaceFlags::SERVER_ONLY)->toContain('madad_trial')->and(InterfaceFlags::names())->not->toContain('madad_trial');

        $flags->set('madad_trial', true, 100, [(int) $colleague->current_workspace_id], [$listed->id], 'everyone');
        expect([$on($listed), $on($colleague), $on($other)])->toBe([true, true, false])->and($flags->forEveryone('madad_trial'))->toBeFalse()
            ->and(InterfaceFlag::query()->where('flag', 'madad_trial')->sole()->only(['everyone', 'availability', 'percent']))->toBe(['everyone' => false, 'availability' => 'off', 'percent' => 0]);

        InterfaceFlag::query()->where('flag', 'madad_trial')->update(['everyone' => true, 'availability' => 'everyone', 'percent' => 100]);
        $flags->forget();
        expect([$on($listed), $on($other), $flags->forEveryone('madad_trial')])->toBe([true, false, false]);
    });

    it('is listed on the admin page with its line, and offers the lists alone', function (): void {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();
        $person = Fx::user();
        $this->actingAs($admin, 'web');

        Livewire::test(InterfaceFlagsPage::class)->assertOk()->assertSee('madad_trial')->assertSee(InterfaceFlags::LABELS['madad_trial'])->assertSee('Only the lists below')
            ->assertFormFieldHidden('madad_trial.percent')
            ->set('data.madad_trial.people', [$person->id])->call('save')->assertHasNoErrors()->assertNotified('Saved');
        expect(app(InterfaceFlags::class)->active('madad_trial', $person))->toBeTrue()->and(app(InterfaceFlags::class)->active('madad_trial', $admin))->toBeFalse();
    });
});

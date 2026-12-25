<?php

declare(strict_types=1);

use App\Filament\Support\ConsoleV2;
use App\Filament\Support\ProjectLooks;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Blade;

/*
 * The redesigned Projects' looks (projects_v2, contract 2.0.0-cj; 2.0.0-cd "Project looks and Overview"): until the
 * server keeps a project's own colour, each project's mark is its initials on the colour picked from its name, the
 * same as the apps draw it (desktop/src/v2/projects/looks.ts and its tests).
 */

function projectsV2Flags(bool $projects, bool $frame = true): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $frame, 0, [], [], $frame ? 'everyone' : 'off');
    }
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, $projects, 0, [], [], $projects ? 'everyone' : 'off');
}

it('picks the same default colour from a name as the apps', function () {
    // The desktop's own examples (projectsSidebar.test.tsx, newProject.test.tsx): trimmed, lower case, CRC-32 mod 8.
    expect(ProjectLooks::defaultColor('  Acme Holdings '))->toBe('indigo')
        ->and(ProjectLooks::defaultColor('Acme'))->toBe('amber')
        ->and(ProjectLooks::defaultColor('Omar Jamaica Client'))->toBe('pink')
        ->and(ProjectLooks::defaultColor('Qureshi Textiles'))->toBe('red')
        ->and(ProjectLooks::defaultColor('ACME'))->toBe('amber');
});

it('takes the first letters of the first two words, or two letters of one word, keeping a letter whole', function () {
    expect(ProjectLooks::initials('Acme Holdings'))->toBe('AH')
        ->and(ProjectLooks::initials('Acme'))->toBe('AC')
        ->and(ProjectLooks::initials('  acme   holdings  ltd '))->toBe('AH')
        ->and(ProjectLooks::initials('Acme', '🦊'))->toBe('🦊')
        ->and(ProjectLooks::initials(''))->toBe('')
        // A sign between two words is no letter; a name of signs alone keeps them.
        ->and(ProjectLooks::initials('Ali & Sons'))->toBe('AS')
        ->and(ProjectLooks::initials('James · Harbor Foods'))->toBe('JH')
        ->and(ProjectLooks::initials('(Q3) Audit'))->toBe('QA')
        ->and(ProjectLooks::initials('🦊'))->toBe('🦊')
        // A letter with a combining mark stays one letter (a grapheme), in Latin and Urdu.
        ->and(ProjectLooks::initials("e\u{0301}cole Paris"))->toBe("E\u{0301}P")
        ->and(ProjectLooks::initials('اسلام آباد'))->toBe('اآ');
});

it('uses a colour the server keeps once it is one it knows, else the default', function () {
    $project = Client::factory()->make(['name' => 'Acme']);
    expect(ProjectLooks::color($project))->toBe('amber');

    $project->setAttribute('color_token', 'green');
    expect(ProjectLooks::color($project))->toBe('green');

    $project->setAttribute('color_token', 'orange');
    expect(ProjectLooks::color($project))->toBe('orange');

    $project->setAttribute('color_token', 'chartreuse');
    expect(ProjectLooks::color($project))->toBe('amber');
});

it('has the server\'s colours, offers the apps\' six and draws every colour in one the console has', function () {
    expect(ProjectLooks::COLOR_TOKENS)->toBe(App\Services\Projects\ProjectLooks::COLOR_TOKENS)
        ->and(array_keys(ProjectLooks::PICKABLE))->toBe(['teal', 'blue', 'green', 'amber', 'red', 'pink']);
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    foreach (ProjectLooks::COLOR_TOKENS as $token) {
        expect($css)->toContain('.v2-project-icon--'.ProjectLooks::drawn($token).' { background-color: var(--el-role-label-'.ProjectLooks::drawn($token).'-fill);');
    }
    expect(ProjectLooks::drawn('indigo'))->toBe('blue')->and(ProjectLooks::drawn('purple'))->toBe('pink')
        ->and(ProjectLooks::drawn('cyan'))->toBe('teal')->and(ProjectLooks::drawn('orange'))->toBe('orange')->and(ProjectLooks::drawn('grey'))->toBe('grey');
});

it('draws the look picker: the mark and six swatches, the chosen one checked, the default while none is', function () {
    $html = Blade::render('<x-el.v2.project-look name="Acme" model="data.color_token" />');

    expect($html)->toContain('role="radiogroup" aria-label="Colour"')->toContain('data-project-look-mark')
        ->toContain('v2-project-icon v2-project-icon--lg v2-project-icon--amber')
        ->and(substr_count($html, 'role="radio"'))->toBe(6)
        ->and($html)->toMatch('~aria-label="Amber" title="Amber"\s+aria-checked="true" tabindex="0"~')
        ->toMatch('~aria-label="Teal" title="Teal"\s+aria-checked="false" tabindex="-1"~')
        ->toContain("\$wire.\$entangle('data.color_token')");

    $green = Blade::render('<x-el.v2.project-look name="Acme" model="data.color_token" value="green" />');
    expect($green)->toMatch('~aria-label="Green" title="Green"\s+aria-checked="true" tabindex="0"~')->toContain('v2-project-icon--lg v2-project-icon--green');

    // A colour no swatch has stays as it is, none checked, the first one reached by Tab.
    $grey = Blade::render('<x-el.v2.project-look name="Acme" model="data.color_token" value="grey" />');
    expect($grey)->not->toContain('aria-checked="true"')->toMatch('~aria-label="Teal" title="Teal"\s+aria-checked="false" tabindex="0"~')
        ->toContain('v2-project-icon--lg v2-project-icon--grey');
});

it('stays in place while the name is typed: what is typed in Search icons is kept, only the initials and the default follow (BW-119)', function () {
    $draw = fn (string $name): string => Blade::render('<x-el.v2.project-look :name="$name" model="data.color_token" icon-model="data.icon" />', ['name' => $name]);
    $root = fn (string $html): string => preg_match('~<div [^>]*wire:key="([^"]+)" data-project-look~', $html, $m) === 1 ? $m[1] : '';
    $carried = fn (string $html): string => preg_match('~<span hidden wire:key="([^"]+)" x-init="([^"]+)"~', $html, $m) === 1 ? $m[1].' '.html_entity_decode($m[2]) : '';
    [$none, $named] = [$draw(''), $draw('Rose Garden')];

    // One key for every name, so the picker (its search, what has the focus) is never drawn again from the start.
    expect($root($none))->not->toBe('')->and($root($named))->toBe($root($none));
    $data = fn (string $html): string => preg_match('~ x-data="([^"]*)"~', $html, $m) === 1 ? $m[1] : '';
    expect($data($none))->toContain('query:')->and($data($named))->toBe($data($none));
    // What Alpine draws is left alone by the server's answer, the search with it.
    expect($named)->toMatch('~<div class="v2-project-icons" wire:ignore[^>]*>.*data-project-icons-search~s')
        ->toMatch('~<div class="v2-project-colours" wire:ignore~')->toMatch('~<span wire:ignore class="[^"]*v2-project-icon--lg~');
    // The name's initials and default colour come in a part with a key of their own.
    expect($carried($named))->not->toBe('')->not->toBe($carried($none))
        ->toContain("initials = 'RG'")->toContain("fallback = '".ProjectLooks::defaultColor('Rose Garden')."'");
    // Initials are written as text, whatever the name starts with.
    expect($carried($draw('<b> "x"')))->not->toContain('<b>')->and($named)->toContain('textContent = this.initials');
});

it('draws the mark as the initials on the colour, indigo as blue until the labels bring their own', function () {
    $html = Blade::render('<x-el.v2.project-icon :project="$p" size="md" />', ['p' => Client::factory()->make(['name' => 'Acme Holdings'])]);

    expect($html)->toContain('class="v2-project-icon v2-project-icon--md v2-project-icon--blue"')
        ->toContain('data-project-color="indigo"')->toContain('aria-hidden="true"')
        ->toContain('<span class="v2-project-icon-letters" dir="auto">AH</span>');

    $amber = Blade::render('<x-el.v2.project-icon :project="$p" />', ['p' => Client::factory()->make(['name' => 'Acme'])]);
    expect($amber)->toContain('v2-project-icon--sm v2-project-icon--amber');
});

it('is on only with the flag and the three-level frame', function (bool $projects, bool $frame, bool $on) {
    $this->actingAs(User::factory()->create());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    projectsV2Flags($projects, $frame);

    expect(ConsoleV2::projectsV2())->toBe($on);
})->with([
    'flag and frame' => [true, true, true],
    'flag, classic console' => [true, false, false],
    'frame, flag off' => [false, true, false],
]);

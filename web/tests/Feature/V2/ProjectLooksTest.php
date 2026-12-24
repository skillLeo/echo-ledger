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
        // A letter with a combining mark stays one letter (a grapheme), in Latin and Urdu.
        ->and(ProjectLooks::initials("e\u{0301}cole Paris"))->toBe("E\u{0301}P")
        ->and(ProjectLooks::initials('اسلام آباد'))->toBe('اآ');
});

it('uses a colour the server keeps once it is one of the eight, else the default', function () {
    $project = Client::factory()->make(['name' => 'Acme']);
    expect(ProjectLooks::color($project))->toBe('amber');

    $project->setAttribute('color_token', 'green');
    expect(ProjectLooks::color($project))->toBe('green');

    $project->setAttribute('color_token', 'chartreuse');
    expect(ProjectLooks::color($project))->toBe('amber');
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

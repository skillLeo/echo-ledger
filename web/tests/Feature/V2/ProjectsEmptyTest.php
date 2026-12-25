<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\Pages\ListClients;
use App\Models\Client;
use App\Services\InterfaceFlags;
use Filament\Actions\Testing\TestAction;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * PROJECTS_REDESIGN.md 0 (owner, 24 Dec), as the apps' empty Projects page: under the new frame, All projects with no
 * project at all says what a project is in three short points and offers one button, Create your first project, to
 * the New project page. Nothing opens by itself, and an empty search, Pinned, Recent or Archived never offer it.
 */

const FIRST_PROJECT_POINTS = ["Keep a client's calls, voice notes and files in one place.", 'Calls can go in by themselves, with a filing rule.',
    'Ask questions about everything in it.'];

beforeEach(function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
});

it('says what a project is and offers Create your first project when there is none', function () {
    $this->signInAsAdmin();

    $page = $this->panelComponent(ListClients::class)
        ->assertSee('No projects yet')
        ->assertSeeInOrder(FIRST_PROJECT_POINTS)
        ->assertActionVisible(TestAction::make('firstProject')->table())
        ->assertSee('Create your first project')
        ->assertDontSee('Start one with New project in the panel.')
        // Nothing to search yet.
        ->assertDontSeeHtml('fi-ta-search-field');

    // One link to the New project page: no dialog opens, now or from the button.
    expect($page->html())->toMatch('~<a [^>]*href="[^"]*/app/clients/create"[^>]*data-first-project~s')
        ->and(substr_count($page->html(), 'role="listitem"'))->toBe(3)
        ->and($page->get('mountedActions'))->toBe([]);
});

it('keeps the short line, without the button, once there is a project or a search, and in Archived', function () {
    $admin = $this->signInAsAdmin();

    $this->panelComponent(ListClients::class)->searchTable('nothing like this')
        ->assertActionHidden(TestAction::make('firstProject')->table())
        ->assertDontSee(FIRST_PROJECT_POINTS[0]);
    $this->panelComponent(ListClients::class)->set('show', 'archived')
        ->assertActionHidden(TestAction::make('firstProject')->table())
        ->assertDontSee(FIRST_PROJECT_POINTS[0]);

    // Only archived projects: not a first project any more.
    Client::factory()->create(['user_id' => $admin->id, 'archived_at' => now()]);
    $this->panelComponent(ListClients::class)
        ->assertSee('Start one with New project in the panel.')
        ->assertSeeHtml('fi-ta-search-field')
        ->assertActionHidden(TestAction::make('firstProject')->table())
        ->assertDontSee(FIRST_PROJECT_POINTS[0]);
});

it('says the points and the button in Urdu too', function () {
    app()->setLocale('ur');

    expect(array_map(fn (string $point): string => __($point), [...FIRST_PROJECT_POINTS, 'Create your first project']))
        ->each->not->toBe('')
        ->and(__('Create your first project'))->toBe('اپنا پہلا پروجیکٹ بنائیں')
        ->and(__(FIRST_PROJECT_POINTS[1]))->toContain('قاعدے');
});

it('wraps the points so no word is left alone on a last line, at 390 in Urdu too', function () {
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));

    expect(preg_match('/\.v2-first-project-point \{[^}]*text-wrap: pretty;/', $css))->toBe(1);
});

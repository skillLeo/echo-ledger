<?php

declare(strict_types=1);

use App\Filament\Pages\StartTrial;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Trials;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * docs/API.md "Free trial and student offer": while the anti-bot check is on, an account made in the apps starts on Free,
 * as the apps cannot show the check. The console's trial page runs it: a new account whose one trial is unclaimed
 * starts it there, and `plan.trial_offer` tells the apps where to send the person.
 */

beforeEach(function () {
    Mail::fake();
    Http::preventStrayRequests();
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999]);
    app(CredentialVault::class)->put('turnstile', 'site_key', '0x4AAAA-site');
    app(CredentialVault::class)->put('turnstile', 'secret_key', '0x4AAAA-secret');
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function trialPageWorkspace(User $user): Workspace
{
    return Workspace::query()->findOrFail($user->fresh()->current_workspace_id);
}

/** @return array<string, mixed>|null */
function trialPageOffer(object $test, User $user): ?array
{
    return $test->withToken(Fx::token(Fx::device($user)))->getJson('/api/me/entitlements')->assertOk()->json('plan.trial_offer');
}

function trialPageStart(): TestAction
{
    return TestAction::make('startTrial')->schemaComponent('trial-actions', schema: 'content');
}

it('offers a new account without its trial the page, and starts the trial there once the check passes', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $user = Fx::user();

    expect(trialPageOffer($this, $user))->toBe(['url' => StartTrial::getUrl(panel: 'app'), 'days' => Trials::days(), 'plan' => 'pro']);

    $this->actingAs($user, 'web');
    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()->assertSee('Start my free trial');
    Livewire::test(StartTrial::class)->set('data.turnstile', 'answer-1')->callAction(trialPageStart())->assertRedirect();

    expect(Trials::endsAt(trialPageWorkspace($user)))->not->toBeNull()
        ->and(AuditEvent::query()->where('event', 'trial_started')->where('user_id', $user->id)->count())->toBe(1)
        ->and(trialPageOffer($this, $user))->toBeNull();
    Http::assertSent(fn ($request) => $request['response'] === 'answer-1');
});

it('starts nothing without a passing check, and asks for it again', function (?string $answer, bool $cloudflareSays) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => $cloudflareSays])]);
    $user = Fx::user();
    $this->actingAs($user, 'web');

    Livewire::test(StartTrial::class)->set('data.turnstile', $answer)->callAction(trialPageStart())
        ->assertNoRedirect()->assertSet('data.turnstile', null)->assertDispatched('turnstile-reset');

    expect(Trials::endsAt(trialPageWorkspace($user)))->toBeNull()->and(trialPageOffer($this, $user))->not->toBeNull();
})->with([
    'no answer' => [null, true],
    'a wrong answer' => ['answer-1', false],
]);

it('offers nothing to an account that cannot start the trial', function (Closure $setUp) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $user = Fx::user();
    $setUp($user);

    expect(trialPageOffer($this, $user))->toBeNull();

    $this->actingAs($user, 'web');
    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()->assertDontSee('Start my free trial');
    Livewire::test(StartTrial::class)->assertActionDoesNotExist(trialPageStart());
})->with([
    'its address had a trial' => [fn (User $user) => app(Trials::class)->remember($user)],
    'made more than the trial\'s days ago' => [fn (User $user) => $user->forceFill(['created_at' => now()->subDays(Trials::days() + 1)])->save()],
    'its workspace already had one' => [fn (User $user) => trialPageWorkspace($user)->forceFill(['trial_started_at' => now()->subDay(), 'trial_ends_at' => now()->addDays(6)])->save()],
    'on a plan that costs money' => [fn (User $user) => trialPageWorkspace($user)->forceFill(['plan_id' => Plan::query()->where('key', 'pro')->value('id')])->save()],
    'the trial is off' => [fn () => app(SettingsRepository::class)->set(Trials::SETTING, false)],
]);

it('keeps the trial to the person\'s own workspace while they work in a team', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $owner = Fx::user();
    $team = trialPageWorkspace($owner);
    $user = Fx::user();
    $own = trialPageWorkspace($user);
    app(Workspaces::class)->addMember($team, $user);
    app(Workspaces::class)->switchTo($user, $team);

    $this->actingAs($user->fresh(), 'web');
    Livewire::test(StartTrial::class)->set('data.turnstile', 'answer-1')->callAction(trialPageStart());

    expect(Trials::endsAt($own->fresh()))->not->toBeNull()->and(Trials::endsAt($team->fresh()))->toBeNull();
});

it('says the trial is on, with its days left, once it runs, also while the person works in a team', function () {
    $user = Fx::user();
    trialPageWorkspace($user)->forceFill(['trial_started_at' => now(), 'trial_ends_at' => now()->addDays(7)->subMinute()])->save();
    $this->actingAs($user, 'web');

    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()
        ->assertSee('7 days left in your free Pro trial')->assertDontSee('cannot start a free trial')->assertDontSee('Start my free trial');

    $team = trialPageWorkspace(Fx::user());
    app(Workspaces::class)->addMember($team, $user);
    app(Workspaces::class)->switchTo($user, $team);
    $this->actingAs($user->fresh(), 'web');
    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()->assertSee('7 days left in your free Pro trial');
});

it('still says no trial can start when the person never had one and cannot', function () {
    $user = Fx::user();
    app(Trials::class)->remember($user);
    $this->actingAs($user, 'web');

    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()
        ->assertSee('This account cannot start a free trial.')->assertDontSee('left in your free Pro trial');
});

it('heads the page to fit: the offer, the trial that runs, or neither, also in Urdu', function () {
    $user = Fx::user();
    $this->actingAs($user, 'web');
    expect(Livewire::test(StartTrial::class)->instance()->getTitle())->toBe('Start your free trial');

    trialPageWorkspace($user)->forceFill(['trial_started_at' => now(), 'trial_ends_at' => now()->addDays(7)->subMinute()])->save();
    expect(Livewire::test(StartTrial::class)->instance()->getTitle())->toBe('Your free trial');
    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()->assertDontSee('Start your free trial');

    app()->setLocale('ur');
    expect(Livewire::test(StartTrial::class)->instance()->getTitle())->toBe('آپ کی مفت آزمائش');
    app()->setLocale('en');

    $other = Fx::user();
    app(Trials::class)->remember($other);
    $this->actingAs($other, 'web');
    expect(Livewire::test(StartTrial::class)->instance()->getTitle())->toBe('Free trial');
    $this->get(StartTrial::getUrl(panel: 'app'))->assertOk()->assertDontSee('Start your free trial');
});

<?php

declare(strict_types=1);

use App\Filament\Support\UpgradeFlow;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Free's line where a price would be (Settings › Plan, the plans below yours on Upgrade) reads the plan's own row in
 * Admin › Plans: its transcription minutes when EchoLedger makes Free's transcripts (the launch's 120), else the
 * person's own Groq key, as the plan was before.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->person = Fx::user(['name' => 'Nida Shah']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
});

/** Settings › Plan as [$user] in [$language]. */
function freeLinePage(object $test, User $user, string $language): string
{
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();

    return (string) $test->actingAs($user->fresh(), 'web')->get('/app/settings/plan')->assertOk()->getContent();
}

it('says Free\'s transcription minutes when EchoLedger makes its transcripts, in English and Urdu', function () {
    Plan::free()->forceFill(['monthly_minutes' => 120, 'features' => [...(array) Plan::free()->features, 'platform_transcription' => true]])->save();

    expect(UpgradeFlow::freeLine(Plan::free()->fresh()))->toBe('120 transcription minutes a month, free.')
        ->and(freeLinePage($this, $this->person, 'en'))->toContain('120 transcription minutes a month, free.')->not->toContain('Transcripts use your own free Groq key.')
        ->and(freeLinePage($this, $this->person, 'ur'))->toContain('ٹرانسکرپشن منٹ ہر مہینے، مفت۔')->not->toContain('Groq کلید سے بنتے ہیں');
});

it('keeps the own-key line while Free has no minutes on EchoLedger', function () {
    Plan::free()->forceFill(['monthly_minutes' => 0, 'features' => [...(array) Plan::free()->features, 'platform_transcription' => false]])->save();
    expect(UpgradeFlow::freeLine(Plan::free()->fresh()))->toBe('Transcripts use your own free Groq key.')
        ->and(freeLinePage($this, $this->person, 'en'))->toContain('Transcripts use your own free Groq key.');

    // Minutes without EchoLedger's transcription are still the person's own key.
    Plan::free()->forceFill(['monthly_minutes' => 120])->save();
    expect(UpgradeFlow::freeLine(Plan::free()->fresh()))->toBe('Transcripts use your own free Groq key.');
});

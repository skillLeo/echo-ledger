<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\TranscriptionKeys;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Get the apps, the page a new account lands on (BW-03): the "add your Groq key" step only where the plan transcribes
 * with the person's own key and none is saved yet, linked to the page where it is added. At launch Free has
 * EchoLedger's minutes, so a new customer is not sent looking for a page they cannot open.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Nida Shah']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
});

/** Free with or without EchoLedger's transcription. */
function keyStepFree(bool $platform): void
{
    Plan::free()->forceFill(['monthly_minutes' => $platform ? 120 : 0, 'features' => [...(array) Plan::free()->features, 'platform_transcription' => $platform]])->save();
}

function keyStepPage(object $test, User $user): string
{
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($user->fresh(), 'web')->get('/app/get-the-apps')->assertOk()->getContent();
}

it('asks for no key on a plan that transcribes on EchoLedger, as Free does at launch', function () {
    keyStepFree(true);

    expect(keyStepPage($this, $this->person))->not->toContain('Groq key');
});

it('asks for the key where the plan needs one, with a link to the page where it is added, until it is saved', function () {
    keyStepFree(false);
    $html = keyStepPage($this, $this->person);
    $url = EditProfile::settingsUrl('transcription-key');

    expect($html)->toContain('href="'.e($url).'"')
        ->toContain(e("This plan transcribes with your own Groq key. Add it in Settings › Transcription key."))
        ->not->toContain('Account → Transcription key');
    $this->get($url)->assertOk();

    $this->person->forceFill(['transcription_key_provider' => TranscriptionKeys::PROVIDER, 'transcription_key_last4' => 'abcd'])->save();
    expect(keyStepPage($this, $this->person))->not->toContain('This plan transcribes with your own Groq key.');
});

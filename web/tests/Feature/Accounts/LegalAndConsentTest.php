<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\RecordingConsentNotice;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Support\RecordingConsent;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

beforeEach(fn () => Filament::setCurrentPanel('app'));

it('serves the final Terms and Privacy Policy, phone-sized, without signing in', function (string $url, string $heading) {
    $page = $this->get($url)->assertOk()->assertSee($heading)->assertDontSee('Draft — for review')
        ->assertSee('width=device-width', false)->getContent();

    expect($page)->toContain(route('legal.terms'))->toContain(route('legal.privacy'))->toContain(route('account.delete'));
})->with([
    'terms' => ['/terms', 'Terms of Service'],
    'privacy' => ['/privacy', 'Privacy Policy'],
]);

it('lists every processor of recordings and what each receives', function () {
    $page = (string) $this->get('/privacy')->getContent();

    foreach (['AssemblyAI', 'Groq', 'Anthropic', 'Google Gemini', 'ElevenLabs', 'Soniox', 'Microsoft Azure Speech', 'hosting provider'] as $processor) {
        expect($page)->toContain($processor);
    }
    expect($page)->toContain('What it receives')->toContain(RecordingConsent::TEXT);
});

it('names every other service that gets data, says what screen help sends, and claims no certificate pinning', function () {
    $page = (string) $this->get('/privacy')->getContent();

    foreach (['Cloudflare R2 (backup storage)', 'Sentry (EU)', 'Have I Been Pwned', '<h2>Screen help</h2>', '<h2>Connecting Claude or ChatGPT</h2>'] as $part) {
        expect($page)->toContain($part);
    }
    expect($page)->toContain('only when you press Look at screen, its shortcut or Help me now')
        ->toContain('Anthropic does not use it to train its models.')
        ->toContain('Soniox does not store live audio or the words it hears')
        ->toContain('kept 90 days after that with your name, email and internet address removed')
        ->toContain('under your own Groq key')
        ->not->toContain('certificate pinning');
});

it('names every engine that can get live audio in the Live audio paragraph', function () {
    $page = (string) $this->get('/privacy')->getContent();
    preg_match('#<p><strong>Live audio\.</strong>(.*?)</p>#s', $page, $live);

    expect($live[1] ?? '')->toContain('AssemblyAI')->toContain('Soniox')->toContain('Microsoft Azure Speech')->not->toContain('ElevenLabs');
});

it('ties the own Groq key to a plan without included transcription, not to Free, which includes minutes', function () {
    $page = (string) $this->get('/privacy')->getContent();

    expect($page)->toContain('<strong>On a plan without included transcription</strong> your recordings are transcribed by Groq under your own Groq key')
        ->toContain('(on a plan without included transcription, under your own Groq key)')
        ->not->toContain('On the Free plan')
        ->not->toContain('on the Free plan');
});

it('names a storage company only when the files are in a bucket', function () {
    expect((string) $this->get('/privacy')->getContent())->not->toContain('storage company');

    config(['filesystems.disks.recordings.driver' => 's3-compatible']);

    expect((string) $this->get('/privacy')->getContent())->toContain('The storage company we use')->toContain('never a key that opens them');
});

it('says what the server does since v1.5: content is private to its maker, in a team workspace too', function () {
    $privacy = (string) $this->get('/privacy')->getContent();
    $terms = (string) $this->get('/terms')->getContent();

    expect($privacy)->toContain('in a team workspace too: nobody else in the workspace sees them, its owners and admins included')
        ->toContain('never what they recorded')->not->toContain('each member sees the recordings')
        ->and($terms)->toContain('also inside a team workspace')->not->toContain('Those in a team workspace are shared with all its members');
});

it('throttles the legal pages with the rest of the public site (429)', function () {
    foreach (range(1, 60) as $_) {
        $this->get('/terms');
    }
    $this->get('/privacy')->assertStatus(429);
});

it('links the legal pages from the sign-in page and under every console page', function () {
    expect($this->get('/app/login')->getContent())->toContain(route('legal.terms'))->toContain(route('legal.privacy'));
    app(SettingsRepository::class)->set('signup.mode', 'anyone');
    expect($this->get('/app/register')->assertOk()->getContent())->toContain(route('legal.terms'))->toContain(route('legal.privacy'));

    $this->actingAs(Fx::user(), 'web');
    expect($this->get('/app')->assertOk()->getContent())->toContain(route('legal.terms'))->toContain(route('legal.privacy'));
});

it('shows a new account the recording-consent notice once, then keeps it in the profile', function () {
    $user = User::factory()->newAccount()->create();
    $this->actingAs($user, 'web');

    $this->get('/app')->assertRedirect(RecordingConsentNotice::getUrl());
    $this->get('/app/sessions')->assertRedirect(RecordingConsentNotice::getUrl());
    $this->get(RecordingConsentNotice::getUrl())->assertOk()->assertSee(RecordingConsent::TEXT)->assertSee(RecordingConsent::CONFIRM);

    Livewire::test(RecordingConsentNotice::class)->callAction(TestAction::make('understood')->schemaComponent('consent-actions', schema: 'content'))->assertRedirect();
    expect($user->fresh()->consent_seen_at)->not->toBeNull();

    $this->actingAs($user->fresh(), 'web');
    $this->get('/app')->assertOk();
    $this->get('/app/settings/privacy')->assertOk()->assertSee('Recording consent')->assertSee('Acknowledged on');
});

it('opens the page that was asked for once the notice is understood, with its query', function () {
    $user = User::factory()->newAccount()->create();
    $this->actingAs($user, 'web');

    $this->get('/app/trial?from=phone')->assertRedirect(RecordingConsentNotice::getUrl());
    Livewire::test(RecordingConsentNotice::class)->callAction(TestAction::make('understood')->schemaComponent('consent-actions', schema: 'content'))
        ->assertRedirect(url('/app/trial?from=phone'));

    $this->actingAs($user->fresh(), 'web');
    $this->get('/app/trial')->assertOk();
});

it('opens the dashboard after the notice when it was opened on its own', function () {
    $user = User::factory()->newAccount()->create();
    $this->actingAs($user, 'web');

    $this->get(RecordingConsentNotice::getUrl())->assertOk();
    Livewire::test(RecordingConsentNotice::class)->callAction(TestAction::make('understood')->schemaComponent('consent-actions', schema: 'content'))
        ->assertRedirect(Dashboard::getUrl());
});

it('shows the notice, its button and its links in Urdu to an account that reads Urdu', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $user = User::factory()->newAccount()->create(['console_preferences' => ['shell' => ['app_language' => 'ur']]]);
    $this->actingAs($user, 'web');

    $html = (string) $this->get(RecordingConsentNotice::getUrl())->assertOk()->getContent();
    expect($html)->toContain('ریکارڈ کرنے سے پہلے')
        ->toContain(e(__(RecordingConsent::TEXT, [], 'ur')))->toContain('ریکارڈنگ کی اطلاع')->toContain('ریکارڈ کرنے کا حق')
        ->toContain('مجھے سمجھ آ گئی، جہاں ضروری ہو وہاں اجازت لی جائے گی')->toContain('سروس کی شرائط')->toContain('پرائیویسی پالیسی')
        ->not->toContain(RecordingConsent::TEXT)->not->toContain(RecordingConsent::CONFIRM)->not->toContain('Terms of Service');

    // The same words in the profile, where the notice stays.
    app()->setLocale('ur');
    $modal = Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->mountAction('consent');
    $modal->assertMountedActionModalSee([__(RecordingConsent::TEXT, [], 'ur'), 'ریکارڈنگ کی اطلاع', 'مجھے سمجھ آ گئی'])->assertMountedActionModalDontSee(RecordingConsent::TEXT);
});

it('lets the day consent was given wrap under its words on a narrow screen, rather than end in an ellipsis', function () {
    $this->actingAs(Fx::user(), 'web');

    $html = (string) $this->get('/app/settings/privacy')->assertOk()->getContent();
    expect($html)->toMatch('/<button[^>]*id="setting-privacy\.consent"[^>]*class="el-set-row wraps-value"/');
    $css = (string) file_get_contents(resource_path('css/filament/admin/settings.css'));
    expect($css)->toMatch('/\.el-set-row\.wraps-value \.el-set-value \{[^}]*white-space: normal;/');
});

it('never shows the notice to accounts that existed before it', function () {
    $this->actingAs(Fx::user(), 'web');

    $this->get('/app')->assertOk();
});

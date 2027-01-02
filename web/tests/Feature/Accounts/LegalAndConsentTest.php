<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\RecordingConsentNotice;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\SonioxFallback;
use App\Support\CallSoundOnSite;
use App\Support\RecordingConsent;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\TestCase;

beforeEach(fn () => Filament::setCurrentPanel('app'));

it('serves the final Terms and Privacy Policy, phone-sized, without signing in', function (string $url, string $heading) {
    $page = $this->get($url)->assertOk()->assertSee($heading)->assertDontSee('Draft — for review')
        ->assertSee('width=device-width', false)->getContent();

    expect($page)->toContain(route('legal.terms'))->toContain(route('legal.privacy'))->toContain(route('account.delete'));
})->with([
    'terms' => ['/terms', 'Terms of Service'],
    'privacy' => ['/privacy', 'Privacy Policy'],
]);

it('is for people of 18 and over, in the Terms and in the Privacy Policy', function (string $url, string $sentence) {
    $page = (string) preg_replace('/\s+/', ' ', (string) $this->get($url)->assertOk()->assertSee('Last changed December 28, 2026')->getContent());

    expect($page)->toContain($sentence)
        ->not->toContain('13 years')->not->toContain('under 18')->not->toContain('guardian')->not->toContain('parent');
})->with([
    'terms' => ['/terms', 'You must be 18 or older to use EchoLedger.'],
    'privacy' => ['/privacy', 'EchoLedger is not for children. You must be 18 or older to use it.'],
]);

it('says what is true of a recording on a computer, on both public pages, and promises no encryption there', function (string $url, string $before) {
    $page = html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags((string) $this->get($url)->assertOk()->getContent())), ENT_QUOTES);

    expect($page)->toContain($before.'a recording waits as a normal file in your own user folder until it has been uploaded. Then it is deleted there. A copy of a recording you play can stay there until you sign out.')
        ->not->toContain('at every step');
})->with([
    'privacy' => ['/privacy', 'On your computer: '],
    'security' => ['/security', 'On your computer, '],
]);

it('lists every processor of recordings and what each receives', function () {
    $page = (string) $this->get('/privacy')->getContent();

    foreach (['AssemblyAI', 'Groq', 'Anthropic', 'ElevenLabs', 'Soniox', 'Microsoft Azure Speech', 'hosting provider'] as $processor) {
        expect($page)->toContain($processor);
    }
    expect($page)->toContain('What it receives')->toContain(RecordingConsent::TEXT);
});

it('names every other service that gets data, says what screen help sends, and claims no certificate pinning', function () {
    $page = (string) $this->get('/privacy')->getContent();

    // No sound goes to Google since 28 December 2026: the page names it again before it comes back.
    expect($page)->not->toContain('Gemini');
    foreach (['Cloudflare R2 (backup storage)', 'Sentry (EU)', 'Have I Been Pwned', '<h2>Screen help</h2>', '<h2>Connecting Claude or ChatGPT</h2>'] as $part) {
        expect($page)->toContain($part);
    }
    expect($page)->toContain('Anthropic does not use it to train its models.')
        ->toContain('Soniox does not store live audio or the words it hears')
        ->toContain('kept 90 days after that with your name, email and internet address removed')
        ->toContain('under your own Groq key')
        ->not->toContain('certificate pinning');
});

it('says what screen help sends from a computer and from Android, what is kept of a picture and for how long', function () {
    $page = (string) preg_replace('/\s+/', ' ', (string) $this->get('/privacy')->getContent());
    preg_match('#<h2>Screen help</h2>(.*?)<h2>#s', $page, $help);

    expect($help[1] ?? '')
        ->toContain('one picture: on a computer, of one window, the one named on the card (never an app you keep out of screen shares); on Android, of your whole screen.')
        ->toContain('only when you press Look at screen (or its shortcut), Look closer or Help me now. The buttons that change an answer, such as Go deeper, send the same picture once more.')
        ->toContain('The picture is saved only if you press Keep: on a computer with your recording, on Android in the phone\'s Screenshots folder.')
        ->toContain('Our server has it in memory only while the answer is written, and the app for 5 minutes after you send it.')
        ->toContain('Anthropic deletes it within 30 days, or keeps it for up to 2 years if its safety system finds a break of its rules.')
        ->toContain('On a computer, the app never sends a test or exam page that it recognises')
        ->toContain('On Android the app cannot check the picture, so it asks you before it sends the first one of each call, and again when your OK is more than 10 minutes old.')
        ->not->toContain('nothing. The picture')->not->toContain('one picture of the one window');
    // The list of companies says the same.
    expect($page)->toContain('for screen help, the one picture you send and what goes with it')->not->toContain('the one picture of a window you send');
});

/** The page's words in one line, without the list's and the table's tags. */
function privacyWords(): string
{
    return (string) preg_replace('/\s+/', ' ', (string) test()->get('/privacy')->assertOk()->getContent());
}

it('says what teammates keep of somebody whose account is erased, as the Delete page does', function () {
    // Not of every recording they sent: one that nobody saved goes with the account.
    $sent = 'A recording you sent that a teammate saved stays with that teammate.';
    $written = "A message you wrote on a teammate's request link stays with that teammate.";
    $read = fn (string $url): string => html_entity_decode((string) preg_replace('/\s+/', ' ', (string) $this->get($url)->assertOk()->getContent()), ENT_QUOTES);
    $urdu = (array) json_decode((string) file_get_contents(lang_path('ur.json')), true);

    // The policy is in English for everybody: nobody reads it half in Urdu.
    expect($read('/privacy'))->toContain("7 days later it is erased with everything only it owns. {$sent} {$written} Security records of what happened in your account")
        ->and($read('/privacy?lang=ur'))->toContain($sent)->toContain($written)
        ->and($urdu[$written] ?? '')->toContain('ساتھی کے پاس رہتا ہے')
        // The Delete page, in both languages.
        ->and($read('/account/delete?lang=en'))->toContain("and your devices. {$sent}")
        ->and($read('/account/delete?lang=ur'))->toContain($urdu[$sent] ?? 'not in Urdu');
});

it('says nothing of a call\'s sound on our own server while no call sends it there', function () {
    $this->travelTo('2027-01-15 09:00:00');
    app(SettingsRepository::class)->set('assemblyai.region', 'eu');
    // A switch that was on and is off again is off.
    foreach ([[], CallSoundOnSite::SWITCHES] as $off) {
        foreach ($off as $flag) {
            app(InterfaceFlags::class)->set($flag, false, 0, [], [], 'off');
        }
        expect(privacyWords())->not->toContain('Calls that are checked')->not->toContain('the call window checks a call')
            ->toContain('the call\'s text, and a screen help picture, on their way to the engines above')
            ->toContain('or the live audio while captions, dictation or '.oldNameNow('Live Assist').' run; the vocabulary you added.')
            ->toContain('Last changed December 28, 2026');
    }
});

it('says that a checked call goes to our own server and to AssemblyAI, from the moment a call can send its sound for anybody', function (string $flag, array $given) {
    $this->travelTo('2027-01-15 09:00:00');
    app(SettingsRepository::class)->set('assemblyai.region', 'eu');
    app(InterfaceFlags::class)->set($flag, ...$given);
    $page = privacyWords();
    $assist = oldNameNow('Live Assist');

    expect($page)->toContain('<strong>Calls that are checked.</strong> While the call window checks a call, your app also sends the sound of the call to our own server in India, rented from Hostinger. The server never saves the sound. It has the last 90 seconds of each side in its memory, and each piece is gone after 90 seconds at the latest, also when the connection is lost. Every line of the call, what you say and what the other people say, goes from there to AssemblyAI, which hears it a second time on servers in Europe. When you ask to hear an older line again, your app sends that one line once more.</p>')
        // The two rows of the list of companies.
        ->toContain("or the live audio while captions, dictation or {$assist} run; while the call window checks a call, every line of it, in short pieces, with the names of the call; the vocabulary you added.")
        ->toContain('the call\'s text, a screen help picture and, while the call window checks a call, the sound of the call, on their way to the engines above and their suggestions on the way back. It saves none of it: a picture stays in its memory for that one answer, the sound for at most 90 seconds, the text until the call is over.')
        ->not->toContain('It keeps none of it')
        // The page changed on that day.
        ->toContain('Last changed January 15, 2027');
})->with(['md_ear2', 'md_ear2_me', 'gt_doubt'])->with([
    'everyone' => [[true, 0, [], [], 'everyone']],
    'one person of the list' => [[false, 0, [], [7], 'off']],
    'one workspace of the list' => [[false, 0, [7], [], 'off']],
    'a part of the accounts' => [[false, 5, [], [], 'off']],
]);

it('knows every switch with which a call sends its sound', function () {
    // The rights that need a company that hears; all the others need a model and get text.
    $hears = array_filter((array) config('madad.MA-04d.rights'), fn (array $needs): bool => in_array('engine', $needs['kinds'], true));

    expect(array_values(array_diff(array_column($hears, 'flag'), CallSoundOnSite::SWITCHES)))->toBe([]);
});

it('shows the day on which its words really changed: the first person, never the second one, and the day it was off again', function () {
    foreach ([
        ['2027-01-15', 'md_ear2', [7], 'January 15, 2027'],
        ['2027-02-20', 'md_ear2', [7, 8], 'January 15, 2027'],
        ['2027-02-21', 'md_ear2_me', [7], 'January 15, 2027'],
        ['2027-03-01', 'md_ear2', [], 'January 15, 2027'],
        ['2027-03-10', 'md_ear2_me', [], 'March 10, 2027'],
        ['2027-03-11', 'md_check', [7], 'March 10, 2027'],
    ] as [$day, $flag, $people, $shown]) {
        $this->travelTo("{$day} 09:00:00");
        app(InterfaceFlags::class)->set($flag, false, 0, [], $people, 'off');
        $this->travelTo('2027-05-01 09:00:00');
        expect(privacyWords())->toContain("Last changed {$shown}");
    }
});

it('says Europe of a checked call only while its sound goes there', function () {
    app(SettingsRepository::class)->set('assemblyai.region', 'us');
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_EAR2_ME, true, 0, [], [], 'everyone');

    expect(privacyWords())->toContain('goes from there to AssemblyAI, which hears it a second time. When you ask')->not->toContain('a second time on servers in Europe');
});

it('never says that AssemblyAI does not keep the sound, and of learning only what is true since 28 December 2026', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_EAR2_ME, true, 0, [], [], 'everyone');

    // The value of the code, not of a setting: it changes only with a release. Learning is off for new sound only, never for the past.
    expect(config('madad.MX-74.assemblyai_learning_off'))->toBeFalse()
        ->and(privacyWords())->not->toContain('AssemblyAI does not keep')->toContain('AssemblyAI handles live audio under its own');

    config(['madad.MX-74.assemblyai_learning_off' => true]);
    expect(privacyWords())->toContain('Since 28 December 2026, AssemblyAI may not use new sound from us to train its models. When you ask to hear an older line again')
        ->not->toContain('AssemblyAI does not keep')->not->toContain('learn from it');
});

it('names every engine that can get live audio in the Live audio paragraph, and none that cannot', function () {
    $page = (string) $this->get('/privacy')->getContent();
    preg_match('#<p><strong>Live audio\.</strong>(.*?)</p>#s', $page, $live);

    expect($live[1] ?? '')->toContain('AssemblyAI')->toContain('Soniox')->toContain('Microsoft Azure Speech')
        // Nothing live goes there (LiveNeverOnElevenLabsTest): the page does not say that it can.
        ->not->toContain('ElevenLabs')
        ->and(strip_tags($live[1] ?? ''))->toContain('Since 28 December 2026, AssemblyAI may not use new sound from us to train its models.');
});

/** The policy itself, from its heading to its last line: what stands around it (styles, scripts, tokens) is not its text. */
function privacyText(TestCase $test): string
{
    $text = Str::between((string) $test->get('/privacy')->assertOk()->getContent(), '<div class="legal">', '<p class="muted">See also the');
    expect($text)->toStartWith("\n")->toContain('<h1>Privacy Policy</h1>')->toContain('When this policy changes, the date above changes')->not->toContain('</html>');

    return $text;
}

it('names Soniox first for live captions in a language from the moment its switch is on for anybody, and not before', function (array $on, ?string $sentence, ?string $row) {
    $before = privacyText($this);
    expect($before)->not->toContain('Soniox first')->not->toContain('servers in the United States');

    app(SettingsRepository::class)->setMany($on);
    $page = privacyText($this);
    if ($sentence === null) {
        expect($page)->toBe($before);

        return;
    }
    preg_match('#<p><strong>Live audio\.</strong>(.*?)</p>#s', $page, $live);
    // Nothing else on the page is another one.
    expect($live[1])->toContain("with a key that works for a few minutes. {$sentence} Soniox hears them on servers in the United States. When we choose another engine")
        ->and(str_replace([" {$sentence} Soniox hears them on servers in the United States.", $row], '', $page))->toBe($before)
        ->and($page)->toContain("run, when AssemblyAI is busy{$row}; for Live Translate");
})->with([
    'nothing stored' => [[], null, null],
    'both off' => [[ChangeSwitch::LIVE_ARABIC => 'off', ChangeSwitch::LIVE_URDU => 'off'], null, null],
    'a value that counts as off' => [[ChangeSwitch::LIVE_ARABIC => 'yes'], null, null],
    'Arabic, our test account' => [[ChangeSwitch::LIVE_ARABIC => 'test'],
        'When you choose Arabic as the spoken language, live captions can go to Soniox first, because it hears Arabic better, and to AssemblyAI when Soniox is busy or down.', ', and first for captions in Arabic'],
    'Arabic, everyone' => [[ChangeSwitch::LIVE_ARABIC => 'everyone'],
        'When you choose Arabic as the spoken language, live captions can go to Soniox first, because it hears Arabic better, and to AssemblyAI when Soniox is busy or down.', ', and first for captions in Arabic'],
    'Urdu' => [[ChangeSwitch::LIVE_URDU => 'everyone', ChangeSwitch::LIVE_ARABIC => 'off'],
        'When you choose Urdu as the spoken language, live captions can go to Soniox first, because it hears Urdu better, and to AssemblyAI when Soniox is busy or down.', ', and first for captions in Urdu'],
    'both' => [[ChangeSwitch::LIVE_URDU => 'test', ChangeSwitch::LIVE_ARABIC => 'everyone'],
        'When you choose Urdu or Arabic as the spoken language, live captions can go to Soniox first, because it hears them better, and to AssemblyAI when Soniox is busy or down.', ', and first for captions in Urdu or Arabic'],
]);

it('says United States only while the apps are sent to the address of Soniox that stands there', function () {
    // soniox.com/docs/stt/data-residency: Europe is stt-rt.eu.soniox.com, Japan .jp., India .in. Another address here needs another sentence.
    expect(parse_url(SonioxFallback::WS_URL, PHP_URL_HOST))->toBe('stt-rt.soniox.com');
});

it('ties the own Groq key to a plan without included transcription, not to Free, which includes minutes', function () {
    $page = (string) $this->get('/privacy')->getContent();

    expect($page)->toContain('<strong>On a plan without included transcription</strong> your recordings are transcribed by Groq under your own Groq key')
        ->toContain('(on a plan without included transcription, under your own Groq key)')
        ->not->toContain('On the Free plan')
        ->not->toContain('on the Free plan');
});

it('names Freemius for card payments, and Hostinger for the server that carries live help', function () {
    $page = preg_replace('/\s+/', ' ', (string) $this->get('/privacy')->getContent());

    expect($page)->toContain('<tr><td>Freemius (card payments, when offered)</td><td>Your email, the plan, and the card and billing details you enter on its checkout.</td><td>It takes card payments as the seller.</td></tr>')
        ->toContain('server: a virtual server we rent from Hostinger</td>')->not->toContain('a rented virtual server');
});

it('says how long recordings stay: as long as the plan keeps them, then 7 days in Trash', function () {
    expect((string) $this->get('/privacy')->getContent())
        ->toContain('<li>Recordings: for as long as your plan keeps them (shown on <a href="'.route('site.pricing').'">Pricing</a>), unless you keep them forever or delete them sooner. Deleted ones wait 7 days in Trash, then they are erased.')
        ->not->toContain('undo bin')->not->toContain("the server's retention period ends");
});

it('says how long the companies keep a recording, one approved line each', function () {
    $page = (string) $this->get('/privacy')->getContent();
    preg_match('#<h3 id="how-long-companies">How long these companies keep it</h3>\s*<ul>(.*?)</ul>#s', $page, $list);
    $lines = array_map(fn (string $line): string => trim(strip_tags($line)), array_filter(explode('</li>', $list[1] ?? ''), fn (string $line): bool => trim($line) !== ''));

    // Exactly these: a line more or less is a change of the policy.
    expect(array_values($lines))->toBe([
        'Groq normally keeps nothing. To find a fault or look into misuse, it can keep a request for up to 30 days. It does not train on it.',
        'Soniox keeps no live sound and no live text. We delete its copy of a recording as soon as the transcript is back. It never trains on it.',
        'Microsoft Azure Speech keeps nothing after it has sent the transcript.',
        'Anthropic (Claude) keeps the text and pictures we send for up to 30 days, and up to 2 years if its safety system finds a break of its rules. We cannot delete them earlier. It does not train on them.',
    ])->and(strpos($page, 'id="how-long-companies"'))->toBeGreaterThan((int) strpos($page, '<h2>Who processes recordings</h2>'))
        ->toBeLessThan((int) strpos($page, '<h2>Screen help</h2>'));
});

it('names the cookie that recognises a browser you have signed in from', function () {
    expect((string) $this->get('/privacy')->getContent())
        ->toContain('the currency you chose on the website, and one that recognises browsers you have signed in from, so we can warn you of a sign-in from a new one.');
});

it('calls the menu Settings, as the app does, on the Terms, the Privacy Policy and Delete account', function () {
    $terms = (string) $this->get('/terms')->getContent();
    $privacy = (string) $this->get('/privacy')->getContent();
    $delete = (string) $this->get('/account/delete')->getContent();

    foreach ([$terms, $privacy, $delete] as $page) {
        expect($page)->not->toContain('Account →');
    }
    expect($terms)->toContain('Settings → Devices')->toContain('Settings → Privacy & data')
        ->and($privacy)->toContain('Settings → Devices')->toContain('Settings → Privacy & data → Export my data')->toContain('Settings → Privacy & data → Support access')
        ->and($delete)->toContain('use Settings → Privacy & data → Export my data in the console.');
});

it('says in the Terms that a team sees the minutes and what they cost, never the recording', function () {
    expect((string) $this->get('/terms')->getContent())
        ->toContain('its owners and admins see how many minutes you used and what they cost, never what you recorded.');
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
    config(['echoledger.site_requests_per_minute' => 3]);
    foreach (range(1, 3) as $_) {
        $this->get('/terms')->assertOk();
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

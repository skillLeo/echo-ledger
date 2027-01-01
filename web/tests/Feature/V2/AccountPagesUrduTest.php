<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Http\Middleware\VisitorLanguage;
use App\Mail\EmailChangedMail;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\DeviceSignIn;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\InviteLinks;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Accounts/Support/account_helpers.php';

/*
 * BW-118: the pages a person can meet before the console, joining a team, accepting an invitation, deleting the account,
 * what Google sign-in answers, signing in a device and putting the old address back, are in the reader's language: a visitor's (their browser's, or the one they picked),
 * a signed-in person's own. In English they say what they said before.
 */

beforeEach(function () {
    // As a request to these pages starts: outside the console's panel, in English.
    Filament::setCurrentPanel(null);
    app()->setLocale('en');
    Mail::fake();
});

/** Someone who reads the console in [$language]. */
function accountPagesReader(string $language, array $with = []): User
{
    $user = Fx::user($with);
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();

    return $user;
}

/** The page's own words (its header and footer are the site's), without the marks round Latin words. */
function accountPageWords(TestResponse $page): string
{
    preg_match('~<main[^>]*>(.*)</main>~s', (string) $page->getContent(), $main);
    $text = (string) preg_replace('~<(style|script)\b.*?</\1>~s', ' ', $main[1] ?? '');
    $text = str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode(strip_tags($text), ENT_QUOTES));

    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** In Urdu: right to left, and nothing left in English but names, addresses and the product's name. */
function expectAllUrdu(TestResponse $page): string
{
    expect((string) $page->getContent())->toMatch('~<html lang="ur"[^>]* dir="rtl"~');
    preg_match('~<title>(.*?)</title>~s', (string) $page->getContent(), $title);
    $words = accountPageWords($page);
    foreach ([$words, str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($title[1] ?? '', ENT_QUOTES))] as $text) {
        $left = (string) preg_replace('/\S+@\S+|https?:\S+|EchoLedger|Omar Owner|Acme|Google|Windows/u', '', $text);
        expect($text)->toMatch('/\p{Arabic}/u')->and(preg_match_all('/[A-Za-z]{2,}/', $left, $english))->toBe(0, implode(' ', $english[0]));
    }

    return $words;
}

/** Omar's team Acme. @return array{0: User, 1: Workspace} */
function accountPagesTeam(): array
{
    $owner = Fx::user(['name' => 'Omar Owner']);
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $team->forceFill(['name' => 'Acme'])->save();

    return [$owner, $team];
}

/** What the app on a Windows computer named [$name] opens in the browser. @return array<string, string> */
function accountPagesDevice(string $name): array
{
    return ['code_challenge' => str_repeat('A', 43), 'code_challenge_method' => 'S256', 'state' => 's', 'redirect_uri' => DeviceSignIn::REDIRECT_URI, 'name' => $name, 'platform' => 'windows'];
}

/** The link that the old address gets when [$user]'s address changes. */
function accountPagesRestoreLink(User $user, string $new): string
{
    $old = $user->email;
    $user->forceFill(['email' => $new])->save();
    app(EmailChange::class)->tellOldAddress($user, $old);

    return (string) Mail::queued(EmailChangedMail::class)->last()->restoreUrl;
}

it('invites to a team in Urdu: a visitor whose browser asks for it, someone signed in, and a member', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    [$owner, $team] = accountPagesTeam();
    $url = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, null)['url'];

    expect(expectAllUrdu($this->get($url, ['Accept-Language' => 'ur'])->assertOk()))
        ->toContain('Omar Owner نے آپ کو Acme میں بطور ممبر مدعو کیا ہے۔')->toContain('اپنا اکاؤنٹ بنائیں')->toContain('میرا اکاؤنٹ ہے: سائن اِن کریں');
    // The language they picked on the site, whatever the browser asks for.
    expectAllUrdu($this->withCookie(VisitorLanguage::COOKIE, 'ur')->get($url, ['Accept-Language' => 'en'])->assertOk());

    $this->actingAs($reader = accountPagesReader('ur', ['email' => 'guest@example.test']), 'web');
    expect(expectAllUrdu($this->get($url)->assertOk()))->toContain('آپ guest@example.test سے سائن اِن ہیں۔')->toContain('Acme میں شامل ہوں');
    $this->post(route('join.accept'))->assertRedirect();
    expect($team->roleOf($reader))->toBe(WorkspaceRole::Member)
        ->and(expectAllUrdu($this->get($url)->assertOk()))->toContain('آپ پہلے سے Acme میں ہیں');
});

it('says in Urdu why nobody can join: the link ended, the team is full', function () {
    [$owner, $team] = accountPagesTeam();
    $this->actingAs(accountPagesReader('ur'), 'web');
    expect(expectAllUrdu($this->get('/join/not-a-link')->assertStatus(410)))->toContain('یہ دعوت کا لنک اب کھلا نہیں ہے');

    $url = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Viewer, 7, null)['url'];
    Plan::query()->whereKey($team->plan_id)->update(['seats' => 1]);
    $this->get($url)->assertOk();
    expect(expectAllUrdu($this->post(route('join.accept'))->assertForbidden()))->toContain('اس ٹیم میں جگہ نہیں ہے')->toContain('تمام سیٹیں بھر چکی ہیں');
});

it('has the invitation of an email in Urdu: to accept, for someone else, and used', function () {
    [$owner, $team] = accountPagesTeam();
    $guest = accountPagesReader('ur', ['email' => 'guest@example.test']);
    $url = app(Invitations::class)->invite($team, $owner, $guest->email, WorkspaceRole::Viewer);

    $this->actingAs(accountPagesReader('ur', ['email' => 'other@example.test']), 'web');
    expect(expectAllUrdu($this->get($url)->assertForbidden()))->toContain('یہ دعوت کسی اور پتے کے لیے ہے')->toContain('guest@example.test سے سائن اِن کریں۔');
    $this->actingAs($guest, 'web');
    expect(expectAllUrdu($this->get($url)->assertOk()))->toContain('Omar Owner نے آپ کو Acme میں بطور ناظر مدعو کیا ہے۔');
    $this->post($url)->assertRedirect();
    expect(expectAllUrdu($this->get($url)->assertStatus(410)))->toContain('یہ دعوت اب کارآمد نہیں ہے');
});

it('has "Delete your account" in Urdu: a visitor, the form, what is wrong with it, and the day it is erased', function () {
    expect(expectAllUrdu($this->get('/account/delete', ['Accept-Language' => 'ur'])->assertOk()))->toContain('7 دن بعد')->toContain('"میرا اکاؤنٹ رکھیں"');

    $user = accountPagesReader('ur', ['email' => 'leaving@example.test', 'password' => 'right-password-1']);
    $this->actingAs($user, 'web');
    expect(expectAllUrdu($this->get('/account/delete')->assertOk()))->toContain('آپ leaving@example.test سے سائن اِن ہیں۔ 7 دن بعد یہ اکاؤنٹ')->toContain('میں نے سمجھ لیا ہے');
    expect(expectAllUrdu($this->post('/account/delete', ['password' => 'wrong', 'understood' => '1'])->assertStatus(422)))->toContain('یہ پاس ورڈ غلط ہے۔');
    expect($user->fresh()->deletes_at)->toBeNull();

    $this->travelTo('2026-12-25 10:00:00');
    expect(expectAllUrdu($this->post('/account/delete', ['password' => 'right-password-1', 'understood' => '1'])->assertOk()))->toContain('1 جنوری 2027')->toContain('سائن آؤٹ ہو گئے ہیں');
    expect($user->fresh()->deletes_at)->not->toBeNull();
});

it('has the way with a code by email in Urdu: before it is sent, after it, a wrong one, and too many of them', function () {
    $user = accountPagesReader('ur', ['email' => 'leaving@example.test', 'has_password' => false]);
    $this->actingAs($user, 'web');
    expect(expectAllUrdu($this->get('/account/delete')->assertOk()))->toContain('آپ کی ای میل میں آیا کوڈ')
        ->toContain('آپ کے کہنے پر ہم کوڈ leaving@example.test پر ای میل کرتے ہیں۔')->toContain('مجھے کوڈ ای میل کریں');

    $this->post('/account/delete/code')->assertRedirect(route('account.delete'));
    expect(expectAllUrdu($this->get('/account/delete')->assertOk()))->toContain('leaving@example.test پر بھیجا گیا۔ یہ 10 منٹ تک چلے گا۔')->toContain('ایک اور کوڈ بھیجیں');
    expect(expectAllUrdu($this->post('/account/delete', ['code' => 'wrong', 'understood' => '1'])->assertStatus(422)))
        ->toContain('یہ کوڈ غلط ہے یا اس کا وقت ختم ہو گیا ہے۔ نیا کوڈ منگوائیں۔');

    foreach (range(1, 5) as $_) {
        $this->post('/account/delete/code')->assertRedirect(route('account.delete'));
    }
    expect(expectAllUrdu($this->get('/account/delete')->assertOk()))->toContain('ہمارا بھیجا ہوا آخری کوڈ استعمال کریں، یا ایک گھنٹے بعد دوبارہ کوشش کریں۔');

    // Made with Google: that way comes first.
    fakeGoogle();
    $user->forceFill(['google_id' => 'google-sub-1'])->save();
    expect(expectAllUrdu($this->get('/account/delete')->assertOk()))->toMatch('/Google سے تصدیق کریں یا آپ کی ای میل میں آیا کوڈ/u');
});

it('says in English how an account with no password is deleted', function () {
    fakeGoogle();
    $user = accountPagesReader('en', ['email' => 'leaving@example.test', 'has_password' => false]);
    $this->actingAs($user, 'web');
    $start = 'Delete your account You are signed in as leaving@example.test. In 7 days this account is erased with its recordings, transcripts, screens, files, projects and devices. You are signed out everywhere now. ';
    $code = 'Code from your email We email the code to leaving@example.test when you ask for it. Email me a code ';
    $end = 'I understand that after 7 days this cannot be undone. Delete my account Cancel';
    expect(accountPageWords($this->get('/account/delete')->assertOk()))->toBe($start.$code.$end);

    $user->forceFill(['google_id' => 'google-sub-1'])->save();
    expect(accountPageWords($this->get('/account/delete')->assertOk()))->toBe($start.'Confirm with Google or '.$code.$end);
});

it('answers a Google sign-in in Urdu: cancelled, and the step that links it', function () {
    fakeGoogle(id: 'google-sub-9', email: 'person@example.test');
    expect(expectAllUrdu($this->get('/auth/google/callback?error=access_denied', ['Accept-Language' => 'ur'])->assertStatus(422)))
        ->toContain('Google سے سائن اِن منسوخ ہو گیا')->toContain('سائن اِن پر واپس جائیں');

    Fx::user(['email' => 'person@example.test', 'password' => 'right-password-1']);
    $this->get('/auth/google/callback', ['Accept-Language' => 'ur'])->assertRedirect(route('auth.google.confirm'));
    expect(expectAllUrdu($this->get(route('auth.google.confirm'), ['Accept-Language' => 'ur'])->assertOk()))->toContain('person@example.test پہلے سے ایک EchoLedger اکاؤنٹ میں استعمال ہو رہا ہے۔');
    expect(expectAllUrdu($this->post(route('auth.google.confirm.store'), ['password' => 'wrong'], ['Accept-Language' => 'ur'])->assertOk()))->toContain('یہ پاس ورڈ غلط ہے۔');
});

it('asks a new Google address in Urdu whether the person is 18 or older', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(id: 'google-sub-10', email: 'new.person@example.test');
    $this->get('/auth/google/callback', ['Accept-Language' => 'ur'])->assertRedirect(route('auth.google.adult'));

    expect(expectAllUrdu($this->get(route('auth.google.adult'), ['Accept-Language' => 'ur'])->assertOk()))
        ->toContain('اپنا اکاؤنٹ بنائیں')->toContain('new.person@example.test کے لیے نیا اکاؤنٹ')->toContain('میری عمر 18 سال یا اس سے زیادہ ہے');
    expect(expectAllUrdu($this->post(route('auth.google.adult.store'), [], ['Accept-Language' => 'ur'])->assertStatus(422)))
        ->toContain('اکاؤنٹ بنانے کے لیے آپ کی عمر 18 سال یا اس سے زیادہ ہونی چاہیے۔');
});

it('signs in a device in Urdu: the question, a wrong password, an account that cannot, and a broken link', function () {
    $user = accountPagesReader('ur', ['email' => 'reader@example.test', 'password' => 'right-password-1']);
    Workspace::query()->whereKey($user->current_workspace_id)->update(['name' => 'Acme']);
    $page = route('device.sign-in', $device = accountPagesDevice('دفتر کا لیپ ٹاپ'));
    $this->actingAs($user, 'web');
    expect(expectAllUrdu($this->get($page)->assertOk()))->toContain('دفتر کا لیپ ٹاپ پر EchoLedger کو سائن اِن کریں؟')
        ->toContain('دفتر کا لیپ ٹاپ (Windows) پر EchoLedger ایپ reader@example.test سے سائن اِن ہو گی اور Acme میں ریکارڈ کرے گی۔')
        ->toContain('اکاؤنٹ ← ڈیوائسز');
    $this->post(route('device.sign-in.approve'), [...$device, 'proof' => 'wrong'])->assertRedirect($page);
    expect(expectAllUrdu($this->get($page)->assertOk()))->toContain('یہ پاس ورڈ غلط ہے۔');

    $user->forceFill(['email_verified_at' => null])->save();
    expect(expectAllUrdu($this->get($page)->assertForbidden()))->toContain('یہ اکاؤنٹ کسی ڈیوائس کو سائن اِن نہیں کر سکتا')->toContain('پہلے اپنی ای میل کی تصدیق کریں:');
    expect(expectAllUrdu($this->post(route('device.sign-in.approve'), $device)->assertForbidden()))->toContain('یہ ڈیوائس سائن اِن نہیں ہو سکتی');

    app('auth')->forgetGuards();
    expect(expectAllUrdu($this->get('/device/sign-in', ['Accept-Language' => 'ur'])->assertStatus(400)))->toContain('EchoLedger ایپ سے سائن اِن دوبارہ شروع کریں۔');
});

it('puts the old address back in Urdu: the question, what happened, and a link that was used', function () {
    $url = accountPagesRestoreLink(Fx::user(['email' => 'farah@example.test']), 'new@example.test');
    $urdu = ['Accept-Language' => 'ur'];

    expect(expectAllUrdu($this->get($url, $urdu)->assertOk()))->toContain('اکاؤنٹ واپس f…@example.test پر آ جاتا ہے۔')->toContain('بحال کریں اور ہر جگہ سے سائن آؤٹ کریں');
    expect(expectAllUrdu($this->post($url, [], $urdu)->assertOk()))->toContain('آپ کا پتا بحال ہو گیا')->toContain('اکاؤنٹ دوبارہ f…@example.test استعمال کرتا ہے');
    expect(expectAllUrdu($this->get($url, $urdu)->assertStatus(410)))->toContain('یہ لنک اب کام نہیں کرتا')->toContain('سائن اِن پر جائیں');
});

it('says the same as before in English when a device signs in and when the old address comes back', function () {
    $user = accountPagesReader('en', ['email' => 'reader@example.test', 'password' => 'right-password-1']);
    Workspace::query()->whereKey($user->current_workspace_id)->update(['name' => 'Acme']);
    $page = route('device.sign-in', accountPagesDevice('Work laptop'));
    expect(accountPageWords($this->actingAs($user, 'web')->get($page)->assertOk()))->toBe('Sign in EchoLedger on Work laptop? The EchoLedger app on Work laptop (Windows) will sign in as reader@example.test and record into Acme. '
        .'Approve only if you started this sign-in in the app yourself, just now. You can revoke the device at any time under Account → Devices. Your password Sign in Cancel Not you? Use another account');
    $user->forceFill(['email_verified_at' => null])->save();
    expect(accountPageWords($this->get($page)->assertForbidden()))->toBe('This account cannot sign in a device Confirm your email first: open the link in the email the console sent you. Open the console');
    app('auth')->forgetGuards();
    expect(accountPageWords($this->get('/device/sign-in')->assertStatus(400)))->toBe('This sign-in link is not valid Start the sign-in again from the EchoLedger app.');

    $url = accountPagesRestoreLink(Fx::user(['email' => 'farah@example.test']), 'new@example.test');
    expect(accountPageWords($this->get($url)->assertOk()))->toBe('Put your address back? The account goes back to f…@example.test. Every phone, computer and browser signed in to it is signed out, its password stops working '
        .'(we email f…@example.test a link to choose a new one), and two-step sign-in, passkeys and Google added since the change are removed. Put it back and sign out everywhere');
    expect(accountPageWords($this->post($url)->assertOk()))->toBe('Your address is back The account uses f…@example.test again and is signed out everywhere. Its password no longer works: open the email we just sent there to choose a new one. Go to sign in');
    expect(accountPageWords($this->get($url)->assertStatus(410)))->toBe('This link no longer works The address was put back already, or the 7 days are over. Sign in, or use "Forgot password?" on the sign-in page. Go to sign in');
});

it('says the same as before in English', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    [$owner, $team] = accountPagesTeam();
    $url = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, null)['url'];
    expect(accountPageWords($this->get($url)->assertOk()))->toBe('Join Acme on EchoLedger Omar Owner invited you to Acme as member. What you record stays yours: nobody in the team sees it unless you share it. '
        .'Your own workspace stays private too. Create your account I have an account: sign in');

    $visitor = accountPageWords($this->get('/account/delete')->assertOk());
    expect($visitor)->toBe('Delete your account Deleting your EchoLedger account erases, after 7 days, everything only it owns: your recordings with their audio, transcripts and screens, your projects with '
        .'their files and notes, and your devices. A recording you sent that a teammate saved stays with that teammate. Until then you can change your mind: sign in and choose "Keep my account". '
        .'To keep a copy first, use Settings → Privacy & data → Export my data in the console. Sign in to continue');

    $user = accountPagesReader('en', ['email' => 'leaving@example.test', 'password' => 'right-password-1']);
    $this->actingAs($user, 'web');
    expect(accountPageWords($this->get('/account/delete')->assertOk()))->toBe('Delete your account You are signed in as leaving@example.test. In 7 days this account is erased with its recordings, transcripts, '
        .'screens, files, projects and devices. You are signed out everywhere now. Your password I understand that after 7 days this cannot be undone. Delete my account Cancel');
    $this->travelTo('2026-12-25 10:00:00');
    expect(accountPageWords($this->post('/account/delete', ['password' => 'right-password-1', 'understood' => '1'])->assertOk()))->toBe('Your account will be deleted It is erased on January 1, 2027, with '
        .'everything only it owns. You are signed out everywhere, and the email with this date is on its way. Changed your mind? Sign in before then and choose "Keep my account". Sign in');
});

it('keeps a name with markup in it as text', function () {
    [$owner, $team] = accountPagesTeam();
    $team->forceFill(['name' => '<img src=x onerror=alert(1)> :email'])->save();
    $url = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, null)['url'];
    $this->actingAs(accountPagesReader('ur', ['email' => 'guest@example.test']), 'web');

    expect((string) $this->get($url)->assertOk()->getContent())->not->toContain('<img src=x')->toContain('&lt;img src=x onerror=alert(1)&gt; :email');
    // A device names itself, and its name stands inside markup.
    expect((string) $this->get(route('device.sign-in', accountPagesDevice('<img src=x onerror=alert(2)> :workspace')))->assertOk()->getContent())
        ->not->toContain('<img src=x')->toContain('&lt;img src=x onerror=alert(2)&gt;');
});

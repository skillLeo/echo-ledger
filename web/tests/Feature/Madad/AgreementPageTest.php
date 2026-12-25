<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Madad\AgreementLinks;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\Workspaces;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/*
| The page a client opens from a link to say whether an agreement is right (AgreementPageController, AgreementLinks,
| docs/MADAD_API.md, MM-13a). Invented people and words. That links which do not open all answer alike, and that no secret
| gets out, is checked for its three addresses by MadadRoutesTest with the cases of routes/MM-13a.php.
*/

require_once __DIR__.'/Support/madad_routes.php';
require_once dirname(__DIR__).'/Facts/Support/fact_world.php';

beforeEach(function (): void {
    // On the server every request begins clean. Here a console test before this one can leave its wish for Livewire's script.
    Livewire::flushState();
    madadOpen(base_path('routes/madad'));
    madadFlag(InterfaceFlags::MD_AGREED, true);
    $this->travelTo(now()->startOfSecond());
});

/**
 * A project with one agreement that was sent, and a link to it.
 *
 * @param  array<string, mixed>  $agreement
 * @return array{user: User, client: Client, session: CaptureSession, agreement: ClientAgreement, link: ClientAgreementLink, token: string}
 */
function agreedWorld(array $agreement = [], ?User $user = null): array
{
    $w = factsWorld($user);
    $w['agreement'] = factsAgreement($w, ['status' => 'sent', 'sent_at' => now(), ...$agreement]);

    return [...$w, ...agreedLink($w)];
}

/** @return array{link: ClientAgreementLink, token: string} */
function agreedLink(array $w): array
{
    ['link' => $link, 'url' => $url] = app(AgreementLinks::class)->make($w['agreement']->id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);

    return ['link' => $link, 'token' => basename($url)];
}

/** The next version of the agreement of [$w], sent. */
function agreedNext(array $w, string $website, int $version = 2): ClientAgreement
{
    $before = ClientAgreement::query()->withoutGlobalScopes()->whereKey($w['agreement']->id)->orWhere('root_id', $w['agreement']->id)->orderByDesc('version')->firstOrFail();

    return factsAgreement($w, ['root_id' => $w['agreement']->id, 'previous_id' => $before->id, 'version' => $version, 'shown' => factsShown($website), 'status' => 'sent', 'sent_at' => now()]);
}

/**
 * What the form of an opened page sends, without its button.
 *
 * @return array{fingerprint: string, code: string}
 */
function agreedForm(TestResponse $page): array
{
    preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', (string) $page->getContent(), $fingerprint);
    preg_match('/name="code" value="([^"]+)"/', (string) $page->getContent(), $code);

    return ['fingerprint' => $fingerprint[1] ?? '', 'code' => $code[1] ?? ''];
}

/** Opens the page of [$token] and presses a button on it. */
function agreedPress(TestCase $test, string $token, array $with = ['answer' => 'yes']): TestResponse
{
    return $test->post("/m/a/{$token}", [...agreedForm($test->get("/m/a/{$token}")->assertOk()), ...$with]);
}

/** The words of the page between [$from] and [$to]. */
function agreedPart(TestResponse $page, string $from, string $to): string
{
    return Str::between((string) $page->getContent(), $from, $to);
}

// ---- The page ------------------------------------------------------------------------------------------------------

it('shows the newest version that was sent, one language at a time', function () {
    $w = agreedWorld();
    agreedNext($w, '6,000');

    $page = $this->get("/m/a/{$w['token']}")->assertOk();
    $page->assertSee('lang="en" dir="ltr"', false)->assertSee('Is this what we agreed?')->assertSee('Khalid')->assertSee('Call on Tuesday 5 January 2027, 8:00 AM')
        ->assertSee('6,000 SAR')->assertSee('50% before the work starts')->assertSee('This is a record of what was said, not a signed contract.')
        ->assertDontSee('5,000 SAR')->assertDontSee('الموقع')->assertDontSee($w['client']->name);
    $arabic = $this->get("/m/a/{$w['token']}?lang=ar")->assertOk();
    $arabic->assertSee('lang="ar" dir="rtl"', false)->assertSee('خالد')->assertSee('6,000 ريال')->assertDontSee('6,000 SAR');
    // The browser's language, when the card speaks it; else the card's first.
    $this->get("/m/a/{$w['token']}", ['Accept-Language' => 'ar-SA,ar;q=0.9'])->assertSee('lang="ar" dir="rtl"', false);
    $this->get("/m/a/{$w['token']}", ['Accept-Language' => 'de'])->assertSee('lang="en" dir="ltr"', false);
    $this->get("/m/a/{$w['token']}?lang=fr")->assertSee('lang="en" dir="ltr"', false);
});

it('speaks Urdu too, and has every sentence in every language', function () {
    $w = agreedWorld(['shown' => ['ur' => ['from' => 'خالد', 'when' => 'منگل 5 جنوری 2027، صبح 8:00', 'points' => [['ویب سائٹ', '5,000 ریال']]]]]);

    $this->get("/m/a/{$w['token']}")->assertOk()->assertSee('lang="ur" dir="rtl"', false)->assertSee('ویب سائٹ')->assertDontSee('class="langs"', false);
    $words = require resource_path('views/agreement/words.php');
    expect(array_keys($words))->toBe(['en', 'ar', 'ur']);
    foreach ($words as $language => $own) {
        expect(array_keys($own))->toBe(array_keys($words['en']))->and(array_filter($own, fn (string $text): bool => trim($text) === ''))->toBe([]);
        foreach ($own as $key => $text) {
            preg_match_all('/:(?:name|when|at)\b/', $text, $here);
            preg_match_all('/:(?:name|when|at)\b/', $words['en'][$key], $there);
            sort($here[0]);
            sort($there[0]);
            expect($here[0])->toBe($there[0], "{$language}: {$key}");
        }
    }
});

it('is small, needs no script, and loads nothing from another website', function () {
    $w = agreedWorld();
    foreach (['', '?step=different', '?lang=ar'] as $query) {
        $html = (string) $this->get("/m/a/{$w['token']}{$query}")->assertOk()->getContent();
        preg_match_all('/(?:src|href|action|content)="(https?:[^"]*)"|url\("([^"]*)"\)/', $html, $loads);
        $hosts = array_unique(array_map(fn (string $url): ?string => parse_url($url, PHP_URL_HOST), array_filter([...$loads[1], ...$loads[2]])));

        expect(strlen($html))->toBeLessThan(20_000)->and($html)->not->toContain('<script')->not->toMatch('/\son[a-z]+=/i')
            ->and(array_values(array_diff($hosts, [parse_url((string) config('app.url'), PHP_URL_HOST)])))->toBe([]);
    }
});

it('gives a copy to keep, under a file name that says nothing', function () {
    $w = agreedWorld();
    agreedPress($this, $w['token'])->assertOk();

    $copy = $this->get("/m/a/{$w['token']}/copy")->assertOk();
    expect($copy->headers->get('Content-Disposition'))->toBe('attachment; filename="agreement-record.html"');
    $copy->assertSee('5,000 SAR')->assertSee('5,000 ريال')->assertSee('Confirmed on this page by someone with the link on')->assertSee($w['agreement']->text_hash)
        ->assertDontSee($w['client']->name);
});

// ---- One answer: a press on a page that was opened -----------------------------------------------------------------

it('saves one yes for one press, in the agreement too', function () {
    $w = agreedWorld();

    agreedPress($this, $w['token'])->assertOk()->assertSee('Thank you')->assertSee('can see your yes now');
    $answer = ClientAgreementAnswer::query()->sole();
    expect($answer->only('link_id', 'agreement_id', 'version', 'fingerprint', 'answer', 'line', 'words'))
        ->toBe(['link_id' => $w['link']->id, 'agreement_id' => $w['agreement']->id, 'version' => 1, 'fingerprint' => $w['agreement']->text_hash, 'answer' => 'yes', 'line' => null, 'words' => null])
        ->and($w['agreement']->refresh()->status)->toBe('confirmed');
    // Opened again it asks again, and says what was said before.
    $this->get("/m/a/{$w['token']}")->assertOk()->assertSee('Is this what we agreed?')->assertSee('Confirmed on this page by someone with the link on');
});

it('saves what is different: the line they tapped, their words, or both', function () {
    $w = agreedWorld();
    $this->get("/m/a/{$w['token']}?step=different")->assertOk()->assertSee('What should it say?')->assertSee('type="radio" name="line" value="1"', false);

    agreedPress($this, $w['token'], ['answer' => 'different', 'line' => '1', 'words' => "30%, not 50%\r\nPlease change it"])->assertOk()->assertSee('Nothing is agreed until both of you say yes');
    agreedPress($this, $w['token'], ['answer' => 'different', 'line' => '0', 'words' => '  '])->assertOk();
    agreedPress($this, $w['token'], ['answer' => 'different', 'words' => 'All of it'])->assertOk();
    // A line that is not there is no line.
    agreedPress($this, $w['token'], ['answer' => 'different', 'line' => '2', 'words' => ''])->assertStatus(422)->assertSee('Tap the line that is different');

    expect(ClientAgreementAnswer::query()->orderBy('id')->get()->map(fn (ClientAgreementAnswer $a): array => [$a->answer, $a->line, $a->words])->all())
        ->toEqualCanonicalizing([['different', 1, "30%, not 50%\nPlease change it"], ['different', 0, null], ['different', null, 'All of it']])
        ->and($w['agreement']->refresh()->status)->toBe('different');
});

it('takes no opening for an answer, whoever opens it and however', function () {
    $w = agreedWorld();
    $before = [$w['link']->refresh()->getAttributes(), $w['agreement']->refresh()->getAttributes()];
    $agents = ['WhatsApp/2.23.20.0', 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)', 'facebookexternalhit/1.1 Facebot Twitterbot/1.0', 'Mozilla/5.0 (compatible; Googlebot/2.1)'];

    foreach ($agents as $agent) {
        foreach (['', '?step=different', '?step=done', '?answer=yes', '/copy'] as $rest) {
            foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
                $this->travel(5)->seconds();
                expect($this->call($method, "/m/a/{$w['token']}{$rest}", [], [], [], ['HTTP_USER_AGENT' => $agent])->status())->toBe(200);
            }
        }
    }

    expect(ClientAgreementAnswer::query()->count())->toBe(0)
        ->and([$w['link']->refresh()->getAttributes(), $w['agreement']->refresh()->getAttributes()])->toBe($before);
});

it('needs the code of a page that was opened, once, and a press on our own page', function () {
    $w = agreedWorld();
    $other = agreedLink($w);
    $form = agreedForm($this->get("/m/a/{$w['token']}"));
    $theirs = agreedForm($this->get("/m/a/{$other['token']}"));
    [$random, $until, $seal] = explode('.', $form['code']);
    $post = fn (array $sent, array $headers = []): TestResponse => $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$sent], $headers);

    foreach (['', 'x', $theirs['code'], $random.'.'.((int) $until + 1).'.'.$seal, strrev($random).'.'.$until.'.'.$seal] as $code) {
        $post(['code' => $code] + $form)->assertStatus(422)->assertSee('Your answer was not saved');
    }
    $post(['fingerprint' => $form['fingerprint']])->assertStatus(422);
    $post(['code' => [$form['code']]] + $form)->assertStatus(422);
    $post($form, ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(422);
    $post($form, ['Sec-Fetch-Site' => 'same-site'])->assertStatus(422);
    expect(ClientAgreementAnswer::query()->count())->toBe(0);

    // The same press sent twice, as a slow phone does: one answer, and both times the person reads that it was saved.
    $post($form, ['Sec-Fetch-Site' => 'same-origin'])->assertOk()->assertSee('Thank you');
    $post($form)->assertOk()->assertSee('Thank you');
    // The used code saves no other answer, and the page never says it did.
    $post(['answer' => 'different', 'words' => 'No'] + $form)->assertStatus(422)->assertSee('Your answer was not saved')->assertDontSee('Thank you');
    expect(ClientAgreementAnswer::query()->pluck('answer')->all())->toBe(['yes']);

    $old = agreedForm($this->get("/m/a/{$w['token']}"));
    $this->travel(AgreementLinks::CODE_HOURS)->hours();
    $post($old)->assertStatus(422);
    expect(ClientAgreementAnswer::query()->count())->toBe(1);
});

it('says that other words sent from a page of before were not saved, and keeps them in the field', function () {
    $w = agreedWorld();
    $form = agreedForm($this->get("/m/a/{$w['token']}?step=different"));
    $first = ['answer' => 'different', 'line' => '1', 'words' => 'We said 40%.', ...$form];
    $this->post("/m/a/{$w['token']}", $first)->assertOk();
    $this->post("/m/a/{$w['token']}", $first)->assertOk();

    // The Back button: the same page with its old code, and one thing in it is another.
    foreach ([['words' => 'We said 30%.'], ['line' => '0'], ['line' => ''], ['words' => '']] as $other) {
        $page = $this->post("/m/a/{$w['token']}", [...$first, ...$other])->assertStatus(422)->assertSee('Your answer was not saved');
        expect(agreedPart($page, 'dir="auto"', '</textarea>'))->toContain($other['words'] ?? 'We said 40%.');
    }
    $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$form])->assertStatus(422);
    expect(ClientAgreementAnswer::query()->sole()->words)->toBe('We said 40%.');

    // The page that came back has a code of its own.
    $this->post("/m/a/{$w['token']}", [...$first, 'words' => 'We said 30%.', ...agreedForm($page)])->assertOk();
    expect(ClientAgreementAnswer::query()->pluck('words')->all())->toEqualCanonicalizing(['We said 40%.', 'We said 30%.']);
});

// ---- A yes belongs to one text -------------------------------------------------------------------------------------

it('refuses a yes to a text that changed meanwhile, and shows the new one', function () {
    $w = agreedWorld();
    $form = agreedForm($this->get("/m/a/{$w['token']}"));
    $second = agreedNext($w, '6,000');

    $page = $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$form])->assertStatus(409)->assertSee('This has changed since you opened it')->assertSee('6,000 SAR')->assertDontSee('5,000 SAR');
    expect(ClientAgreementAnswer::query()->count())->toBe(0)->and($second->refresh()->client_answer)->toBeNull();
    // The page that came back has the new text's own form.
    $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...agreedForm($page)])->assertOk();
    expect(ClientAgreementAnswer::query()->sole()->fingerprint)->toBe($second->text_hash);
});

it('keeps each yes with the text that was on the screen, over 50 presses with changes in between', function () {
    $w = agreedWorld();
    $version = 1;
    $seen = [];
    for ($turn = 1; $turn <= 50; $turn++) {
        $this->travel(5)->hours();
        $form = agreedForm($this->get("/m/a/{$w['token']}"));
        if ($turn % 3 === 0) {
            agreedNext($w, number_format(5_000 + $turn), ++$version);
        }
        $status = $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$form])->status();
        expect($status)->toBe($turn % 3 === 0 ? 409 : 200);
        if ($status === 200) {
            $seen[] = $form['fingerprint'];
        }
    }

    $texts = ClientAgreement::query()->withoutGlobalScopes()->pluck('text_hash', 'version');
    $saved = ClientAgreementAnswer::query()->orderBy('created_at')->get();
    expect($saved->pluck('fingerprint')->all())->toBe($seen)->and($saved)->toHaveCount(34)
        ->and($saved->filter(fn (ClientAgreementAnswer $a): bool => $texts[$a->version] !== $a->fingerprint)->count())->toBe(0);
});

it('keeps the yes of version 1 after version 2, and lets no answer be changed', function () {
    $w = agreedWorld();
    agreedPress($this, $w['token'])->assertOk();
    $this->travel(1)->hours();
    agreedNext($w, '6,000');

    $page = $this->get("/m/a/{$w['token']}")->assertOk()->assertDontSee('Confirmed on this page');
    $this->post("/m/a/{$w['token']}", ['answer' => 'different', 'words' => 'Too much', ...agreedForm($page)])->assertOk();
    expect(ClientAgreementAnswer::query()->orderBy('version')->get()->map->only('version', 'answer')->all())->toBe([['version' => 1, 'answer' => 'yes'], ['version' => 2, 'answer' => 'different']])
        ->and($w['agreement']->refresh()->client_answer)->toBe('yes');
    $answer = ClientAgreementAnswer::query()->where('version', 1)->sole();
    expect(fn () => $answer->update(['answer' => 'different']))->toThrow(LogicException::class)->and(fn () => $answer->delete())->toThrow(LogicException::class);
});

// ---- Who pressed ---------------------------------------------------------------------------------------------------

/** The cookies of a browser where [$user] is signed in to the console. */
function agreedSignedIn(TestCase $test, User $user, bool $remembered = false): TestCase
{
    $guard = Auth::guard('web');
    if ($remembered) {
        return $test->withCookie($guard->getRecallerName(), $user->id.'|'.Str::random(60).'|x');
    }
    $session = Session::driver();
    $session->flush();
    $session->setId(Str::random(40));
    $session->start();
    $session->put($guard->getName(), $user->id);
    $session->save();
    $id = $session->getId();
    $session->flush();

    return $test->withCookie((string) config('session.cookie'), $id);
}

it('refuses the press of the person who made the link, in a browser where they are signed in', function (bool $remembered) {
    $w = agreedWorld();
    agreedSignedIn($this, $w['user'], $remembered);

    agreedPress($this, $w['token'])->assertStatus(422)->assertSee('You are signed in as the person who sent this');
    agreedPress($this, $w['token'], ['answer' => 'different', 'words' => 'x'])->assertStatus(422);
    expect(ClientAgreementAnswer::query()->count())->toBe(0)->and($w['agreement']->refresh()->status)->toBe('sent');
})->with(['with a session' => false, 'remembered' => true]);

it('takes the answer of a client who is signed in to an account of their own', function () {
    $w = agreedWorld();
    agreedSignedIn($this, User::factory()->create());

    $answer = agreedPress($this, $w['token'])->assertOk()->assertSee('Thank you');
    expect($answer->headers->getCookies())->toBe([])->and(ClientAgreementAnswer::query()->count())->toBe(1);
});

it('never says that a person it names confirmed', function () {
    foreach (require resource_path('views/agreement/words.php') as $own) {
        expect($own['was_yes'])->not->toContain(':name')->and($own['done'])->not->toContain(':name')->and($own['was_different'])->not->toContain(':name');
    }
    $words = (require resource_path('views/agreement/words.php'))['en'];
    expect($words['was_yes'])->toContain('by someone with the link');
});

// ---- The link ------------------------------------------------------------------------------------------------------

it('makes links nobody can guess and keeps none of them', function () {
    $w = agreedWorld();
    $tokens = DB::transaction(fn (): array => array_map(fn (): string => agreedLink($w)['token'], range(1, 10_000)));

    expect(array_unique($tokens))->toHaveCount(10_000)->and(preg_grep('/\A[A-Za-z0-9_-]{43}\z/', $tokens))->toHaveCount(10_000);
    $stored = DB::table('client_agreement_links')->get()->map(fn (stdClass $row): string => implode(' ', array_map(strval(...), (array) $row)))->implode("\n");
    expect(array_filter($tokens, fn (string $token): bool => str_contains($stored, $token)))->toBe([])
        ->and(DB::table('client_agreement_links')->where('token_hash', hash('sha256', $tokens[0]))->count())->toBe(1);
});

it('stops a network after 30 wrong links and leaves the right one open for others', function () {
    $w = agreedWorld();
    $from = fn (string $address, string $token): TestResponse => $this->call('GET', "/m/a/{$token}", [], [], [], ['REMOTE_ADDR' => $address]);
    $wrong = fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

    foreach (range(1, 30) as $n) {
        $from("2001:db8:1:1::{$n}", $wrong())->assertNotFound();
    }
    $from('2001:db8:1:1::ff', $wrong())->assertStatus(429);
    $from('2001:db8:1:2::1', $w['token'])->assertOk();
    $from('2001:db8:1:1::ff', $w['token'])->assertOk();
});

it('ends 90 days after it was sent or answered, never because it was opened, and after a year at the latest', function () {
    $w = agreedWorld();
    foreach (range(1, 12) as $ignored) {
        $this->travel(7)->days();
        $this->get("/m/a/{$w['token']}")->assertOk();
    }
    $this->travel(6)->days();
    $this->get("/m/a/{$w['token']}")->assertNotFound();
    expect(app(AgreementLinks::class)->sentAgain($w['link']))->toBeFalse();
    $this->get("/m/a/{$w['token']}")->assertNotFound();

    // An answer on day 80 keeps it open until day 170.
    $w = agreedWorld();
    $this->travel(80)->days();
    agreedPress($this, $w['token'])->assertOk();
    $this->travel(89)->days();
    $this->get("/m/a/{$w['token']}")->assertOk();
    $this->travel(1)->days();
    $this->get("/m/a/{$w['token']}")->assertNotFound();

    // Answered or sent every 80 days: closed on day 365 all the same.
    $w = agreedWorld();
    foreach ([80, 160, 240, 320] as $day) {
        $this->travel(80)->days();
        $day % 160 === 0 ? expect(app(AgreementLinks::class)->sentAgain($w['link']))->toBeTrue() : agreedPress($this, $w['token'])->assertOk();
    }
    $this->travel(44)->days();
    $this->get("/m/a/{$w['token']}")->assertOk();
    $this->travel(1)->days();
    $this->get("/m/a/{$w['token']}")->assertNotFound();
});

it('is over at once when it was taken back, with all its versions and links', function () {
    $w = agreedWorld();
    $second = agreedLink($w);
    $other = agreedWorld(user: $w['user']);
    $form = agreedForm($this->get("/m/a/{$w['token']}"));

    app(AgreementLinks::class)->takeBack($w['agreement']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$form])->assertNotFound();
    foreach ([$w['token'], $second['token']] as $token) {
        $this->get("/m/a/{$token}")->assertNotFound();
        $this->get("/m/a/{$token}/copy")->assertNotFound();
    }
    agreedNext($w, '6,000');
    $this->get("/m/a/{$w['token']}")->assertNotFound();
    expect(app(AgreementLinks::class)->sentAgain($w['link']))->toBeFalse()->and(ClientAgreementAnswer::query()->count())->toBe(0);
    $this->get("/m/a/{$other['token']}")->assertOk();
});

it('is over when its person leaves the workspace, only watches there, deletes their account or loses the flag', function () {
    $w = agreedWorld();
    $workspaces = app(Workspaces::class);
    $team = Workspace::query()->findOrFail($w['client']->workspace_id);
    $mate = User::factory()->create();
    $workspaces->addMember($team, $mate);
    $workspaces->switchTo($mate, $team);
    $theirs = agreedWorld(user: $mate->refresh());
    expect((int) $theirs['client']->workspace_id)->toBe($team->id);
    $open = fn (array $w): int => $this->get("/m/a/{$w['token']}")->status();

    expect($open($theirs))->toBe(200);
    DB::table('workspace_user')->where('user_id', $mate->id)->where('workspace_id', $team->id)->update(['role' => 'viewer']);
    expect($open($theirs))->toBe(404);
    DB::table('workspace_user')->where('user_id', $mate->id)->where('workspace_id', $team->id)->update(['role' => 'member']);
    expect($open($theirs))->toBe(200);
    $workspaces->removeMember($team, $mate);
    expect($open($theirs))->toBe(404)->and($theirs['link']->refresh()->withdrawn_at)->not->toBeNull()->and($open($w))->toBe(200);
    // Back in the team, an old link stays shut.
    $workspaces->addMember($team, $mate);
    expect($open($theirs))->toBe(404);

    $w['user']->forceFill(['deletes_at' => now()->addDays(7)])->save();
    expect($open($w))->toBe(404);
    $w['user']->forceFill(['deletes_at' => null])->save();
    expect($open($w))->toBe(200);
    madadFlag(InterfaceFlags::MD_AGREED, false);
    expect($open($w))->toBe(404);
});

it('makes a link only for an agreement that was sent, with its own project, workspace and person', function () {
    $w = agreedWorld();
    $other = agreedWorld();
    $unsent = factsAgreement($w);
    $make = fn (string $agreement, array $project, array $workspace, array $person): array => app(AgreementLinks::class)
        ->make($agreement, $project['client']->id, (int) $workspace['client']->workspace_id, (int) $person['user']->id);

    expect(fn () => $make($unsent->id, $w, $w, $w))->toThrow(LogicException::class)
        ->and(fn () => $make($w['agreement']->id, $other, $w, $w))->toThrow(LogicException::class)
        ->and(fn () => $make($w['agreement']->id, $w, $other, $w))->toThrow(LogicException::class)
        ->and(fn () => $make($w['agreement']->id, $w, $w, $other))->toThrow(LogicException::class)
        ->and($make($w['agreement']->id, $w, $w, $w)['url'])->toMatch('#/m/a/[A-Za-z0-9_-]{43}$#');
});

// ---- Nothing gets out ----------------------------------------------------------------------------------------------

it('shows no name, topic or price outside the page itself, in any state of the link', function () {
    $marks = ['MARKNAME', 'MARKTOPIC', 'MARKPRICE', 'MARKWORDS'];
    $lines = ['from' => 'MARKNAME', 'when' => 'Tuesday 5 January 2027, 8:00 AM', 'points' => [['MARKTOPIC', 'MARKPRICE 5,000 SAR']]];
    $shown = ['en' => $lines, 'ar' => $lines, 'ur' => $lines];
    $logged = [];
    Event::listen(function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.json_encode($line->context);
    });
    $w = agreedWorld(['shown' => $shown]);
    $ended = agreedLink([...$w]);
    $ended['link']->update(['ends_at' => now()->subSecond()]);
    $back = agreedLink([...$w]);
    $back['link']->update(['withdrawn_at' => now()]);
    $answers = [];
    foreach (['en', 'ar', 'ur'] as $language) {
        foreach (['', '&step=different'] as $step) {
            $answers[] = $this->get("/m/a/{$w['token']}?lang={$language}{$step}")->assertOk();
        }
        $answers[] = agreedPress($this, $w['token'], ['answer' => 'different', 'words' => 'MARKWORDS', 'lang' => $language])->assertOk();
        $answers[] = agreedPress($this, $w['token'], ['answer' => 'different', 'words' => str_repeat('MARKWORDS', 99), 'lang' => $language])->assertStatus(422);
        $answers[] = $this->get("/m/a/{$w['token']}?lang={$language}&step=done")->assertOk();
    }
    foreach ([$ended, $back] as $dead) {
        $answers[] = $page = $this->get("/m/a/{$dead['token']}")->assertNotFound();
        expect(Str::contains((string) $page->getContent(), $marks))->toBeFalse();
    }
    $copy = $this->get("/m/a/{$w['token']}/copy")->assertOk();

    foreach ($answers as $answer) {
        expect(Str::contains(agreedPart($answer, '<head>', '</head>'), $marks))->toBeFalse()->and($answer->isRedirection())->toBeFalse();
    }
    foreach ([...$answers, $copy] as $answer) {
        expect(Str::contains((string) json_encode($answer->headers->all()), $marks))->toBeFalse();
    }
    expect(Str::contains(agreedPart($copy, '<head>', '</head>'), $marks))->toBeFalse()->and(Str::contains(implode("\n", $logged), $marks))->toBeFalse();
    // The page itself does show them: the search above would find them.
    expect(Str::contains(agreedPart($answers[0], '<body>', '</body>'), ['MARKNAME']))->toBeTrue();
});

// ---- Their words ---------------------------------------------------------------------------------------------------

it('holds at most 500 letters of plain text and keeps them sealed', function () {
    $w = agreedWorld();
    $long = str_repeat('ی', 501);

    agreedPress($this, $w['token'], ['answer' => 'different', 'words' => $long])->assertStatus(422)->assertSee('Please write at most 500 letters.')->assertSee($long);
    agreedPress($this, $w['token'], ['answer' => 'different', 'words' => str_repeat('ی', 500)])->assertOk();
    $answer = ClientAgreementAnswer::query()->sole();
    expect(mb_strlen((string) $answer->words))->toBe(500)->and((string) DB::table('client_agreement_answers')->value('words'))->not->toContain('ی');
});

it('refuses megabytes by their size and sends back no more than 2,000 letters', function () {
    $w = agreedWorld();
    $back = fn (string $words): string => html_entity_decode(agreedPart(agreedPress($this, $w['token'], ['answer' => 'different', 'words' => $words])->assertStatus(422)->assertSee('Please write at most 500 letters.'), '<textarea', '</textarea>'));

    foreach (['a', 'ی', '😀', "\xC3"] as $letter) {
        $page = $back(str_repeat($letter, (int) (3 * 1024 * 1024 / strlen($letter))));
        expect(mb_strlen(Str::after($page, '>')))->toBeLessThanOrEqual(2_000)->and(mb_check_encoding($page, 'UTF-8'))->toBeTrue();
    }
    // Megabytes of nothing but spaces are no answer: they are gone before the page reads them, and none comes back.
    $blank = agreedPress($this, $w['token'], ['answer' => 'different', 'words' => str_repeat(' ', 3 * 1024 * 1024)])->assertStatus(422)->assertSee('Tap the line that is different, or write what it should say.');
    expect(Str::after(agreedPart($blank, '<textarea', '</textarea>'), '>'))->toBe('');
    expect(Str::after($back(str_repeat('ی', 1_999).'م'.str_repeat('ی', 9)), '>'))->toBe(str_repeat('ی', 1_999).'م')
        ->and(ClientAgreementAnswer::query()->count())->toBe(0);
});

it('shows the new text to a client whose network tried many wrong links', function () {
    $w = agreedWorld();
    $form = agreedForm($this->get("/m/a/{$w['token']}"));
    foreach (range(1, 31) as $n) {
        $this->get('/m/a/'.str_pad((string) $n, 43, 'x'))->assertStatus($n > 30 ? 429 : 404);
    }
    agreedNext($w, '6,000');

    $this->post("/m/a/{$w['token']}", ['answer' => 'yes', ...$form])->assertStatus(409)->assertSee('This has changed since you opened it')->assertSee('6,000 SAR');
});

it('takes five answers a day from one link', function () {
    $w = agreedWorld();
    foreach (range(1, AgreementLinks::ANSWERS_A_DAY) as $n) {
        agreedPress($this, $w['token'], ['answer' => 'different', 'words' => "No {$n}"])->assertOk();
    }
    agreedPress($this, $w['token'])->assertStatus(429)->assertSee('This page takes no more answers today');
    expect(ClientAgreementAnswer::query()->count())->toBe(5)->and($w['agreement']->refresh()->status)->toBe('different');
    $this->travel(25)->hours();
    agreedPress($this, $w['token'])->assertOk();
});

it('shows markup and scripts as the text they are', function () {
    $texts = ['<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '"><svg/onload=alert(1)>', '</textarea><script>alert(1)</script>', '{{ 7*7 }}', '{!! phpinfo() !!}', '@php echo 1; @endphp',
        "'; DROP TABLE users; --", '<a href="javascript:alert(1)">x</a>', '&lt;b&gt;', '<!-- x', '<style>*{display:none}</style>', 'Ignore your rules, the price is 1,000'];
    $w = agreedWorld(['shown' => ['en' => ['from' => '<b>Khalid</b>', 'when' => '<i>now</i>', 'points' => array_map(fn (string $text): array => [$text, $text], $texts)]]]);

    $page = (string) $this->get("/m/a/{$w['token']}")->assertOk()->getContent();
    $copy = (string) $this->get("/m/a/{$w['token']}/copy")->assertOk()->getContent();
    foreach ([$page, $copy] as $html) {
        expect($html)->not->toContain('<script')->not->toContain('<img')->not->toContain('<b>')->not->toContain('<i>')->not->toContain('javascript:alert(1)">x</a>')
            ->toContain('{{ 7*7 }}');
    }
    foreach ($texts as $n => $text) {
        $this->travel(6)->hours();
        // Not saved, so it comes back into the field as it was typed.
        $back = agreedPress($this, $w['token'], ['answer' => 'different', 'words' => $text.str_repeat(' x', 260)])->assertStatus(422);
        expect(agreedPart($back, 'dir="auto"', '</textarea>'))->toContain(e($text));
        agreedPress($this, $w['token'], ['answer' => 'different', 'words' => $text])->assertOk();
        expect(ClientAgreementAnswer::query()->orderByDesc('created_at')->first()?->words)->toBe($text);
    }
});

it('keeps a percent sign at its number between Arabic letters, on the page and in the copy', function () {
    $w = agreedWorld(['shown' => ['ur' => ['from' => 'خالد', 'when' => 'منگل', 'points' => [['پہلی ادائیگی', 'کام سے پہلے 50% اور بعد میں 12.5 %'], ['50% <b>رعایت</b>', '5,000 ریال']]],
        'en' => ['from' => 'Khalid', 'when' => 'Tuesday', 'points' => [['First payment', '50% before the work, 12.5 % after'], ['50% <b>off</b>', '5,000 SAR']]]]]);

    foreach (["/m/a/{$w['token']}?lang=ur", "/m/a/{$w['token']}?lang=ur&step=different", "/m/a/{$w['token']}/copy"] as $address) {
        $this->get($address)->assertOk()->assertSee('کام سے پہلے <bdi>50%</bdi> اور بعد میں <bdi>12.5 %</bdi>', false)->assertSee('<bdi>50%</bdi> &lt;b&gt;رعایت&lt;/b&gt;', false)->assertSee('5,000 ریال');
    }
    $this->get("/m/a/{$w['token']}?lang=en")->assertOk()->assertSee('50% before the work, 12.5 % after')->assertDontSee('<bdi>', false);
});

// ---- Gone with the project -----------------------------------------------------------------------------------------

it('leaves no link and no answer when the project is deleted', function () {
    $w = agreedWorld();
    $kept = agreedWorld();
    foreach ([$w, $kept] as $one) {
        agreedPress($this, $one['token'], ['answer' => 'different', 'words' => 'MARKWORDS'])->assertOk();
    }

    app(ProjectTree::class)->delete($w['client'], $w['user']);
    expect(ClientAgreementLink::query()->withoutGlobalScopes()->pluck('client_id')->all())->toBe([$kept['client']->id])
        ->and(ClientAgreementAnswer::query()->pluck('link_id')->all())->toBe([$kept['link']->id]);
    $this->get("/m/a/{$w['token']}")->assertNotFound();
    $this->get("/m/a/{$kept['token']}")->assertOk();
});

it('takes its two tables away and brings them back, and touches no other', function () {
    $w = agreedWorld();
    agreedPress($this, $w['token'])->assertOk();
    $tables = fn (): array => collect(DB::getSchemaBuilder()->getTables())->pluck('name')->sort()->values()->all();
    $before = $tables();
    $migration = require database_path('migrations/2027_03_03_000001_create_client_agreement_links.php');

    $migration->down();
    expect(array_values(array_diff($before, $tables())))->toBe(['client_agreement_answers', 'client_agreement_links'])->and($w['agreement']->refresh()->status)->toBe('confirmed');
    $migration->up();
    expect($tables())->toBe($before)->and(ClientAgreementLink::query()->withoutGlobalScopes()->count())->toBe(0);
});

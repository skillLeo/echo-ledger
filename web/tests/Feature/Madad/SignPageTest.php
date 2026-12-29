<?php

declare(strict_types=1);

use App\Mail\PageAfterCallMail;
use App\Mail\SignCodeMail;
use App\Models\ClientAgreementCode;
use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementSignature;
use App\Models\ClientAgreementSigning;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Signing\Between;
use App\Services\Madad\Signing\Signatures;
use App\Services\Madad\Signing\SignWords;
use App\Services\Madad\Signing\StandardSentences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/sign_world.php';

/*
| An agreement to sign (docs/MADAD_API.md, AG-11), through its real addresses: stories P29 to P31 and what can go wrong. Invented
| people and words only, and no email goes out.
*/

beforeEach(fn () => signOpen());

// ---- P29: Khalid signs first, then James ------------------------------------------------------------------------------

it('is made from the confirmed page, signed by Khalid, then by James with the code', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    expect($w['door']->page($id)->state())->toBe(State::Sent)->and(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent']);

    $digits = signCode($token);
    expect($digits)->toMatch('/^\d{6}$/');
    signOther($token, signPress($token, $digits))->assertRedirect("/m/a/{$token}?step=done");

    $page = $w['door']->page($id);
    expect($page->state())->toBe(State::Signed)->and(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent', 'james signed']);
    $signed = Signatures::of($page);
    expect($signed['khalid']->how)->toBe('signed in')->and($signed['khalid']->to)->toBeNull()
        ->and($signed['james']->how)->toBe('code')->and($signed['james']->to)->toBe('j•••@h•••.example')
        ->and($signed['james']->name)->toBe('James Carter')->and($signed['james']->hand->isDrawn())->toBeTrue();
    $owner = signGet($w, $id)->assertOk()->assertSee('Signed by both');
    $happened = array_map(static fn ($one): string => (string) preg_replace('/[\x{2068}\x{2069}]/u', '', (string) $one->firstChild?->textContent), iterator_to_array(pageDocument($owner)->querySelectorAll('.happened li span')));
    expect($happened)->toBe(['You signed version 1', 'You sent version 1', 'James Carter signed']);
    auth()->forgetGuards();
    pageGet($token)->assertOk();
});

it('keeps every line of the confirmed page and adds only the names and the standard sentences', function () {
    $w = signWorld();
    $id = signMade($w);
    $was = $w['door']->page($w['page'])->agreedBody()['points'];
    $is = $w['door']->page($id)->body()['points'];
    $isFromPage = static fn (array $line): bool => ! str_starts_with($line['id'], 'sign-');
    expect(array_values(array_filter($is, $isFromPage)))->toEqual(array_values(array_filter($was, static fn (array $line): bool => $line['group'] !== 'open')))
        ->and(array_values(array_column(array_filter($is, static fn (array $line): bool => ! $isFromPage($line)), 'id')))->toBe(['sign-between', 'sign-changes', 'sign-proof']);
    $between = array_column($is, null, 'id')['sign-between']['text'];
    expect($between['en'])->toBe('Between: Khalid Al Amri, Al Amri Studio, Riyadh; James Carter, Harbor Foods, London');
    // The confirmed page itself is as it was.
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('cannot be sent before Khalid signed, nor signed by James before that', function () {
    $w = signWorld();
    signGet($w)->assertOk()->assertSee('Full name');
    signPost($w, ['do' => 'read', ...signTyped()])->assertOk()->assertSee('Sign the agreement');
    // Neither the form nor the paper saved anything.
    expect(ClientAgreementSigning::acrossPeople()->count())->toBe(0)->and(DB::table('client_agreements')->where('kind', 'agreement')->count())->toBe(0);
});

it('needs the code: without one, with a wrong one and with a yes nothing is signed', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, ''))->assertStatus(422)->assertSee('Please type the code from the email.');
    signOther($token, signPress($token, '123456'))->assertStatus(422)->assertSee('This code does not work.');
    pagePress($token, ['answer' => 'yes', 'name' => 'James Carter'])->assertStatus(422);
    expect(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent'])->and(ClientAgreementSignature::acrossPeople()->count())->toBe(1);
});

it('leads James from the page to the sheet, and only while there is something to sign', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $button = static function (string $query = '') use ($token): ?string {
        auth()->forgetGuards();
        $page = pageDocument(pageGet($token, $query)->assertOk());
        expect($page->querySelectorAll('button[value="yes"]')->length)->toBe(0);

        return $page->querySelector('#go a.main')?->getAttribute('href');
    };
    foreach (['en', 'ar'] as $language) {
        expect($button("?lang={$language}"))->toMatch("~/m/a/{$token}/sign\\?lang={$language}&seen=[0-9a-f]{16}$~");
    }
    pageGet($token, '/sign?lang=ar')->assertOk()->assertSee('dir="rtl"', false);

    madadFlag(InterfaceFlags::MD_SIGN, false);
    expect($button())->toBeNull();
    madadFlag(InterfaceFlags::MD_SIGN, true);
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    expect($button())->toBeNull();
});

it('shows no button to sign once the agreement is too old', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $this->travel(31)->days();
    $page = pageGet($token);
    expect($page->status())->toBe(200)->and((string) $page->getContent())->not->toContain('/sign?');
});

it('is locked once both signed: nobody changes, ends or answers it any more', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    $was = DB::table('client_agreements')->where('id', $id)->orWhere('root_id', $id)->orderBy('id')->get()->toJson();
    foreach ([
        fn (Page $page, int $at) => $page->takeBack($at),
        fn (Page $page, int $at) => $page->close($at),
        fn (Page $page, int $at) => $page->sendNewVersion($page->body(), $page->standing(), $at),
        fn (Page $page, int $at) => $page->send($page->fingerprint(), $at),
    ] as $press) {
        expect(fn () => $w['door']->press($id, $press))->toThrow(Refused::class);
    }
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first']);
    signPost($w, ['do' => 'sign', 'seen' => $w['door']->page($id)->fingerprint(), 'form' => str_repeat('b', 32), 'office' => 'no', 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'], $id)->assertStatus(303);
    signPost($w, ['do' => 'mail', 'mail' => 'other@harbor.example'], $id)->assertStatus(409);
    expect(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent', 'james signed'])->and($w['door']->page($id)->state())->toBe(State::Signed)
        ->and(DB::table('client_agreements')->where('id', $id)->orWhere('root_id', $id)->orderBy('id')->get()->toJson())->toBe($was)
        ->and(ClientAgreementSignature::acrossPeople()->count())->toBe(2)->and(signing($id)->mail)->toBe('james@harbor.example');
});

// ---- P30: a change, and both sign again -------------------------------------------------------------------------------

it('needs both signatures again after a change', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $old = signCode($token);
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();
    $w['door']->press($id, function (Page $page, int $at): void {
        $body = $page->body();
        $body['points'][] = ['id' => 'talk', 'group' => 'tasks', 'who' => 'khalid', 'text' => ['en' => 'Khalid shows the first design.']];
        $page->sendNewVersion($body, $page->standing(), $at);
    });
    expect($w['door']->page($id)->state())->toBe(State::Draft)
        ->and(fn () => $w['door']->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at)))->toThrow(Refused::class, 'sign first');
    // James sees nothing while it waits for Khalid.
    pageGet($token, '/sign')->assertNotFound();

    $read = signGet($w, $id)->assertOk()->assertSee('Version')->assertSee('please sign again')->assertSee('Changed in version');
    signPost($w, ['do' => 'sign', ...signForm($read), 'office' => 'no', 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'], $id)->assertStatus(303);
    $w['door']->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    // The code of version 1 opens nothing in version 2.
    signOther($token, signPress($token, $old))->assertStatus(422)->assertSee('This code does not work.');
    $this->travel(61)->seconds();
    signOther($token, signPress($token, signCode($token), ['way' => 'type', 'drawn' => '', 'letters' => 'James Carter']))->assertStatus(303);
    $page = $w['door']->page($id);
    expect($page->state())->toBe(State::Signed)->and($page->version())->toBe(2)
        ->and(array_map(static fn ($one): int => $one->version, Signatures::of($page)))->toBe(['khalid' => 2, 'james' => 2])
        ->and(ClientAgreementSignature::acrossPeople()->count())->toBe(3);
});

// ---- P31: a summary needs no signature --------------------------------------------------------------------------------

it('leaves a summary alone: it cannot be signed, only confirmed', function () {
    $w = pageWorld();
    $token = pageLink($w);
    pageGet($token, '/sign')->assertNotFound();
    signGet($w)->assertNotFound();
    pagePress($token, ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
    pageGet($token, '/sign')->assertNotFound();
});

// ---- The code ---------------------------------------------------------------------------------------------------------

it('stops after five wrong tries, also for the right code', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $right = signCode($token);
    $wrong = $right === '000000' ? '000001' : '000000';
    foreach (range(1, 5) as $n) {
        signOther($token, signPress($token, $wrong))->assertStatus(422);
        expect(ClientAgreementCode::acrossPeople()->sole()->tries)->toBe($n);
    }
    signOther($token, signPress($token, $right))->assertStatus(422)->assertSee('This code does not work.');
    expect($w['door']->page($id)->state())->not->toBe(State::Signed);
});

it('takes the right code on the fifth try and until the last second of ten minutes', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $right = signCode($token);
    foreach (range(1, 4) as $n) {
        signOther($token, signPress($token, $right === '000000' ? '000001' : '000000'))->assertStatus(422);
    }
    $this->travel(599)->seconds();
    signOther($token, signPress($token, substr($right, 0, 3).' '.strtr(substr($right, 3), ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩'])))->assertStatus(303);
    expect($w['door']->page($id)->state())->toBe(State::Signed);
});

it('gives a wrong, an old, a used and a never sent code the same answer', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $says = static fn (string $digits): array => [($answer = signOther($token, signPress($token, $digits)))->status(), Str::match('/id="note">([^<]+)</', (string) $answer->getContent())];
    $never = $says('111111');
    $right = signCode($token);
    $wrong = $says($right === '111111' ? '222222' : '111111');
    $this->travel(600)->seconds();
    $old = $says($right);
    $next = signCode($token);
    $replaced = $says($right === $next ? '333333' : $right);
    ClientAgreementCode::acrossPeople()->orderByDesc('id')->first()->update(['used_at' => now()]);
    $used = $says($next);
    expect([$never, $wrong, $old, $replaced, $used])->each->toBe([422, 'This code does not work. Check it, or ask for a new one.']);
});

it('sends the code only to the address that Khalid gave, whatever James types', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    signOther($token, ['do' => 'code', ...signSheet($token), 'mail' => 'thief@else.example', 'email' => 'thief@else.example', 'to' => 'thief@else.example'])->assertOk();
    Mail::assertSentCount(1);
    Mail::assertSent(SignCodeMail::class, fn (SignCodeMail $mail): bool => $mail->hasTo('james@harbor.example') && count($mail->to) === 1 && $mail->cc === [] && $mail->bcc === []);
});

it('stops the old code when Khalid gives another address', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $old = signCode($token);
    signPost($w, ['do' => 'mail', 'mail' => 'james.carter@harbor.example'], $id)->assertStatus(303);
    signOther($token, signPress($token, $old))->assertStatus(422)->assertSee('This code does not work.');
    // Not a second email to the old one: the new address gets its own at once.
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    Mail::assertSent(SignCodeMail::class, fn (SignCodeMail $mail): bool => $mail->hasTo('james.carter@harbor.example'));
});

it('never takes the address of Khalid himself for the code of James', function (string $own) {
    $w = signWorld(user: User::factory()->create(['email' => 'khalid@studio.example']));
    signPost($w, ['do' => 'read', ...signTyped(['mail' => $own])])->assertStatus(422)->assertSee('This is your own address.');
    ['agreement' => $id] = signSent($w);
    signPost($w, ['do' => 'mail', 'mail' => $own], $id)->assertStatus(422);
    expect(signing($id)->mail)->toBe('james@harbor.example');
})->with(['khalid@studio.example', 'Khalid@Studio.example', 'khalid+james@studio.example']);

it('knows that Gmail has one mailbox for many ways to write it', function (string $own) {
    $w = signWorld(user: User::factory()->create(['email' => 'khalid.amri@gmail.com']));
    signPost($w, ['do' => 'read', ...signTyped(['mail' => $own])])->assertStatus(422)->assertSee('This is your own address.');
    // A dot is another mailbox everywhere else.
    signPost($w, ['do' => 'read', ...signTyped(['mail' => 'khalid.amri@studio.example'])])->assertOk();
})->with(['khalidamri@gmail.com', 'k.halid.amri@gmail.com', 'khalid.amri@googlemail.com', 'KhalidAmri+x@GoogleMail.com']);

it('sends one email for two presses, and at most ten in a day', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    signCode($token);
    signCode($token);
    Mail::assertSentCount(1);
    foreach (range(2, 10) as $n) {
        $this->travel(61)->seconds();
        signCode($token);
    }
    $this->travel(61)->seconds();
    signOther($token, ['do' => 'code', ...signSheet($token)])->assertStatus(429)->assertSee('enough codes for today');
    Mail::assertSentCount(10);
});

it('leaves the code and the address nowhere: not in the database, a log, an error, a bell, a title or an address', function () {
    Exceptions::fake();
    Log::spy();
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $answer = signOther($token, ['do' => 'code', ...signSheet($token)])->assertOk();
    $digits = signLastCode();
    expect((string) $answer->getContent())->not->toContain($digits)->not->toContain('james@harbor.example')->toContain('j•••@h•••.example');
    $wrong = signOther($token, signPress($token, $digits, ['name' => '']))->assertStatus(422);
    expect(preg_match('/(?<!\d)'.$digits.'(?!\d)/', strip_tags((string) $wrong->getContent())))->toBe(0)->and((string) $wrong->getContent())->not->toContain('value="'.$digits.'"');
    signOther($token, signPress($token, $digits))->assertStatus(303);

    $rows = '';
    foreach (['client_agreement_codes', 'client_agreement_signings', 'client_agreement_signatures', 'client_agreement_events', 'client_agreement_links', 'client_agreements', 'notifications', 'jobs', 'failed_jobs', 'cache'] as $table) {
        $rows .= json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    expect(DB::table('notifications')->count())->toBeGreaterThan(0);
    expect($rows)->not->toContain('james@harbor.example')->and($rows)->not->toContain('"'.$digits.'"')
        ->and(ClientAgreementCode::acrossPeople()->get()->every(fn (ClientAgreementCode $code): bool => ! str_contains(json_encode($code->getAttributes(), JSON_THROW_ON_ERROR), '"'.$digits.'"')))->toBeTrue();
    $mail = Mail::sent(SignCodeMail::class)->last();
    expect($mail->envelope()->subject)->toBe('Your code to sign')->and($mail->render())->toContain($digits)->not->toContain('Khalid')->not->toContain('5,000');
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level, fn (mixed ...$said): bool => str_contains(json_encode($said) ?: '', $digits) || str_contains(json_encode($said) ?: '', 'harbor.example'));
    }
    Exceptions::assertNothingReported();
});

it('says so when the email does not go out, and nothing of the address stands in the error', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $sheet = signSheet($token);
    Exceptions::fake();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('550 james@harbor.example unknown'));
    signOther($token, ['do' => 'code', ...$sheet])->assertStatus(422)->assertSee('The email did not go out.');
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains($e->getMessage(), 'harbor'));
    expect(ClientAgreementCode::acrossPeople()->sole()->ends_at->isFuture())->toBeFalse();
});

// ---- Twice, too late, in the wrong order, somebody else ---------------------------------------------------------------

it('makes one agreement from two presses and from two windows', function () {
    $w = signWorld();
    [$one, $two] = [signPost($w, ['do' => 'read', ...signTyped()]), signPost($w, ['do' => 'read', ...signTyped()])];
    $sign = static fn ($read) => signPost($w, ['do' => 'sign', ...signTyped(), ...signForm($read), 'office' => 'no', 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE])->assertStatus(303)->headers->get('Location');
    expect([$sign($one), $sign($one), $sign($two)])->each->toBe($sign($two))
        ->and(ClientAgreementSigning::acrossPeople()->count())->toBe(1)->and(ClientAgreementSignature::acrossPeople()->count())->toBe(1);
});

it('is one signature when James presses twice, also with a form of its own', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    $other = signPress($token, $press['digits']);
    foreach ([$press, $press, $other] as $one) {
        signOther($token, $one)->assertStatus(303);
    }
    expect(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent', 'james signed'])->and(ClientAgreementSignature::acrossPeople()->count())->toBe(2);
});

it('signs nothing that changed, ended or got too old while James was reading', function (Closure $meanwhile) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    $meanwhile->call($this, $w, $id);
    $answer = signOther($token, $press);
    expect($answer->status())->toBeIn([303, 404])->and(signEvents($w, $id))->not->toContain('james signed')->and(ClientAgreementSignature::acrossPeople()->where('person', 'james')->count())->toBe(0);
})->with([
    'taken back' => function (array $w, string $id): void {
        $w['door']->press($id, fn (Page $page, int $at) => $page->takeBack($at));
    },
    'closed' => function (array $w, string $id): void {
        $w['door']->press($id, fn (Page $page, int $at) => $page->close($at));
    },
    'more than 30 days' => function (array $w, string $id): void {
        $this->travel(31)->days();
    },
]);

// Somebody signs a changed text without being told: the worst a signature can do. So the text they read is compared before anything else.
it('leads James back to the page when the text changed, whatever he presses on the old sheet', function (array $with, array $server = []) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $old = signPress($token, signCode($token));
    signNewVersion($w, $id, signDearer(...));
    $this->travel(61)->seconds();
    $mails = Mail::sent(SignCodeMail::class)->count();

    $answer = signOther($token, [...$old, ...$with], $server)->assertStatus(303);
    expect($answer->headers->get('Location'))->toContain('seen='.substr($old['fingerprint'], 0, 16))
        ->and(Mail::sent(SignCodeMail::class)->count())->toBe($mails)
        ->and(signEvents($w, $id))->not->toContain('james signed')
        ->and(ClientAgreementSignature::acrossPeople()->where('person', 'james')->count())->toBe(0);
    // He reads that it changed and what: the old price, the new one, and the task that came to it.
    $page = $this->get((string) $answer->headers->get('Location'))->assertOk()->assertSee('This has changed since you opened it.');
    $news = implode(' ', array_map(static fn ($one): string => (string) $one->textContent, iterator_to_array(pageDocument($page)->querySelectorAll('.marks li'))));
    expect($news)->toContain('5,000')->toContain('9,000')->toContain('James writes all the texts.');
})->with([
    'a code' => [['do' => 'code']],
    'a signature' => [[]],
    'without the tick' => [['tick' => '']],
    'without a name' => [['name' => '']],
    'without a signature' => [['way' => 'draw', 'drawn' => '']],
    'a wrong code' => [['digits' => '000000']],
    'from another website' => [[], ['HTTP_SEC_FETCH_SITE' => 'cross-site']],
]);

it('opens the sheet only for the text that James has read', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $button = static fn (string $token): string => (string) pageDocument(pageGet($token)->assertOk())->querySelector('#go a.main')?->getAttribute('href');
    $first = $button($token);
    $this->get($first)->assertOk()->assertSee('Sign here');
    pagePress($token, ['answer' => 'opened']);
    signNewVersion($w, $id, signDearer(...));
    // The button of the page he read before, and the bare address: both lead to what is new.
    foreach ([$first, "/m/a/{$token}/sign", "/m/a/{$token}/sign?seen=x"] as $address) {
        $to = $this->get($address)->assertStatus(303)->headers->get('Location');
        $this->get((string) $to)->assertOk()->assertSee('9,000')->assertSee('James writes all the texts.');
    }
    // Now he has read it.
    $this->get($button($token))->assertOk()->assertSee('Sign here')->assertSee('9,000');
});

it('counts a signature only for exactly this text', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    signOther($token, [...$press, 'fingerprint' => str_repeat('a', 64)])->assertStatus(303);
    expect(signEvents($w, $id))->not->toContain('james signed');
    // The code was not used up by it.
    signOther($token, $press)->assertStatus(303);
    expect($w['door']->page($id)->state())->toBe(State::Signed);
});

it('does not let Khalid sign for James in his own browser, nor another website send the form', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    signOther($token, $press, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->assertStatus(422);
    expect(signEvents($w, $id))->not->toContain('james signed');
});

it('asks for a name, a tick and a signature before it looks at the code', function (array $with) {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $digits = signCode($token);
    signOther($token, [...signPress($token, '999999'), ...$with])->assertStatus(422);
    expect(ClientAgreementCode::acrossPeople()->sole()->tries)->toBe(0);
    signOther($token, signPress($token, $digits))->assertStatus(303);
})->with([[['tick' => '']], [['name' => '  ']], [['drawn' => '']], [['drawn' => '[[[1,1],[2,2]]]']], [['drawn' => '[[["<svg>",1]]]']], [['way' => 'type', 'letters' => '7']]]);

it('asks Khalid for what is missing and guesses nothing', function (array $typed, string $says) {
    $w = signWorld();
    signPost($w, ['do' => 'read', ...array_replace_recursive(signTyped(), $typed)])->assertStatus(422)->assertSee($says);
    expect(ClientAgreementSigning::acrossPeople()->count())->toBe(0);
})->with([
    [['p' => ['james' => ['name' => '']]], 'Please write the full name.'],
    [['p' => ['khalid' => ['city' => ' ']]], 'Please write the city.'],
    [['mail' => 'not an address'], 'Please write an email address that works.'],
    [['own' => 'The price is 9,000 SAR.'], 'There is a price, a percent or a day in this text.'],
    [['own' => 'This agreement is legally binding.'], 'Ask a lawyer for such a sentence.'],
]);

it('asks for the names again when a form comes without them or with something else in their place', function (mixed $people, string $says = 'Please write the full name.') {
    $w = signWorld();
    signPost($w, ['do' => 'read', 'mail' => 'james@harbor.example', ...($people === null ? [] : ['p' => $people])])->assertStatus(422)->assertSee($says);
    signPost($w, ['do' => 'edit', ...($people === null ? [] : ['p' => $people])])->assertOk()->assertSee('Full name');
})->with([[null], ['James'], [['james' => 'James']], [['khalid' => ['name' => ['Khalid']]], 'This text is too long.']]);

it('puts no name into the form that was not typed', function () {
    $w = signWorld();
    $page = signGet($w)->assertOk();
    foreach (pageDocument($page)->querySelectorAll('input[type="text"], input[type="email"], textarea') as $field) {
        expect((string) $field->getAttribute('value').$field->textContent)->toBe('');
    }
});

// ---- What nobody signs here -------------------------------------------------------------------------------------------

it('asks its owner each time whether it is for an official office, and saves nothing on a yes', function (string $language, string $own, string $question) {
    $w = signWorld();
    $typed = ['do' => 'read', ...signTyped(['own' => $own])];
    $read = $this->actingAs($w['user'])->post("/madad/pages/{$w['page']}/sign?lang={$language}", $typed)->assertOk()->assertSee($question);
    // Nothing is chosen for them, and the line that sounds like it stands beside the question.
    $document = pageDocument($read);
    expect($document->querySelectorAll('input[name="office"]')->length)->toBe(2)->and($document->querySelectorAll('input[name="office"][checked]')->length)->toBe(0)
        ->and($document->querySelector('.office')?->textContent)->toContain($own);

    $sign = fn (array $with) => $this->actingAs($w['user'])->post("/madad/pages/{$w['page']}/sign?lang={$language}", [...$typed, ...signForm($read), 'do' => 'sign', 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE, ...$with]);
    // What was ticked before is not lost with it.
    expect(pageDocument($sign([])->assertStatus(422)->assertSee($question))->querySelectorAll('input[name="tick"][checked]')->length)->toBe(1);
    $sign(['office' => 'maybe'])->assertStatus(422)->assertSee($question);
    $sign(['office' => 'yes'])->assertOk()->assertSee(SignWords::say($language, 'stop_office'))->assertDontSee('name="drawn"', false);
    expect(ClientAgreementSigning::acrossPeople()->count())->toBe(0)->and(ClientAgreementSignature::acrossPeople()->count())->toBe(0);
})->with([
    'en house' => ['en', 'We sell you the house on the hill.', 'Is this about a house or land'],
    'en family' => ['en', 'After the divorce the children stay with me.', 'Is this about a house or land'],
    'en will' => ['en', 'When I die, my brother gets the shop.', 'Is this about a house or land'],
    'en attorney' => ['en', 'You sign for me at the bank.', 'Is this about a house or land'],
    'en cheque' => ['en', 'I give you a cheque until then.', 'Is this about a house or land'],
    'ar land' => ['ar', 'قطعة الأرض خلف المحل تصبح لك.', 'هل يتعلق هذا ببيت أو أرض'],
    'ar will' => ['ar', 'بعد وفاتي يكون المحل لأخي.', 'هل يتعلق هذا ببيت أو أرض'],
    'ar attorney' => ['ar', 'توقع عني في البنك بموجب وكالة شرعية.', 'هل يتعلق هذا ببيت أو أرض'],
    'ur house' => ['ur', 'آخری قسط کے بعد فلیٹ آپ کے نام ہو جائے گا۔', 'کیا یہ مکان یا زمین'],
    'ur family' => ['ur', 'طلاق کے بعد بچے میرے پاس رہیں گے۔', 'کیا یہ مکان یا زمین'],
    'ur attorney' => ['ur', 'آپ کے پاس میرا مختار نامہ ہوگا۔', 'کیا یہ مکان یا زمین'],
]);

it('asks also where no word of it is known', function (string $own) {
    $w = signWorld();
    $read = signPost($w, ['do' => 'read', ...signTyped(['own' => $own])])->assertOk()->assertSee('Is this about a house or land')->assertDontSee('This sounds like it');
    signPost($w, ['do' => 'sign', ...signTyped(['own' => $own]), ...signForm($read), 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE, 'office' => 'yes'])->assertOk()->assertSee('official office');
    expect(ClientAgreementSigning::acrossPeople()->count())->toBe(0);
})->with(['The farm behind the river is yours from March.', 'My brother gets the shop when I am gone.']);

it('says that it sounded like one in the call', function () {
    $w = signWorld();
    $w['transcript']->update(['segments' => [['speaker' => 'A', 'text' => 'I want to sell the house next year.', 'start' => 1, 'end' => 2]]]);
    signGet($w)->assertOk()->assertSee('Full name');
    signPost($w, ['do' => 'read', ...signTyped()])->assertOk()->assertSee('It sounded like it in your call.');
    expect(signMade($w))->not->toBe('');
});

it('asks again for a second version, and stops it on a yes', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $w['door']->press($id, function (Page $page, int $at): void {
        $body = $page->body();
        $body['points'][] = ['id' => 'more', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => 'James gives Khalid the villa.']];
        $page->sendNewVersion($body, $page->standing(), $at);
    });
    $open = signGet($w, $id)->assertOk()->assertSee('Is this about a house or land')->assertSee('James gives Khalid the villa.');
    $press = ['do' => 'sign', ...signForm($open), 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'];
    signPost($w, $press, $id)->assertStatus(422);
    signPost($w, ['office' => 'yes'] + $press, $id)->assertOk()->assertSee('official office');
    expect($w['door']->page($id)->state())->toBe(State::Draft)->and(ClientAgreementSignature::acrossPeople()->count())->toBe(1);
    auth()->forgetGuards();
    pageGet($token, '/sign')->assertNotFound();

    signPost($w, ['office' => 'no'] + $press, $id)->assertStatus(303);
    expect(ClientAgreementSignature::acrossPeople()->count())->toBe(2);
});

it('is never stopped by a name', function (string $company) {
    $w = signWorld();
    $called = fn (string $person): array => ['p' => array_replace_recursive(signTyped()['p'], [$person => ['company' => $company]])];
    signPost($w, ['do' => 'read', ...signTyped($called('james'))])->assertOk()->assertSee($company)->assertDontSee('This sounds like it');

    $id = signMade($w, $called('khalid'));
    expect(json_encode($w['door']->page($id)->body(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain($company)
        ->and($w['door']->page($id)->state()->isAgreed())->toBeFalse();
})->with(['Al Noor Real Estate', 'Home Design LLC', 'شركة النور العقارية', 'Two Dollars Shop', '50 Percent Studio', 'Will & Sons Property', 'النور لأرض الأحلام', 'گھر ڈیزائن']);

it('takes everyday sentences without a word about an office', function (string $own) {
    $w = signWorld();
    signPost($w, ['do' => 'read', ...signTyped(['own' => $own])])->assertOk()->assertSee('Is this about a house or land');
    expect(signMade($w, ['own' => $own]))->not->toBe('');
})->with(['We check for mistakes on Monday.', 'The home page comes first.', 'The registry of names stays with you.']);

it('can be taken back before it is sent, and a new one is made with the right name', function () {
    $w = signWorld();
    $id = signMade($w, ['p' => array_replace_recursive(signTyped()['p'], ['james' => ['name' => 'James Karter']])]);
    $page = pageDocument(signGet($w, $id)->assertOk());
    expect($page->querySelector('button[name="do"][value="take_back"]'))->not->toBeNull();
    $seen = $w['door']->page($id)->standing();

    signPost($w, ['do' => 'take_back', 'seen' => str_repeat('a', 64)], $id)->assertStatus(409);
    expect($w['door']->page($id)->state())->toBe(State::Draft);
    signPost($w, ['do' => 'take_back', 'seen' => $seen], $id)->assertRedirect("/madad/pages/{$w['page']}/sign");
    expect($w['door']->page($id)->state())->toBe(State::TakenBack)->and(PageRows::broken())->toBe([])->and(ClientAgreementLink::acrossPeople()->where('agreement_id', $id)->count())->toBe(0);
    signGet($w)->assertOk()->assertSee('You took the agreement back.')->assertSee('Full name');
    signGet($w, $id)->assertOk()->assertSee('This agreement has ended');
    // Pressed twice, it is taken back once. Then it cannot be sent or signed.
    signPost($w, ['do' => 'take_back', 'seen' => $seen], $id)->assertRedirect("/madad/pages/{$w['page']}/sign");
    expect(signEvents($w, $id))->toBe(['khalid signed', 'khalid page taken back']);
    expect(fn () => $w['door']->press($id, fn (Page $now, int $at) => $now->send($now->fingerprint(), $at)))->toThrow(Refused::class);

    $new = signMade($w);
    expect($new)->not->toBe($id)->and(json_encode($w['door']->page($new)->body()))->toContain('James Carter, Harbor')->not->toContain('Karter');
});

it('can be changed or taken back while a new version waits for its signature', function (bool $isSigned) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $agreement = ['page' => $id] + $w;
    $w['door']->press($id, fn (Page $page, int $at) => $page->sendNewVersion(signDearer($page->body()), $page->standing(), $at));
    if ($isSigned) {
        signPost($w, ['do' => 'sign', ...signForm(signGet($w, $id)->assertOk()), 'office' => 'no', 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'], $id)->assertStatus(303);
    }
    $step = fn (TestResponse $page): ?string => pageDocument($page->assertOk())->querySelector('.steps [aria-current="step"] span')?->textContent;
    $to = pageDocument(signGet($w, $id)->assertOk())->querySelector('a[href*="show=change"]')?->getAttribute('href');
    expect($to)->toContain("/madad/pages/{$id}/answer")
        // It is not sent, so nobody waits for James: both pages show the same step.
        ->and($step($this->actingAs($w['user'])->get($to)))->toBe($isSigned ? 'Send' : 'Check')->toBe($step(signGet($w, $id)));

    // Another change makes version 3, which needs his signature too. James still reads nothing of it.
    $at = array_find_key($w['door']->page($id)->body()['points'], fn (array $line): bool => ($line['value']['money'] ?? null) === 900_000);
    $list = answerPress($agreement, answerPress($agreement, $this->actingAs($w['user'])->get($to)->assertOk(), "line:{$at}")->assertOk(), "put:{$at}", ['f[money]' => '4,700'])->assertOk();
    answerPress($agreement, $list, 'send_new')->assertOk()->assertSee('4,700 SAR')->assertSee('name="tick"', false);
    expect($w['door']->page($id)->version())->toBe(3)->and($w['door']->page($id)->state())->toBe(State::Draft)->and(PageRows::broken())->toBe([]);
    auth()->forgetGuards();
    pageGet($token)->assertNotFound();

    // Without that wish the page of the answer still leads to the signature.
    answerGet($agreement)->assertRedirect("/madad/pages/{$id}/sign");
    signPost($w, ['do' => 'take_back', 'seen' => $w['door']->page($id)->standing()], $id)->assertRedirect("/madad/pages/{$w['page']}/sign");
    expect($w['door']->page($id)->state())->toBe(State::TakenBack)->and(PageRows::broken())->toBe([]);
})->with(['not signed yet' => false, 'signed and not sent' => true]);

it('has a way out when a new version belongs to an official office', function () {
    $w = signWorld();
    ['agreement' => $id] = signSent($w);
    $w['door']->press($id, fn (Page $page, int $at) => $page->sendNewVersion(signDearer($page->body()), $page->standing(), $at));
    $stop = signPost($w, ['do' => 'sign', ...signForm(signGet($w, $id)->assertOk()), 'office' => 'yes', 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'], $id)->assertOk();

    expect(pageDocument($stop)->querySelector('button[name="do"][value="take_back"]'))->not->toBeNull();
    signPost($w, ['do' => 'take_back', 'seen' => Str::match('/id="take-back".*?name="seen" value="([0-9a-f]{64})"/s', (string) $stop->getContent())], $id)->assertStatus(303);
    expect($w['door']->page($id)->state())->toBe(State::TakenBack);
});

it('names the same two people in the text, on the sheet and in the signatures, whatever is asked for later', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $between = array_find_key($w['door']->page($id)->body()['points'], fn (array $line): bool => $line['id'] === Between::LINE);

    // Neither of them has a pen at the line of names, and it says what to do when one is wrong.
    $theirs = pageGet($token, '?step=change')->assertOk()->assertSee('Is a name wrong?');
    $own = answerGet(['page' => $id] + $w, '?show=change')->assertOk()->assertSee('Is a name wrong?');
    foreach ([$theirs, $own] as $page) {
        expect(pageDocument($page)->querySelector("button[name=\"do\"][value=\"line:{$between}\"]"))->toBeNull()
            ->and(pageDocument($page)->body->textContent)->toContain('Between');
    }
    auth()->forgetGuards();
    foreach ([['kind' => 'change', 'text' => ['en' => 'Between Khaled Al Omari and James Carver']], ['kind' => 'remove']] as $n => $change) {
        pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => json_encode([['id' => "c{$n}", 'why' => 'want', 'line' => Between::LINE, ...$change]])])->assertStatus(422);
    }
    expect($w['door']->page($id)->state()->isOut())->toBeTrue()->and($w['door']->page($id)->answerOf('james'))->toBeNull();
});

it('can be made again with the right name after James asked about it', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    pagePress($token, ['answer' => 'no', 'step' => 'question', 'reason' => Page::REASONS[2], 'name' => 'James Carter', 'words' => 'Is my name right?'])->assertOk();
    $agreement = ['page' => $id] + $w;
    answerPress($agreement, answerGet($agreement)->assertOk(), 'close')->assertOk();

    expect($w['door']->page($id)->state())->toBe(State::Closed)->and(signMade($w))->not->toBe($id);
});

it('tells its owner when the signature has another name than the agreement', function (string $name, bool $isTold) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, signCode($token), ['name' => $name]))->assertStatus(303);

    $page = signGet($w, $id)->assertOk()->assertSee('Signed by both')->assertDontSee('From the call');
    $isTold ? $page->assertSee('The name in the signature is') : $page->assertDontSee('The name in the signature is');
})->with(['the same' => ['James Carter', false], 'in small letters' => [' james  carter ', false], 'somebody else' => ['Someone Else', true]]);

it('says in its heading what the other person answered, and leads there first', function (array $press, string $heading) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    expect((string) pageDocument(signGet($w, $id))->querySelector('h1')?->textContent)->toContain('Waiting for the signature');
    auth()->forgetGuards();
    pagePress($token, $press)->assertOk();

    $page = pageDocument(signGet($w, $id)->assertOk()->assertDontSee('Waiting for the signature'));
    expect(preg_replace('/[\x{2066}-\x{2069}]/u', '', trim((string) $page->querySelector('h1')?->textContent)))->toBe($heading)
        ->and($page->querySelector('main .btn.main')?->getAttribute('href'))->toContain("/madad/pages/{$id}/answer");
})->with([
    'a change' => [['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => '[{"id":"c1","kind":"add","why":"want","line":{"group":"tasks","who":"james","text":{"en":"Sends the logo"}}}]'], 'James Carter asks for a change'],
    'a no' => [['answer' => 'no', 'name' => 'James Carter', 'reason' => 'more time'], 'James Carter said no'],
]);

// ---- The way through the screens: made from the confirmed page, sent, changed, signed again -----------------------------

it('offers the agreement on the page that both said yes to, and opens the one that is there', function () {
    $w = signWorld();
    $button = fn () => pageDocument(answerGet($w)->assertOk())->querySelector('.aside a[href$="/sign"]');
    expect($button()?->textContent)->toContain('Make an agreement to sign')->and($button()->getAttribute('href'))->toBe("/madad/pages/{$w['page']}/sign");
    $this->actingAs($w['user'])->get($button()->getAttribute('href'))->assertOk()->assertSee('Make an agreement to sign');

    $id = signMade($w);
    expect($button()?->textContent)->toContain('Open the agreement to sign');
    $this->actingAs($w['user'])->get($button()->getAttribute('href'))->assertRedirect("/madad/pages/{$id}/sign");
    expect(answerGet($w, '?lang=ur')->assertOk()->getContent())->toContain("/madad/pages/{$w['page']}/sign?lang=ur");
});

it('offers no agreement where none can be made', function (string $why) {
    $w = $why === 'two others' ? pageWorld('two', ['james', 'helen']) : signWorld();
    if ($why === 'two others') {
        foreach (['james', 'helen'] as $person) {
            pagePress(pageLink($w, $person), ['answer' => 'yes', 'name' => 'Invented'])->assertOk();
        }
    } else {
        madadFlag(InterfaceFlags::MD_SIGN, false);
    }

    answerGet($w)->assertOk()->assertDontSee('Make an agreement to sign')->assertDontSee('/sign"', false);
})->with(['two others', 'switch off']);

it('goes from a wish of James to a second version that both sign, only over the screens', function () {
    $w = signWorld();
    $id = signMade($w);
    $agreement = ['page' => $id] + $w;

    // Khalid sends it with the button of the page "Send".
    $send = $this->actingAs($w['user'])->get(pageDocument(signGet($w, $id)->assertSee('Send'))->querySelector('.acts a.main')->getAttribute('href'))->assertOk()->assertSee('must sign')->assertDontSee('must say yes');
    signSend($w, $send, $id, ['language' => 'en'])->assertStatus(303);
    $token = basename((string) app(PageLinks::class)->address(ClientAgreementLink::acrossPeople()->where('agreement_id', $id)->sole()));

    // James wants another price. The bell leads Khalid to it.
    auth()->forgetGuards();
    $line = array_find($w['door']->page($id)->body()['points'], fn (array $one): bool => ($one['value']['money'] ?? null) === 500_000);
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => json_encode([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => $line['id'], 'value' => ['money' => 450_000, 'unit' => 'SAR']]])])->assertOk();
    $bells = fn (): string => $w['user']->notifications()->get()->map(fn ($one): string => json_encode($one->data, JSON_UNESCAPED_SLASHES))->filter(fn (string $one): bool => str_contains($one, "pages/{$id}/answer"))->implode("\n");
    expect($bells())->toContain('An answer to your page: 1 change')->not->toContain('4,500')->not->toContain('James');

    // He answers it, and nothing goes to James before he signed the new version.
    signGet($w, $id)->assertOk()->assertSee('/madad/pages/'.$id.'/answer', false);
    $asked = answerGet($agreement)->assertOk()->assertSee('4,500 SAR')->assertSee('Next: sign version')->assertSee('needs both signatures again')->assertDontSee('says yes to it');
    $after = answerPress($agreement, $asked, 'reply', ['a['.answerIds($asked)[0].']' => 'accept'])->assertOk();
    expect($w['door']->page($id)->version())->toBe(2)->and($w['door']->page($id)->state())->toBe(State::Draft);
    $after->assertSee('name="seen"', false)->assertSee('4,500 SAR')->assertSee('stays shut until you send it');
    answerGet($agreement)->assertRedirect("/madad/pages/{$id}/sign");
    auth()->forgetGuards();
    pageGet($token)->assertNotFound()->assertDontSee('4,500 SAR');

    $signed = signPost($w, ['do' => 'sign', ...signForm($after), 'office' => 'no', 'tick' => '1', 'way' => 'type', 'letters' => 'Khalid Al Amri'], $id)->assertStatus(303);
    $send = $this->actingAs($w['user'])->get(pageDocument($this->get((string) $signed->headers->get('Location')))->querySelector('.acts a.main')->getAttribute('href'))->assertOk();
    signSend($w, $send, $id, ['language' => 'en'])->assertStatus(303);

    // James reads what is new on the same link and signs it with a code.
    auth()->forgetGuards();
    expect(pageDocument(pageGet($token)->assertOk())->querySelector('.marks li')?->textContent)->toContain('4,500 SAR');
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    $page = $w['door']->page($id);
    expect($page->state())->toBe(State::Signed)->and($page->version())->toBe(2)->and(Signatures::areWhole($page))->toBeTrue()
        ->and(array_count_values(array_column($page->events(), 'what')))->toMatchArray(['signed' => 3, 'sent' => 2, 'changes' => 1]);

    // The bell of the signature says that an answer came and leads to the signed agreement; a yes is not spoken of.
    expect($bells())->toContain('An answer came to your agreement')->not->toContain('igned')->not->toContain('James');
    answerGet($agreement)->assertRedirect("/madad/pages/{$id}/sign");
    signGet($w, $id)->assertOk()->assertSee('4,500 SAR')->assertSee('Signed');
});

it('lets Khalid change or take back an agreement that James has, and it needs his signature again', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $agreement = ['page' => $id] + $w;
    $open = answerGet($agreement)->assertOk()->assertSee('You signed version')->assertDontSee('said yes')->assertSee('Take the page back');
    expect(signGet($w, $id)->getContent())->toContain("/madad/pages/{$id}/answer");

    answerPress($agreement, $open, 'take_back')->assertOk()->assertSee('You took this page back');
    auth()->forgetGuards();
    signOther($token, ['do' => 'code'])->assertNotFound();
    expect($w['door']->page($id)->state())->toBe(State::TakenBack);
});

it('answers no agreement while its switch is off, and leaves the answer to a summary as it was', function () {
    $w = signWorld();
    ['agreement' => $id] = signSent($w);
    madadFlag(InterfaceFlags::MD_SIGN, false);

    answerGet(['page' => $id] + $w)->assertNotFound();
    answerSend(['page' => $id] + $w, ['do' => 'take_back'])->assertNotFound();
    answerGet($w)->assertOk()->assertSee('Both said yes');
    expect($w['door']->page($id)->state())->toBe(State::Sent);
});

it('calls it an agreement to sign wherever it goes, and never a summary', function (string $language, array $says, array $never) {
    $w = signWorld();
    $id = signMade($w);
    $page = $this->actingAs($w['user'])->get("/madad/pages/{$id}/send?lang={$language}")->assertOk();
    $text = html_entity_decode((string) $page->getContent());
    foreach ($says as $one) {
        expect($text)->toContain($one);
    }
    foreach ($never as $one) {
        expect($text)->not->toContain($one);
    }

    // The email and the card of the link: also in the language of the page.
    signSend($w, $page, $id, ['how' => 'email', 'email' => ['james' => 'james@harbor.example'], 'message' => ''])->assertStatus(303);
    Mail::assertQueued(PageAfterCallMail::class, function (PageAfterCallMail $mail) use ($never): bool {
        $html = html_entity_decode($mail->render());
        foreach ($never as $one) {
            expect($html.$mail->envelope()->subject)->not->toContain($one);
        }

        return $mail->kind === Kind::Agreement;
    });
    $card = Preview::of($w['door']->page($id), $language);
    expect($card['image'])->toEndWith("/images/page-preview-sign-{$language}.png")->and(implode(' ', $card))->toContain($says[0])
        ->and(public_path(Preview::picture(Kind::Agreement, $language)))->toBeFile();
})->with([
    'English' => ['en', ['agreement to sign', 'must sign', 'Signed by both'], ['ummary', 'say yes', 'says yes', 'Both agreed']],
    'Arabic' => ['ar', ['اتفاقية للتوقيع', 'التوقيع مطلوب', 'توقيع الطرفين'], ['ملخص', 'الموافقة مطلوبة', 'وافق الطرفان']],
    'Urdu' => ['ur', ['دستخط کے لیے معاہدہ', 'دستخط ضروری ہیں', 'دونوں کے دستخط'], ['خلاصہ', 'ہاں ضروری ہے', 'دونوں کی ہاں']],
]);

it('has every word of the send page for an agreement in three languages, beside one for a summary', function () {
    $words = require resource_path('views/madad/send/words-sign.php');
    $plain = require resource_path('views/madad/send/words.php');
    $names = fn (string $text): array => collect(Str::matchAll('/:[a-z]+/', $text))->sort()->values()->all();
    foreach (['ar', 'ur'] as $language) {
        expect(array_keys($words[$language]))->toBe(array_keys($words['en']));
    }
    foreach ($words as $language => $texts) {
        foreach ($texts as $key => $text) {
            expect($names($text))->toBe($names($words['en'][$key]), "{$language} {$key}")->and($plain[$language])->toHaveKey(Str::beforeLast($key, '_sign'));
        }
    }
    expect(json_encode($words, JSON_UNESCAPED_UNICODE))->not->toContain('delivered')->not->toContain('legal')->not->toContain('قانوني');
});

it('writes an email that waited since before there were agreements as one about a summary', function () {
    $class = new ReflectionClass(PageAfterCallMail::class);
    $old = $class->newInstanceWithoutConstructor();
    foreach (['language' => 'en', 'ownerName' => 'Khalid', 'ownerEmail' => 'khalid@studio.example', 'words' => 'Hello', 'url' => 'https://example.test/m/a/x', 'linkId' => 'link', 'sentAt' => 1] as $name => $value) {
        $class->getProperty($name)->setValue($old, $value);
    }
    $old = unserialize(serialize($old));

    expect($old->envelope()->subject)->toBe('Please check the summary of our call')->and($old->render())->toContain('Open the summary');
});

it('is for two people', function () {
    $w = pageWorld('two', ['james', 'helen']);
    foreach (['james' => 'James Carter', 'helen' => 'Helen Reed'] as $person => $name) {
        pagePress(pageLink($w, $person), ['answer' => 'yes', 'name' => $name])->assertOk();
    }
    signGet($w)->assertOk()->assertSee('An agreement to sign is for two people.');
});

// ---- The sentences ----------------------------------------------------------------------------------------------------

it('has two standard sentences, on, that no lawyer has checked, and says so', function () {
    expect(array_keys(StandardSentences::all()))->toBe(['changes', 'proof'])->and(StandardSentences::needALawyer())->toBeTrue();
    foreach (StandardSentences::rows() as $row) {
        expect($row)->toHaveKeys(['id', 'country', 'language', 'version', 'checked_by_lawyer', 'on', 'text'])->and($row['checked_by_lawyer'])->toBeFalse();
    }
    $w = signWorld();
    $form = signGet($w)->assertOk()->assertSee('Ask a lawyer to check these sentences once.');
    expect(pageDocument($form)->querySelectorAll('input[name="std[]"][checked]')->length)->toBe(2);
    signPost($w, ['do' => 'read', ...signTyped()])->assertSee('Ask a lawyer to check these sentences once.');
    // Switched off, it is not in the agreement.
    $id = signMade($w, ['std' => ['proof']]);
    expect(array_column($w['door']->page($id)->body()['points'], 'id'))->toContain('sign-proof')->not->toContain('sign-changes');
});

it('never says what it is worth before the law, in no language', function () {
    $w = signWorld();
    $all = implode("\n", array_map(fn (string $file): string => json_encode(require resource_path("views/{$file}.php"), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ['madad/sign/words', 'madad/send/words-sign', 'madad/answer/words']))
        .json_encode(StandardSentences::rows(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    foreach (['binding', 'legally', 'valid', 'contract', 'hereby', 'enforce', 'ملزم', 'ملزمة', 'قانونيًا', 'عقد', 'قانونی طور', 'پابند', 'قانوناً'] as $word) {
        expect(mb_stripos($all, $word))->toBeFalse($word);
    }
});

// ---- The rows ---------------------------------------------------------------------------------------------------------

dataset('a broken signature', [
    'other letters' => function (): void {
        $row = DB::table('client_agreement_signatures')->where('person', 'james')->first();
        $seal = str_replace('James Carter', 'Peter Miller', Crypt::decryptString($row->seal));
        DB::table('client_agreement_signatures')->where('id', $row->id)->update(['seal' => Crypt::encryptString($seal)]);
    },
    'gone' => function (): void {
        DB::table('client_agreement_signatures')->where('person', 'james')->delete();
    },
    'not to be read' => function (): void {
        DB::table('client_agreement_signatures')->where('person', 'james')->update(['seal' => 'x']);
    },
    'the one of Khalid' => function (): void {
        DB::table('client_agreement_signatures')->where('person', 'khalid')->delete();
    },
]);

it('is never signed when a row of a signature was changed or is gone', function (Closure $change) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    $change->call($this);
    expect(fn () => Signatures::of($w['door']->page($id)))->toThrow(Refused::class, 'not whole');
})->with('a broken signature');

it('says signed or agreed nowhere then: not to James, not to Khalid, and in no file', function (Closure $change) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    $papers = app(AgreedPapers::class);
    expect($papers->make($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id))->not->toBeNull();
    pageGet($token)->assertOk()->assertSee('Both have signed this agreement.');
    $change->call($this);

    $says = static fn (TestResponse $page): string => (string) preg_replace('/\s+/', ' ', (string) pageDocument($page)->body?->textContent);
    $never = '/\bAgreed\b|Everybody said yes|Both of you (said|signed)|Both have signed|Signed by both|You signed|is locked|Your yes is saved/';
    foreach (['', '?step=done', '?step=yes', '?step=change'] as $query) {
        $page = pageGet($token, $query)->assertOk()->assertSee('A signature in it was changed, or it cannot be read any more.');
        expect($says($page))->not->toMatch($never)->and(pageDocument($page)->querySelectorAll('#go')->length)->toBe(0);
    }
    pageGet($token, '/sign')->assertStatus(303);
    expect($says(pageGet($token, '/copy')->assertOk()))->not->toMatch($never);
    pageGet($token, '/copy?as=calendar')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    // The PDF that was made in its time is not given out for this page any more, and no new one is made.
    expect(pageGet($token, '/pdf')->assertOk()->headers->get('Content-Disposition'))->toContain('"agreement-v1-')
        ->and($papers->make($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id))->toBeNull()
        ->and(PaperText::of($w['door']->page($id), 'Asia/Riyadh')->isAgreed)->toBeFalse();

    $owner = signGet($w, $id)->assertOk()->assertSee('A signature in it was changed, or it cannot be read any more.');
    expect($says($owner))->not->toMatch($never);
    $this->actingAs($w['user'])->get("/madad/pages/{$id}/send")->assertRedirectContains("/madad/pages/{$id}/sign");
    expect($this->actingAs($w['user'])->get("/madad/pages/{$id}/file/pdf")->assertOk()->headers->get('Content-Disposition'))->toContain('"agreement-v1-');
    // The page they both said yes to is still there, so a new one can be made.
    signGet($w)->assertOk()->assertSee('Full name');
    expect(signMade($w))->not->toBe($id);
})->with('a broken signature');

it('takes no signature of James under one of Khalid that is gone', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    DB::table('client_agreement_signatures')->where('person', 'khalid')->delete();
    signOther($token, $press)->assertStatus(303);
    pageGet($token)->assertOk()->assertSee('A signature in it was changed, or it cannot be read any more.');
    expect(signEvents($w, $id))->not->toContain('james signed');
});

it('says signed after signing, and not agreed or yes', function () {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $done = $this->get((string) signOther($token, signPress($token, signCode($token)))->headers->get('Location'))->assertOk();
    $says = (string) pageDocument($done)->querySelector('main')?->textContent;
    expect(trim((string) pageDocument($done)->querySelector('h1')?->textContent))->toBe('Signed')
        ->and($says)->toContain('Both of you signed.')->not->toContain('Agreed')->not->toContain('said yes');
    expect((string) pageDocument(pageGet($token)->assertOk())->querySelector('main')?->textContent)->toContain('Both have signed this agreement.')->not->toContain('said yes');
    expect(trim((string) pageDocument(pageGet($token, '?step=done&lang=ar')->assertOk())->querySelector('h1')?->textContent))->toBe('تم التوقيع');
});

it('changes and deletes no signature', function () {
    $w = signWorld();
    signMade($w);
    $row = ClientAgreementSignature::acrossPeople()->sole();
    expect(fn () => $row->update(['person' => 'james']))->toThrow(LogicException::class)->and(fn () => $row->delete())->toThrow(LogicException::class);
});

it('keeps the internet address of a signature encrypted, and none of a yes', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signOther($token, signPress($token, signCode($token)), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(303);
    expect(Signatures::of($w['door']->page($id))['james']->ip)->toBe('203.0.113.77');
    foreach (['client_agreement_signatures', 'client_agreement_events', 'client_agreement_links', 'client_agreement_codes'] as $table) {
        expect(json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR))->not->toContain('203.0.113.77');
    }
});

// ---- The switch -------------------------------------------------------------------------------------------------------

it('is not there without its own switch, and without that of the pages', function (string $off) {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    $off === 'md_page' ? pageSwitch(false) : madadFlag(InterfaceFlags::MD_SIGN, false);
    signGet($w)->assertNotFound();
    signGet($w, $id)->assertNotFound();
    signPost($w, ['do' => 'read', ...signTyped()])->assertNotFound();
    auth()->forgetGuards();
    pageGet($token, '/sign')->assertNotFound();
    signOther($token, $press)->assertNotFound();
    signOther($token, ['do' => 'code'])->assertNotFound();
    expect(signEvents($w, $id))->not->toContain('james signed');
    Mail::assertSentCount(1);
})->with(['md_page', 'md_sign']);

it('starts off for everybody', function () {
    expect(InterfaceFlags::defaultAvailability(InterfaceFlags::MD_SIGN))->toBe('off')->and(in_array(InterfaceFlags::MD_SIGN, InterfaceFlags::SERVER_ONLY, true))->toBeTrue();
});

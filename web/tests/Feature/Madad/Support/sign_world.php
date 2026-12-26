<?php

declare(strict_types=1);

use App\Mail\SignCodeMail;
use App\Models\ClientAgreementSigning;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Page;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/answer_world.php';

/*
| An agreement to sign (docs/MADAD_API.md, AG-11): Khalid makes it from the page that James said yes to, signs it and sends it, and
| James signs with the code from an email. Everything goes through the real addresses. Invented people only, and no email goes out.
*/

const SIGN_LINE = '[[[40,200],[180,60],[260,240],[400,90],[520,210]],[[600,120],[760,130]]]';

/** Both switches on, a mail server that "sends", and Tuesday noon in Riyadh. */
function signOpen(): void
{
    Mail::fake();
    app(SettingsRepository::class)->set('mail.host', 'smtp.example.test');
    config(['mail.from' => ['address' => 'pages@example.test', 'name' => 'EchoLedger']]);
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    madadFlag(InterfaceFlags::MD_SIGN, true);
    test()->travelTo('2027-01-05 09:00:00');
}

/** A page that James said yes to. */
function signWorld(string $body = 'website', ?User $user = null): array
{
    $w = pageWorld($body, user: $user);
    pagePress(pageLink($w), ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();

    return $w;
}

/** What Khalid types into the form. */
function signTyped(array $with = []): array
{
    return [...['p' => ['khalid' => ['name' => 'Khalid Al Amri', 'company' => 'Al Amri Studio', 'city' => 'Riyadh'], 'james' => ['name' => 'James Carter', 'company' => 'Harbor Foods', 'city' => 'London']],
        'mail' => 'james@harbor.example', 'std' => ['changes', 'proof'], 'own' => ''], ...$with];
}

function signGet(array $w, ?string $page = null, string $query = ''): TestResponse
{
    return test()->actingAs($w['user'])->get('/madad/pages/'.($page ?? $w['page'])."/sign{$query}");
}

function signPost(array $w, array $fields, ?string $page = null): TestResponse
{
    return test()->actingAs($w['user'])->post('/madad/pages/'.($page ?? $w['page']).'/sign', $fields);
}

/** The hidden fields of the paper that is open. */
function signForm(TestResponse $page): array
{
    $html = (string) $page->getContent();

    return ['seen' => Str::match('/name="seen" value="([0-9a-f]{64})"/', $html), 'form' => Str::match('/name="form" value="([A-Za-z0-9]{32})"/', $html)];
}

/** Khalid makes the agreement and signs it. @return string its id */
function signMade(array $w, array $typed = []): string
{
    $read = signPost($w, ['do' => 'read', ...signTyped($typed)])->assertOk();
    $after = signPost($w, ['do' => 'sign', ...signTyped($typed), ...signForm($read), 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE])->assertStatus(303);

    return Str::match('~/madad/pages/([0-9a-z]{26})/sign~', (string) $after->headers->get('Location'));
}

/** The same, sent to James. @return array{agreement: string, token: string} */
function signSent(array $w, array $typed = []): array
{
    $id = signMade($w, $typed);
    $w['door']->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    auth()->forgetGuards();

    return ['agreement' => $id, 'token' => pageLink(['page' => $id] + $w)];
}

/** What James's form sends. */
function signSheet(string $token): array
{
    return pageForm(pageGet($token, '/sign')->assertOk());
}

function signOther(string $token, array $with, array $server = []): TestResponse
{
    auth()->forgetGuards();

    return test()->call('POST', "/m/a/{$token}/sign", $with, [], [], $server);
}

/** James asks for a code. @return string the digits in the email */
function signCode(string $token): string
{
    signOther($token, ['do' => 'code', ...signSheet($token)])->assertOk();

    return signLastCode();
}

function signLastCode(): string
{
    return Mail::sent(SignCodeMail::class)->last()->digits;
}

/** What James sends to sign. */
function signPress(string $token, string $digits, array $with = []): array
{
    return ['do' => 'sign', ...signSheet($token), 'name' => 'James Carter', 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE, 'digits' => $digits, 'sent' => '1', ...$with];
}

function signing(string $agreement): ClientAgreementSigning
{
    return ClientAgreementSigning::acrossPeople()->where('agreement_id', $agreement)->sole();
}

/** @return list<string> who pressed what on the agreement */
function signEvents(array $w, string $agreement): array
{
    return array_map(static fn (array $one): string => $one['who'].' '.$one['what'], $w['door']->page($agreement)->events());
}

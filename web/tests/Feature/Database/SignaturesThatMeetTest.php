<?php

declare(strict_types=1);

use App\Mail\SignCodeMail;
use App\Models\ClientAgreementCode;
use App\Models\ClientAgreementSignature;
use App\Models\ClientAgreementSigning;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageRows;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Signing\Signatures;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/Support/meeting_saves.php';
require_once dirname(__DIR__).'/Madad/Support/sign_world.php';

/*
| Two presses on one agreement to sign in the same second (docs/MADAD_API.md, AG-11): one after the other, whoever comes first, and
| nothing is there twice. On MariaDB the second one has a connection of its own.
*/

beforeEach(function (): void {
    Livewire::flushState();
    saveForEverybody($this);
    signOpen();
});

afterEach(fn () => putBackWhatWasThere($this));

/** The first look of James's press at his agreement, before it locks anything. */
const SIGN_FIRST_LOOK = '/^select .*from client_agreement_signings where/';

/** The first look of Khalid's press at his page. */
const SIGN_OWNER_LOOK = '/^select .*from client_agreements where/';

it('is one signature when James presses on two phones in the same second', function (): void {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $digits = signCode($token);
    [$here, $there] = [signPress($token, $digits), signPress($token, $digits)];
    $met = meanwhile(SIGN_FIRST_LOOK, fn () => signOther($token, $there)->assertStatus(303));

    signOther($token, $here)->assertStatus(303);
    $page = $w['door']->page($id);
    expect($met())->toBe(1)->and($page->state())->toBe(State::Signed)->and(signEvents($w, $id))->toBe(['khalid signed', 'khalid sent', 'james signed'])
        ->and(ClientAgreementSignature::acrossPeople()->count())->toBe(2)->and(Signatures::of($page))->toHaveCount(2)->and(PageRows::broken())->toBe([]);
});

it('counts both of two wrong codes in the same second', function (): void {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $right = signCode($token);
    $wrong = signPress($token, $right === '000000' ? '000001' : '000000');
    $met = meanwhile(SIGN_FIRST_LOOK, fn () => signOther($token, $wrong)->assertStatus(422));

    signOther($token, $wrong)->assertStatus(422);
    expect($met())->toBe(1)->and(ClientAgreementCode::acrossPeople()->sole()->tries)->toBe(2);
});

it('sends one email when the code is asked for twice in the same second', function (): void {
    $w = signWorld();
    ['token' => $token] = signSent($w);
    $sheet = signSheet($token);
    $met = meanwhile(SIGN_FIRST_LOOK, fn () => signOther($token, ['do' => 'code', ...$sheet])->assertOk());

    signOther($token, ['do' => 'code', ...$sheet])->assertOk();
    expect($met())->toBe(1)->and(Mail::sent(SignCodeMail::class))->toHaveCount(1)->and(ClientAgreementCode::acrossPeople()->count())->toBe(1);
});

it('signs nothing in the same second in which Khalid takes it back or changes it', function (string $what): void {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    $met = meanwhile(SIGN_FIRST_LOOK, fn () => $w['door']->press($id, function (Page $page, int $at) use ($what): void {
        $body = $page->body();
        $body['points'][] = ['id' => 'talk', 'group' => 'tasks', 'who' => 'khalid', 'text' => ['en' => 'Khalid shows the first design.']];
        $what === 'back' ? $page->takeBack($at) : $page->sendNewVersion($body, $page->standing(), $at);
    }));

    expect(signOther($token, $press)->status())->toBeIn([303, 404])->and($met())->toBe(1)->and(signEvents($w, $id))->not->toContain('james signed')
        ->and(ClientAgreementSignature::acrossPeople()->where('person', 'james')->count())->toBe(0)->and(PageRows::broken())->toBe([]);
})->with(['back', 'change']);

it('stops the code in the same second in which Khalid gives another address', function (): void {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    $press = signPress($token, signCode($token));
    $met = meanwhile(SIGN_FIRST_LOOK, fn () => ClientAgreementSigning::acrossPeople()->where('agreement_id', $id)->sole()->update(['mail' => 'other@harbor.example']));

    signOther($token, $press)->assertStatus(422);
    expect($met())->toBe(1)->and(signEvents($w, $id))->not->toContain('james signed');
});

it('makes one agreement when Khalid presses in two windows in the same second', function (): void {
    $w = signWorld();
    $form = fn (): array => ['do' => 'sign', ...signTyped(), ...signForm(signPost($w, ['do' => 'read', ...signTyped()])->assertOk()), 'office' => 'no', 'tick' => '1', 'way' => 'draw', 'drawn' => SIGN_LINE];
    [$here, $there] = [$form(), $form()];
    $met = meanwhile(SIGN_OWNER_LOOK, fn () => signPost($w, $there)->assertStatus(303));

    signPost($w, $here)->assertStatus(303);
    expect($met())->toBe(1)->and(ClientAgreementSigning::acrossPeople()->count())->toBe(1)->and(ClientAgreementSignature::acrossPeople()->count())->toBe(1);
});

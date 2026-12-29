<?php

declare(strict_types=1);

use App\Models\ClientAgreementCode;
use App\Services\InterfaceFlags;
use App\Services\Madad\Signing\SignCodes;
use App\Services\Madad\Signing\SignWords;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
| What the other person sees at once on their page after a call, without scrolling or guessing (docs/MADAD_API.md, AG-03b and AG-11):
| the sheet to sign opens again where something is to be done, and a link that does not open any more says so in their own language.
| Invented people and words only.
*/

require_once __DIR__.'/Support/sign_world.php';

beforeEach(function (): void {
    Livewire::flushState();
    signOpen();
});

/** Where the browser goes on the page that [$answer] is, after a press on the button [$do] of the sheet to sign. */
function lookPlace(string $html, string $do): ?string
{
    $button = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector("button[name=\"do\"][value=\"{$do}\"]");

    return parse_url($button?->getAttribute('formaction') ?? (string) $button?->closest('form')->getAttribute('action'), PHP_URL_FRAGMENT) ?: null;
}

/** The name of the first field that comes after the note, as somebody meets it who reads on from there. */
function lookNext(HTMLDocument $page): ?string
{
    $isBehind = false;
    foreach ($page->querySelectorAll('#note, input:not([type="hidden"]), textarea') as $one) {
        if ($isBehind) {
            return $one->getAttribute('name');
        }
        $isBehind = $one->id === 'note';
    }

    return null;
}

// ---- The sheet to sign -------------------------------------------------------------------------------------------------

it('opens at the field for the code once the code was sent', function (): void {
    ['token' => $token] = signSent(signWorld());
    $sheet = test()->get("/m/a/{$token}/sign?lang=en")->assertOk();
    $place = lookPlace((string) $sheet->getContent(), 'code');
    $sent = pageDocument(signOther($token, ['do' => 'code', ...signSheet($token)])->assertOk());

    expect($place)->not->toBeNull()->and($sent->getElementById($place)?->querySelector('#digits'))->not->toBeNull()
        ->and($sent->getElementById($place)->textContent)->toContain('A code was sent to');
});

it('opens where something is wrong, and says it beside that field', function (array $with, string $says, string $field): void {
    ['token' => $token] = signSent(signWorld());
    $press = signPress($token, $with['digits'] ?? signCode($token), $with);
    $answer = signOther($token, $press)->assertStatus(422);
    $page = pageDocument($answer);
    $note = $page->getElementById('note');

    expect(lookPlace((string) $answer->getContent(), 'sign'))->toBe('note')->and($note?->textContent)->toContain($says)
        ->and($page->querySelectorAll('[role="alert"]')->length)->toBe(1)
        ->and(lookNext($page))->toBe($field);
})->with([
    'a wrong code' => [['digits' => '000000'], 'This code does not work', 'digits'],
    'no name' => [['name' => ''], 'Please write the full name', 'name'],
    'no signature' => [['drawn' => ''], 'Please draw your signature', 'way'],
    'no tick' => [['tick' => ''], 'Please tick', 'tick'],
]);

it('signs with the Enter key once the code is there, and never asks for a new code in its place', function (): void {
    ['token' => $token] = signSent(signWorld());
    // What a browser presses for the Enter key, and a phone for "Go": the first button of the form, when it is not switched off.
    $enter = static fn (HTMLDocument $page): ?string => $page->querySelector('form button:not([type="button"])')?->getAttribute('value');

    expect($enter(pageDocument(test()->get("/m/a/{$token}/sign?lang=en"))))->toBe('code');
    $sent = pageDocument(signOther($token, ['do' => 'code', ...signSheet($token)])->assertOk());
    $first = $sent->querySelector('form button:not([type="button"])');
    expect($enter($sent))->toBe('sign')
        // Nobody meets it on the way: there is one button to sign for the eye, the Tab key and a screen reader.
        ->and($first->getAttribute('tabindex'))->toBe('-1')->and($first->getAttribute('aria-hidden'))->toBe('true')->and($first->classList->contains('hear'))->toBeTrue()
        ->and($enter(pageDocument(signOther($token, signPress($token, '000000'))->assertStatus(422))))->toBe('sign');
});

it('does not say that a code was sent when the new one was not', function (): void {
    ['token' => $token] = signSent(signWorld());
    $sheet = signSheet($token);
    signOther($token, ['do' => 'code', ...$sheet])->assertOk()->assertSee('A code was sent to');
    // Within a minute the first email is the one, and no other goes out.
    test()->travel(61)->seconds();
    Exceptions::fake();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('no post today'));
    $answer = signOther($token, ['do' => 'code', 'sent' => '1', ...$sheet])->assertStatus(422)->assertSee('The email did not go out.')->assertDontSee('A code was sent to');
    // The email that failed also ended the code before it. So the page is where it was before the first one, and does not say on the
    // next press that there is a code either.
    $page = pageDocument($answer);
    expect($page->querySelector('#digits'))->toBeNull()->and($page->querySelector('input[name="sent"]')->getAttribute('value'))->toBe('0')
        ->and($page->querySelector('#by-code')->textContent)->toContain('Send me the code')->toContain('The email did not go out.')
        ->and($page->querySelector('.act button[value="sign"]')->hasAttribute('disabled'))->toBeTrue()
        // The sentence below does not touch the note.
        ->and($page->querySelector('#note + p')?->textContent)->toContain('We send a code to')->and((string) $answer->getContent())->toContain('.sheet .note + p { margin-top: 14px; }');
});

it('still says where the code went when it is only typed wrong, or when no more go out today', function (): void {
    ['token' => $token] = signSent(signWorld());
    signCode($token);
    signOther($token, signPress($token, '000000'))->assertStatus(422)->assertSee('This code does not work')->assertSee('A code was sent to');
    foreach (range(2, SignCodes::A_DAY) as $ignored) {
        test()->travel(61)->seconds();
        signOther($token, ['do' => 'code', ...signSheet($token)])->assertOk();
    }
    $code = signLastCode();
    test()->travel(61)->seconds();
    $full = signOther($token, ['do' => 'code', 'sent' => '1', ...signSheet($token)])->assertStatus(429)->assertSee('That is enough codes for today.')->assertDontSee('A code was sent to');
    expect(pageDocument($full)->querySelector('#digits'))->not->toBeNull();
    signOther($token, signPress($token, $code))->assertRedirect();
});

it('asks for the code when its field is empty, and that costs no try', function (string $language, string $says): void {
    ['token' => $token] = signSent(signWorld());
    $code = signCode($token);
    foreach (range(0, SignCodes::TRIES) as $ignored) {
        $answer = test()->call('POST', "/m/a/{$token}/sign?lang={$language}", signPress($token, ' '))->assertStatus(422)->assertSee($says);
        expect(lookNext(pageDocument($answer)))->toBe('digits');
    }
    expect(ClientAgreementCode::acrossPeople()->sole()->tries)->toBe(0);
    signOther($token, signPress($token, $code))->assertRedirect();
})->with([
    'English' => ['en', 'Please type the code from the email.'],
    'Arabic' => ['ar', 'اكتب الرمز الذي وصلك بالبريد من فضلك.'],
]);

it('has the same sentence in Urdu', function (): void {
    expect(SignWords::say('ur', 'no_digits', []))->toBe('براہ کرم ای میل والا کوڈ لکھیں۔');
});

it('says at the top what belongs to no field', function (): void {
    ['token' => $token] = signSent(signWorld());
    $answer = signOther($token, [...signPress($token, signCode($token)), 'code' => ''])->assertStatus(422);
    $note = pageDocument($answer)->getElementById('note');

    expect($note?->textContent)->toContain('That was not saved')->and(lookNext(pageDocument($answer)))->toBe('way');
});

it('draws no empty paper behind the sheet to sign', function (): void {
    ['token' => $token] = signSent(signWorld());

    expect(pageDocument(test()->get("/m/a/{$token}/sign?lang=en")->assertOk())->querySelector('.behind main'))->toBeNull();
});

// ---- A link that does not open any more --------------------------------------------------------------------------------

it('says in the reader\'s language that a link does not open any more, and names no other product', function (string $query, string $accept, string $language, string $says): void {
    $answer = $this->get('/m/a/'.str_repeat('x', 22).$query, ['Accept-Language' => $accept])->assertNotFound();
    $page = pageDocument($answer);

    expect($page->documentElement->getAttribute('lang'))->toBe($language)->and($page->documentElement->getAttribute('dir'))->toBe($language === 'en' ? 'ltr' : 'rtl')
        ->and(pageText($answer))->toContain($says)->not->toContain('view only')->not->toContain('EchoLedger');
})->with([
    'the link says Arabic' => ['?lang=ar', 'en-GB', 'ar', 'هذا الرابط لم يعد يعمل'],
    'the link says Urdu' => ['?lang=ur', 'en-GB', 'ur', 'یہ لنک اب نہیں کھلتا'],
    'the browser speaks Arabic' => ['', 'ar-SA,ar;q=0.9,en;q=0.5', 'ar', 'هذا الرابط لم يعد يعمل'],
    'the browser speaks Urdu' => ['', 'ur-PK', 'ur', 'یہ لنک اب نہیں کھلتا'],
    'English' => ['?lang=en', 'ar', 'en', 'This link does not open any more'],
    'a language nobody wrote' => ['?lang=xx', 'fr-FR', 'en', 'This link does not open any more'],
]);

it('says the same for every link that does not open, whatever became of it', function (): void {
    ['token' => $token] = signSent(signWorld());
    madadFlag(InterfaceFlags::MD_PAGE, false);
    pageSwitch(false);
    $off = (string) $this->get("/m/a/{$token}?lang=ar")->assertNotFound()->getContent();

    expect($off)->toBe((string) $this->get('/m/a/'.str_repeat('x', 22).'?lang=ar')->assertNotFound()->getContent());
});

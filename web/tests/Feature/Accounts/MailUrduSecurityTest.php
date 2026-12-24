<?php

declare(strict_types=1);

use App\Mail\SecurityChangeMail as Change;
use Illuminate\Mail\Mailable;

/*
 * The email after a way to sign in changed, in Urdu: every kind of change, its subject, heading, words and button, in
 * the HTML and the plain-text part. Every line it translates is in lang/ur.json, so none falls back to English. A name
 * the person or an app chose stays plain text in Urdu as in English: never a link. In English it reads as before.
 */

/** [$mail]'s subject, HTML and plain text, written in [$language]. @return array{0: string, 1: string, 2: string} */
function mailUrduSecurityParts(Mailable $mail, string $language): array
{
    $html = (string) $mail->locale($language)->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return $mail->withLocale($language, fn (): array => [
        (string) $mail->envelope()->subject, $html, (string) $views['text']($mail->buildViewData()),
    ]);
}

dataset('security changes', function (): array {
    $u = 'https://example.test/app/settings/security';

    return [
        'two-step on' => [fn () => new Change(Change::TWO_FACTOR_ON, 'S25 Ultra', $u), 'دو مرحلوں والا سائن اِن آن ہے', 'Two-step sign-in is on'],
        'two-step off, website' => [fn () => new Change(Change::TWO_FACTOR_OFF, 'Chrome on macOS', $u, web: true), 'دو مرحلوں والا سائن اِن بند ہے', 'Two-step sign-in is off'],
        'two-step off, by support' => [fn () => new Change(Change::TWO_FACTOR_OFF, 'S25 Ultra', $u, bySupport: true), 'سپورٹ', 'Two-step sign-in is off'],
        'recovery codes' => [fn () => new Change(Change::RECOVERY_CODES, 'S25 Ultra', $u), 'نئے ریکوری کوڈز بنائے گئے', 'New recovery codes were made'],
        'password changed' => [fn () => new Change(Change::PASSWORD_CHANGED, 'S25 Ultra', $u), 'آپ کا پاس ورڈ بدل دیا گیا', 'Your password was changed'],
        'google unlinked' => [fn () => new Change(Change::GOOGLE_UNLINKED, 'S25 Ultra', $u), 'Google ہٹا دیا گیا', 'Google was unlinked'],
        'google linked' => [fn () => new Change(Change::GOOGLE_LINKED, 'S25 Ultra', $u), 'Google جوڑ دیا گیا', 'Google was linked'],
        'app connected' => [fn () => new Change(Change::APP_CONNECTED, 'Notes AI', $u), 'ایک ایپ آپ کی ریکارڈنگز پڑھ سکتی ہے', 'An app can read your recordings'],
        'passkey added, named' => [fn () => new Change(Change::PASSKEY_ADDED, 'S25 Ultra', $u, 'Phone'), 'نام کی پاس کی شامل کی گئی', 'A passkey was added'],
        'passkey added' => [fn () => new Change(Change::PASSKEY_ADDED, 'S25 Ultra', $u), 'ایک پاس کی شامل کی گئی', 'A passkey was added'],
        'passkey removed, named' => [fn () => new Change(Change::PASSKEY_REMOVED, 'S25 Ultra', $u, 'Phone'), 'نام کی پاس کی ہٹا دی گئی', 'A passkey was removed'],
        'passkey removed' => [fn () => new Change(Change::PASSKEY_REMOVED, 'S25 Ultra', $u), 'ایک پاس کی ہٹا دی گئی', 'A passkey was removed'],
        'password reset, one passkey' => [fn () => new Change(Change::PASSWORD_RESET, 'S25 Ultra', $u, removedPasskeys: ['Phone']), 'اس کی پاس کی', 'Your password was reset'],
        'password reset, passkeys and google' => [fn () => new Change(Change::PASSWORD_RESET, 'S25 Ultra', $u, removedPasskeys: ['Phone', 'Laptop'], googleUnlinked: true), 'Google بھی ہٹا دیا گیا', 'Your password was reset'],
    ];
});

it('has every line this email translates in Urdu', function () {
    $keys = [];
    foreach ([resource_path('views/mail/security-change.blade.php'), app_path('Mail/SecurityChangeMail.php')] as $file) {
        preg_match_all("~__\\('((?:[^'\\\\]|\\\\.)*)'~", (string) file_get_contents($file), $m);
        $keys = [...$keys, ...array_map(fn (string $key): string => stripslashes($key), $m[1])];
    }
    // The subjects and headings are lists the class passes to the translator.
    $class = new ReflectionClass(Change::class);
    $keys = [...$keys, ...array_values($class->getConstant('SUBJECTS')), ...array_values($class->getConstant('HEADINGS'))];
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true);

    expect(count(array_unique($keys)))->toBeGreaterThan(40)
        ->and(array_values(array_filter(array_unique($keys), fn (string $key): bool => ! isset($urdu[$key]))))->toBe([]);
});

it('writes the email in Urdu, subject and both parts', function (Closure $make, string $words, string $english) {
    [$subject, $html, $text] = mailUrduSecurityParts($make(), 'ur');

    expect($subject)->toMatch('~\p{Arabic}~u')->not->toContain('your EchoLedger account')
        ->and($html)->toContain('dir="rtl"')->toContain($words)->not->toContain($english)->not->toContain('If this was you')
        ->and($text)->toContain($words)->not->toContain($english)->not->toContain('If this was you');
})->with('security changes');

it('reads as before in English', function (Closure $make, string $words, string $english) {
    [$subject, $html, $text] = mailUrduSecurityParts($make(), 'en');

    expect($subject)->toContain('EchoLedger')->not->toMatch('~\p{Arabic}~u')
        ->and($html)->toContain($english)->not->toMatch('~\p{Arabic}~u')
        ->and($text)->toContain($english);
})->with('security changes');

it('keeps a chosen name plain text in Urdu: never a link, an image or emphasis', function () {
    $evil = '[click](https://evil.example) ![x](https://evil.example/p.png) **bold**';
    [, $device] = mailUrduSecurityParts(new Change(Change::PASSKEY_ADDED, $evil, 'https://example.test/s', $evil), 'ur');
    [, $app] = mailUrduSecurityParts(new Change(Change::APP_CONNECTED, $evil, 'https://example.test/s'), 'ur');

    foreach ([$device, $app] as $html) {
        expect($html)->not->toContain('href="https://evil.example')->not->toContain('src="https://evil.example')
            ->not->toContain('<strong>bold</strong>');
    }
});

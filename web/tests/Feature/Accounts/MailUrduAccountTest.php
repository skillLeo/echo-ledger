<?php

declare(strict_types=1);

use App\Mail\DeletionCancelledMail;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailChangedMail;
use App\Mail\EmailCodeMail;
use App\Mail\EmailRestoreNoticeMail;
use App\Mail\LoginAlertMail;
use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use Illuminate\Mail\Mailable;

/*
 * The account emails (confirm, reset, codes, a new sign-in, deleting and keeping the account, an email change and its
 * undo) in Urdu: subject, heading, words and button, in the HTML and the plain-text part. Every line they translate is
 * in lang/ur.json, so none falls back to English. In English they read as before.
 */

/** The templates and classes this covers. */
const MAIL_URDU_ACCOUNT_FILES = [
    'resources/views/mail/verify-email.blade.php', 'resources/views/mail/reset-password.blade.php',
    'resources/views/mail/email-code.blade.php', 'resources/views/mail/login-alert.blade.php',
    'resources/views/mail/deletion-scheduled.blade.php', 'resources/views/mail/deletion-cancelled.blade.php',
    'resources/views/mail/email-changed.blade.php', 'resources/views/mail/email-restore-notice.blade.php',
    'app/Mail/VerifyEmailMail.php', 'app/Mail/ResetPasswordMail.php', 'app/Mail/EmailCodeMail.php',
    'app/Mail/LoginAlertMail.php', 'app/Mail/DeletionScheduledMail.php', 'app/Mail/DeletionCancelledMail.php',
    'app/Mail/EmailChangedMail.php', 'app/Mail/EmailRestoreNoticeMail.php',
];

/** [$mail]'s subject, HTML and plain text, written in [$language]. @return array{0: string, 1: string, 2: string} */
function mailUrduAccountParts(Mailable $mail, string $language): array
{
    $html = (string) $mail->locale($language)->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return $mail->withLocale($language, fn (): array => [
        (string) $mail->envelope()->subject, $html, (string) $views['text']($mail->buildViewData()),
    ]);
}

dataset('account emails', fn (): array => [
    'confirm email' => [fn () => new VerifyEmailMail('https://example.test/verify'), 'اپنی ای میل کی تصدیق کریں', 'میری ای میل کی تصدیق کریں', 'Confirm your email'],
    'reset' => [fn () => new ResetPasswordMail('https://example.test/reset'), 'اپنا پاس ورڈ ری سیٹ کریں', 'نیا پاس ورڈ چنیں', 'Reset your password'],
    'sign-up code' => [fn () => new EmailCodeMail('123456', 'sign_up', 10), 'آپ کا اکاؤنٹ بنانے کا کوڈ', 'یہ کوڈ ', 'Your code to create your account'],
    'proof code' => [fn () => new EmailCodeMail('123456', 'confirm', 10), 'یہ تصدیق کرنے کا کوڈ کہ یہ آپ ہی ہیں', 'شاید کسی کو آپ کا پاس ورڈ معلوم ہے', 'Your code to confirm it is you'],
    'email change code' => [fn () => new EmailCodeMail('123456', 'email_change', 60, 'https://example.test/app/email-change-verification/1/x'), 'آپ کے نئے ای میل پتے کی تصدیق کا کوڈ', 'اس پتے کی تصدیق کریں', 'Your code to confirm your new email address'],
    'new sign-in' => [fn () => new LoginAlertMail('Chrome on macOS', 'Nov 8', '203.0.113.7', 'Pakistan', 'https://example.test/profile'), 'آپ کے اکاؤنٹ میں نیا سائن اِن', 'میری ڈیوائسز کھولیں', 'New sign-in to your account'],
    'deletion' => [fn () => new DeletionScheduledMail('Nov 15', 'https://example.test/keep'), 'آپ کا اکاؤنٹ ڈیلیٹ کر دیا جائے گا', 'میرا اکاؤنٹ رکھیں', 'Your account will be deleted'],
    'deletion kept' => [fn () => new DeletionCancelledMail, 'آپ کا اکاؤنٹ رکھ لیا گیا ہے', 'ہر جگہ سے سائن آؤٹ کریں', 'Your account is kept'],
    'email changed' => [fn () => new EmailChangedMail('n…@example.test', 'https://example.test/account/email/restore/1?signature=x', 7), 'آپ کا ای میل پتا بدل دیا گیا', 'میرا پتا واپس لگائیں', 'Your email address was changed'],
    'email changed, two-step' => [fn () => new EmailChangedMail('n…@example.test', null, 7), 'آپ کا ای میل پتا بدل دیا گیا', 'سپورٹ سے رابطہ کریں', 'Your email address was changed'],
    'restore link sent' => [fn () => new EmailRestoreNoticeMail(EmailRestoreNoticeMail::LINK_SENT, 'f…@example.test'), 'آپ کا پچھلا پتا یہ تبدیلی واپس کر سکتا ہے', 'تب تک ایپس سے پتا دوبارہ نہیں بدلا جا سکتا', 'Your previous address can undo this change'],
    'restored' => [fn () => new EmailRestoreNoticeMail(EmailRestoreNoticeMail::RESTORED, 'f…@example.test'), 'اکاؤنٹ اپنے پچھلے پتے پر واپس چلا گیا', 'ہر ڈیوائس سائن آؤٹ کر دی گئی', 'The account went back to its previous address'],
]);

it('has every line these emails translate in Urdu', function () {
    $keys = [];
    foreach (MAIL_URDU_ACCOUNT_FILES as $file) {
        preg_match_all("~__\\('((?:[^'\\\\]|\\\\.)*)'~", (string) file_get_contents(base_path($file)), $m);
        $keys = [...$keys, ...array_map(fn (string $key): string => stripslashes($key), $m[1])];
    }
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true);

    expect(count($keys))->toBeGreaterThan(50)
        ->and(array_values(array_filter(array_unique($keys), fn (string $key): bool => ! isset($urdu[$key]))))->toBe([]);
});

it('writes the email in Urdu, subject and both parts', function (Closure $make, string $heading, string $words, string $english) {
    [$subject, $html, $text] = mailUrduAccountParts($make(), 'ur');

    expect($subject)->toMatch('~\p{Arabic}~u')->not->toMatch('~\b(Your|New|Confirm|Reset|The)\b~')
        ->and($html)->toContain('dir="rtl"')->toContain(e($heading))->toContain(e($words))->not->toContain(e($english))
        ->and($text)->toContain($heading)->toContain($words)->not->toContain($english);
})->with('account emails');

it('reads as before in English', function (Closure $make, string $heading, string $words, string $english) {
    [$subject, $html, $text] = mailUrduAccountParts($make(), 'en');

    expect($subject)->not->toMatch('~\p{Arabic}~u')
        ->and($html)->toContain(e($english))->not->toMatch('~\p{Arabic}~u')
        ->and($text)->toContain($english);
})->with('account emails');

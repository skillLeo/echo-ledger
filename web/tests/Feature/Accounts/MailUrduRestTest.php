<?php

declare(strict_types=1);

use App\Mail\AgreementAnsweredMail;
use App\Mail\ExportReadyMail;
use App\Mail\InvitationMail;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\RequestReceivedMail;
use App\Mail\ShareReceivedMail;
use App\Mail\TranscriptFailedMail;
use App\Mail\TranscriptReadyMail;
use App\Mail\UpgradeDecidedMail;
use App\Mail\UpgradeReceiptRequestedMail;
use Illuminate\Mail\Mailable;

/*
 * The other emails people get (an export, an invitation, something shared, a transcript ready or failed, a plan change
 * and an upgrade decision or receipt request) in Urdu: subject, heading, words and button, in the HTML and the
 * plain-text part. Every line they translate is in lang/ur.json, so none falls back to English. In English they read
 * as before.
 */

/** The templates and classes this covers. */
const MAIL_URDU_REST_FILES = [
    'export-ready' => 'ExportReady', 'invitation' => 'Invitation', 'share-received' => 'ShareReceived',
    'transcript-failed' => 'TranscriptFailed', 'transcript-ready' => 'TranscriptReady',
    'plan-change-cancelled' => 'PlanChangeCancelled', 'plan-change-moved' => 'PlanChangeMoved',
    'upgrade-decided' => 'UpgradeDecided', 'upgrade-receipt-requested' => 'UpgradeReceiptRequested',
    'request-received' => 'RequestReceived', 'agreement-answered' => 'AgreementAnswered',
];

/** [$mail]'s subject, HTML and plain text, written in [$language]. @return array{0: string, 1: string, 2: string} */
function mailUrduRestParts(Mailable $mail, string $language): array
{
    $html = (string) $mail->locale($language)->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return $mail->withLocale($language, fn (): array => [
        (string) $mail->envelope()->subject, $html, (string) $views['text']($mail->buildViewData()),
    ]);
}

dataset('other emails', fn (): array => [
    'export' => [fn () => new ExportReadyMail('https://example.test/export', 'Nov 9', '12 MB'), 'آپ کی ایکسپورٹ تیار ہے', 'میرا ڈیٹا ڈاؤن لوڈ کریں', 'Your export is ready'],
    'invitation, sign up' => [fn () => new InvitationMail('Acme team', 'Ayesha', 'https://example.test/register', true, 'Nov 15', false), 'میں مدعو کیا گیا ہے', 'میرا اکاؤنٹ بنائیں', 'You are invited to'],
    'invitation, join' => [fn () => new InvitationMail('Acme team', 'Ayesha', 'https://example.test/join', false, 'Nov 15', true), 'میں مدعو کیا گیا ہے', 'یہ دعوت', 'You are invited to'],
    'invitation, added' => [fn () => new InvitationMail('Acme team', 'Ayesha', 'https://example.test/app', false, null, false), 'میں شامل کر دیا ہے', 'پاس ورڈ بھول گئے؟', 'You are invited to'],
    'shared recording' => [fn () => new ShareReceivedMail('Ayesha', 'Call with Omar', false, 'https://example.test/shared', 'For tomorrow'), 'نے آپ کو ایک ریکارڈنگ بھیجی ہے', 'میرے ساتھ شیئر شدہ کھولیں', 'sent you a recording'],
    'shared project' => [fn () => new ShareReceivedMail('Ayesha', 'Acme', true, 'https://example.test/shared', null, 'a…@example.test'), 'نے آپ کو ایک پروجیکٹ بھیجا ہے', 'سے بھیجا گیا', 'sent you a project'],
    'transcript failed' => [fn () => new TranscriptFailedMail('Call with Omar', 'https://example.test/app/sessions/1'), 'ٹرانسکرپٹ نہیں بن سکا', 'تیار ہونے پر مجھے بتائیں', 'The transcript could not be made'],
    'transcript ready' => [fn () => new TranscriptReadyMail('Call with Omar', 'https://example.test/s/1'), 'آپ کا ٹرانسکرپٹ تیار ہے', 'ٹرانسکرپٹ تیار ہونے پر مجھے ای میل کریں', 'Your transcript is ready'],
    'transcript ready, asked' => [fn () => new TranscriptReadyMail('Call with Omar', 'https://example.test/s/1', true), 'آپ کا ٹرانسکرپٹ تیار ہے', 'تیار ہونے پر مجھے بتائیں', 'Your transcript is ready'],
    'plan change cancelled' => [fn () => new PlanChangeCancelledMail('Pro', 'Business', 'Your plan was extended instead.', true, 'https://example.test/app'), 'پر منتقلی منسوخ ہو گئی', 'ہماری ٹیم نے', 'is cancelled'],
    'plan change moved' => [fn () => new PlanChangeMovedMail('Pro', 'Business', 'Feb 1, 2027', 'Mar 1, 2027', 'https://example.test/app'), 'پر منتقلی اب', 'تک رہے گا', 'now starts on'],
    'upgrade from a date' => [fn () => new UpgradeDecidedMail(true, 'Pro', 'Dec 9, 2026', null, 'https://example.test/app', 'Dec 1, 2026'), 'پر چلے جائیں گے', 'موجودہ پلان', 'You move to'],
    'upgrade approved' => [fn () => new UpgradeDecidedMail(true, 'Pro', 'Dec 9, 2026', null, 'https://example.test/app'), 'اب آپ', 'شکریہ!', 'You are on'],
    'upgrade declined' => [fn () => new UpgradeDecidedMail(false, 'Pro', null, 'Payment not received yet.', 'https://example.test/app'), 'کی آپ کی درخواست کے بارے میں', 'ہم اس بار', 'About your request for'],
    'request message' => [fn () => new RequestReceivedMail('Ahmed', 3, true, true, 'Acme', 'Here are the papers.', 'https://example.test/app/clients/1'), 'کی طرف سے نیا پیغام اور', 'میں بھیجا گیا', 'New message and'],
    'agreement answered' => [fn () => new AgreementAnsweredMail('https://example.test/app/clients/1'), 'آپ کے اتفاق پر جواب آیا ہے', 'لنک رکھنے والے کسی شخص نے', 'An answer came to your agreement'],
    'another receipt' => [fn () => new UpgradeReceiptRequestedMail('Pro', 'EL-ABCDEF', 'The receipt is cut off.', 'https://example.test/app'), 'کے لیے ایک اور رسید درکار ہے', 'رسید شامل کریں', 'We need another receipt for'],
]);

it('has every line these emails translate in Urdu', function () {
    $keys = [];
    foreach (MAIL_URDU_REST_FILES as $template => $class) {
        foreach ([resource_path("views/mail/{$template}.blade.php"), app_path("Mail/{$class}Mail.php")] as $file) {
            preg_match_all("~__\\('((?:[^'\\\\]|\\\\.)*)'~", (string) file_get_contents($file), $m);
            $keys = [...$keys, ...array_map(fn (string $key): string => stripslashes($key), $m[1])];
        }
    }
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true);

    expect(count($keys))->toBeGreaterThan(50)
        ->and(array_values(array_filter(array_unique($keys), fn (string $key): bool => ! isset($urdu[$key]))))->toBe([]);
});

it('writes the email in Urdu, subject and both parts', function (Closure $make, string $heading, string $words, string $english) {
    [$subject, $html, $text] = mailUrduRestParts($make(), 'ur');

    expect($subject)->toMatch('~\p{Arabic}~u')
        ->and($html)->toContain('dir="rtl"')->toContain(e($heading))->toContain(e($words))->not->toContain(e($english))
        ->and($text)->toContain($heading)->toContain($words)->not->toContain($english);
})->with('other emails');

it('reads as before in English', function (Closure $make, string $heading, string $words, string $english) {
    [$subject, $html, $text] = mailUrduRestParts($make(), 'en');

    expect($subject)->not->toMatch('~\p{Arabic}~u')
        ->and($html)->toContain(e($english))->not->toMatch('~\p{Arabic}~u')
        ->and($text)->toContain($english);
})->with('other emails');

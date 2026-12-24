<?php

declare(strict_types=1);

use App\Mail\DeletionCancelledMail;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailChangedMail;
use App\Mail\EmailCodeMail;
use App\Mail\EmailRestoreNoticeMail;
use App\Mail\ExportReadyMail;
use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\PlanChangeRefundMail;
use App\Mail\ResetPasswordMail;
use App\Mail\SecurityChangeMail;
use App\Mail\ShareReceivedMail;
use App\Mail\TestMail;
use App\Mail\TranscriptReadyMail;
use App\Mail\UnusualUsageMail;
use App\Mail\UpgradeDecidedMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Mail\VerifyEmailMail;
use App\Services\Entitlements\UpgradeRequests;
use Illuminate\Mail\Mailable;

/*
| Every email has an HTML part with the mark and a plain-text part of its own: the same name and footer, readable as
| text (no Markdown marks, no table rules), and never Laravel's stock "All rights reserved" footer.
*/

/** @return array<string, Mailable> */
function everyMail(): array
{
    $u = 'https://example.test';

    return [
        'invitation' => new InvitationMail('Acme team', 'Ayesha', "$u/register", true, 'Nov 15', false),
        'verify' => new VerifyEmailMail("$u/verify"),
        'reset' => new ResetPasswordMail("$u/reset"),
        'login alert' => new LoginAlertMail('Chrome on macOS', 'Nov 8', '203.0.113.7', 'Pakistan', "$u/profile"),
        'share' => new ShareReceivedMail('Ayesha', 'Call with Omar', false, "$u/shared", 'For tomorrow'),
        'export' => new ExportReadyMail("$u/export", 'Nov 9', '12 MB'),
        'deletion' => new DeletionScheduledMail('Nov 15', "$u/admin"),
        'transcript' => new TranscriptReadyMail('Call with Omar', "$u/s/1"),
        'test' => new TestMail('smtp.example.test'),
        'email code' => new EmailCodeMail('123456', 'sign_up', 10),
        // Since 2.0.0-l: the proof code, the new address of an email change (with the link) and Keep my account.
        'proof code' => new EmailCodeMail('123456', 'confirm', 10),
        'email change code' => new EmailCodeMail('123456', 'email_change', 60, "$u/app/email-change-verification/1/x"),
        'deletion kept' => new DeletionCancelledMail,
        'two-step on' => new SecurityChangeMail(SecurityChangeMail::TWO_FACTOR_ON, 'S25 Ultra', "$u/app/settings/security"),
        'passkey added' => new SecurityChangeMail(SecurityChangeMail::PASSKEY_ADDED, 'S25 Ultra', "$u/app/settings/security", 'Phone'),
        'recovery codes' => new SecurityChangeMail(SecurityChangeMail::RECOVERY_CODES, 'S25 Ultra', "$u/app/settings/security"),
        'email changed' => new EmailChangedMail('n…@example.test', "$u/account/email/restore/1?signature=x", 7),
        'email changed, two-step' => new EmailChangedMail('n…@example.test', null, 7),
        'restore link sent' => new EmailRestoreNoticeMail(EmailRestoreNoticeMail::LINK_SENT, 'f…@example.test'),
        'restored' => new EmailRestoreNoticeMail(EmailRestoreNoticeMail::RESTORED, 'f…@example.test'),
        'password changed' => new SecurityChangeMail(SecurityChangeMail::PASSWORD_CHANGED, 'S25 Ultra', "$u/app/settings/security"),
        'passkey removed' => new SecurityChangeMail(SecurityChangeMail::PASSKEY_REMOVED, 'S25 Ultra', "$u/app/settings/security", 'Phone'),
        'two-step off' => new SecurityChangeMail(SecurityChangeMail::TWO_FACTOR_OFF, 'S25 Ultra', "$u/app/settings/security"),
        'upgrade approved' => new UpgradeDecidedMail(true, 'Pro', 'Dec 9, 2026', null, "$u/admin"),
        'upgrade declined' => new UpgradeDecidedMail(false, 'Pro', null, 'Payment not received yet.', "$u/admin"),
        'plan change cancelled' => new PlanChangeCancelledMail('Pro', 'Business', 'Your plan was extended instead.', true, "$u/app"),
        'plan change moved' => new PlanChangeMovedMail('Pro', 'Business', 'Feb 1, 2027', 'Mar 1, 2027', "$u/app"),
        'plan change refund' => new PlanChangeRefundMail('Nida', 'nida@example.test', 'Pro', 'EL-76CQYG', 'Rs 2,999', "$u/admin/customers/1"),
        'upgrade request alert' => new UpgradeRequestAlertMail(UpgradeRequests::ALERT_REQUESTED, 'New upgrade request: Pro', 'Nida', 'nida@example.test', 'Pro', 'Rs 2,999', 'EL-76CQYG', null, null, null, null, "$u/admin/upgrade-requests"),
        'unusual usage' => new UnusualUsageMail('Nida', 'nida@example.test', 7.5, 6, "$u/admin/plans"),
    ];
}

it('gives every email the mark and a plain-text part that reads as text', function (string $name) {
    $mail = everyMail()[$name];
    $html = $mail->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);
    $text = (string) $views['text']($mail->buildViewData());

    expect($html)->toContain('/mail-mark.png')->toContain('EchoLedger')
        ->and($text)->toStartWith('EchoLedger')->toContain('Privacy: ')->toContain('Terms: ')
        ->not->toContain('All rights reserved')->not->toContain('Laravel')
        ->not->toMatch('/^#/m')->not->toContain('**')->not->toMatch('/^\|/m');
})->with(fn () => array_keys(everyMail()));

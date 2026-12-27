<?php

declare(strict_types=1);

use App\Mail\AccountMail;
use App\Mail\AgreementAnsweredMail;
use App\Mail\CallAlarmMail;
use App\Mail\CostAlertMail;
use App\Mail\DeletionCancelledMail;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailChangedMail;
use App\Mail\EmailCodeMail;
use App\Mail\EmailRestoreNoticeMail;
use App\Mail\ExportReadyMail;
use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\MailServerChangedMail;
use App\Mail\PageAfterCallMail;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\PlanChangeRefundMail;
use App\Mail\RequestReceivedMail;
use App\Mail\ResetPasswordMail;
use App\Mail\RetentionWarningMail;
use App\Mail\SecurityChangeMail;
use App\Mail\ServerHealthFixedMail;
use App\Mail\ServerHealthMail;
use App\Mail\ShareReceivedMail;
use App\Mail\SignCodeMail;
use App\Mail\SpendAlertMail;
use App\Mail\StaffNoticeMail;
use App\Mail\StorageAddonMail;
use App\Mail\StorageAlertMail;
use App\Mail\StorageDiskAlertMail;
use App\Mail\SttRefusalMail;
use App\Mail\StudentEmailMail;
use App\Mail\SupportMessageMail;
use App\Mail\TestMail;
use App\Mail\TranscriptFailedMail;
use App\Mail\TranscriptReadyMail;
use App\Mail\TrialEndedMail;
use App\Mail\UnusualUsageMail;
use App\Mail\UpgradeDecidedMail;
use App\Mail\UpgradeReceiptRequestedMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeMail;
use App\Services\Entitlements\UpgradeRequests;
use App\Support\Company;
use Illuminate\Mail\Mailable;

/*
 * Every email in one frame: the brand's fixed colours with a dark look for mail apps that ask for one, the email's
 * language and direction (Urdu right to left), the main button never red, and a footer naming the company and the
 * support address, in the HTML part and in the plain-text part. One of each mailable in app/Mail, so a new email has
 * to be added here.
 */

/** @return array<class-string<Mailable>, Mailable> one of each email, its words in [$language] where it takes one */
function mailLayoutEvery(string $language): array
{
    $u = 'https://example.test';
    $gb = 1024 ** 3;

    return [
        CallAlarmMail::class => new CallAlarmMail(['Urdu: 6 of 240 lines that were sent to be translated got no translation (2.5%). The most is 2 of 100.'], "$u/admin/call-numbers"),
        CostAlertMail::class => new CostAlertMail(80, 8.0, 10.0, "$u/admin/server-usage"),
        DeletionCancelledMail::class => new DeletionCancelledMail,
        DeletionScheduledMail::class => new DeletionScheduledMail('Nov 15', "$u/admin"),
        EmailChangedMail::class => new EmailChangedMail('n…@example.test', "$u/account/email/restore/1?signature=x", 7),
        EmailCodeMail::class => new EmailCodeMail('123456', 'sign_up', 10),
        EmailRestoreNoticeMail::class => new EmailRestoreNoticeMail(EmailRestoreNoticeMail::RESTORED, 'f…@example.test'),
        ExportReadyMail::class => new ExportReadyMail("$u/export", 'Nov 9', '12 MB'),
        InvitationMail::class => new InvitationMail('Acme team', 'Ayesha', "$u/register", true, 'Nov 15', false),
        LoginAlertMail::class => new LoginAlertMail('Chrome on macOS', 'Nov 8', '203.0.113.7', 'Pakistan', "$u/profile"),
        MailServerChangedMail::class => new MailServerChangedMail('The mail server was changed to smtp.example.test.', "$u/admin"),
        PlanChangeCancelledMail::class => new PlanChangeCancelledMail('Pro', 'Business', 'Your plan was extended instead.', true, "$u/app"),
        PlanChangeMovedMail::class => new PlanChangeMovedMail('Pro', 'Business', 'Feb 1, 2027', 'Mar 1, 2027', "$u/app"),
        PlanChangeRefundMail::class => new PlanChangeRefundMail('Nida', 'nida@example.test', 'Pro', 'EL-76CQYG', 'Rs 2,999', "$u/admin/customers/1"),
        PageAfterCallMail::class => new PageAfterCallMail($language, 'Khalid', 'khalid@example.test', 'Hello, this is Khalid.', "$u/m/a/1", '1', 0),
        SignCodeMail::class => new SignCodeMail($language, '123456'),
        AgreementAnsweredMail::class => new AgreementAnsweredMail("$u/app/clients/1"),
        RequestReceivedMail::class => new RequestReceivedMail('Ahmed', 3, true, true, 'Acme', 'Here are the papers.', "$u/app/clients/1"),
        ResetPasswordMail::class => new ResetPasswordMail("$u/reset"),
        RetentionWarningMail::class => new RetentionWarningMail($language, 3, 1, 'Friday 20 November', '3:00 AM PKT', 'Recently deleted', "$u/app/sessions", "$u/app/settings/storage"),
        SecurityChangeMail::class => new SecurityChangeMail(SecurityChangeMail::PASSKEY_ADDED, 'S25 Ultra', "$u/app/settings/security", 'Phone'),
        ServerHealthFixedMail::class => new ServerHealthFixedMail('8.4.1', 'Nov 8', "$u/admin"),
        ServerHealthMail::class => new ServerHealthMail(['sodium'], null, '8.4.1', "$u/admin"),
        ShareReceivedMail::class => new ShareReceivedMail('Ayesha', 'Call with Omar', false, "$u/shared", 'For tomorrow'),
        SpendAlertMail::class => new SpendAlertMail(12.5, 4.0, "$u/admin/server-usage"),
        StaffNoticeMail::class => new StaffNoticeMail('Card payment refunded: Nida Shah', 'Nida Shah (nida@example.test) was refunded. Their card plan ended now.', "$u/admin/customers/1", 'Open their page'),
        StorageAddonMail::class => new StorageAddonMail(StorageAddonMail::APPROVED, $language, '50 GB', 'Rs 999', 'EL-ABCDEF', 'Jan 1, 2027', null, "$u/app/settings/storage"),
        StorageAlertMail::class => new StorageAlertMail('warning', $language, 'Storage at 92%', 'You have used 92 MB of 100 MB.', 'Free up space now.', '92 MB of 100 MB used', 92.0, "$u/a", "$u/b", 'Get more storage'),
        StorageDiskAlertMail::class => new StorageDiskAlertMail(91.0, 91 * $gb, 100 * $gb, 40 * $gb, "$u/admin/storage"),
        SttRefusalMail::class => new SttRefusalMail(['bad_key' => 1], ['bad_key'], 0, ' at now', "$u/dashboard", "$u/admin/api-credentials", "$u/admin"),
        StudentEmailMail::class => new StudentEmailMail("$u/student", 24, 50, 'Pro', 12, 'n…@example.test'),
        SupportMessageMail::class => new SupportMessageMail('Nida', 'nida@example.test', 'Billing', 'Hello there.', [], 'android'),
        TestMail::class => new TestMail('smtp.example.test'),
        TranscriptFailedMail::class => new TranscriptFailedMail('Call with Omar', "$u/app/sessions/1"),
        TranscriptReadyMail::class => new TranscriptReadyMail('Call with Omar', "$u/s/1"),
        TrialEndedMail::class => new TrialEndedMail('Pro', 'Free', "$u/app/settings/plan", 30),
        UnusualUsageMail::class => new UnusualUsageMail('Nida', 'nida@example.test', 7.5, 6, "$u/admin/plans"),
        UpgradeDecidedMail::class => new UpgradeDecidedMail(true, 'Pro', 'Dec 9, 2026', null, "$u/admin"),
        UpgradeReceiptRequestedMail::class => new UpgradeReceiptRequestedMail('Pro', 'EL-ABCDEF', 'The receipt is cut off.', "$u/app"),
        UpgradeRequestAlertMail::class => new UpgradeRequestAlertMail(UpgradeRequests::ALERT_REQUESTED, 'New upgrade request: Pro', 'Nida', 'nida@example.test', 'Pro', 'Rs 2,999', 'EL-76CQYG', null, null, null, null, "$u/admin/upgrade-requests"),
        VerifyEmailMail::class => new VerifyEmailMail("$u/verify"),
        WelcomeMail::class => new WelcomeMail('Pro', 1500, '50 GB', 7, 'Dec 31, 2026', "$u/downloads", "$u/app/help", "$u/contact"),
    ];
}

/** [$mail]'s HTML and plain-text parts, written in [$language]. @return array{0: string, 1: string} */
function mailLayoutParts(Mailable $mail, string $language): array
{
    $html = (string) $mail->locale($language)->render(); // reads the mail's content, which buildView needs
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return [$html, $mail->withLocale($language, fn (): string => (string) $views['text']($mail->buildViewData()))];
}

dataset('mail layout classes', array_combine(
    array_map(fn (string $class): string => class_basename($class), array_keys(mailLayoutEvery('en'))),
    array_map(fn (string $class): array => [$class], array_keys(mailLayoutEvery('en'))),
));

dataset('mail layout languages', ['English' => ['en'], 'Urdu' => ['ur']]);

it('has one of every email in app/Mail', function () {
    $classes = collect(glob(app_path('Mail/*.php')))
        ->map(fn (string $file): string => 'App\\Mail\\'.basename($file, '.php'))
        ->filter(fn (string $class): bool => is_subclass_of($class, Mailable::class) && ! (new ReflectionClass($class))->isAbstract())
        ->sort()->values()->all();

    expect(collect(array_keys(mailLayoutEvery('en')))->sort()->values()->all())->toBe($classes)
        ->and(AccountMail::class)->not->toBeIn(array_keys(mailLayoutEvery('en')));
});

it('frames every email in its language, with the company and the support address in both parts', function (string $class, string $language) {
    [$html, $text] = mailLayoutParts(mailLayoutEvery($language)[$class], $language);
    $rtl = $language === 'ur';
    $dir = $rtl ? 'rtl' : 'ltr';

    expect($html)
        // The page, the outer table and the body cell carry the language's direction (Gmail drops the page's own).
        ->toMatch('~<html xmlns="http://www.w3.org/1999/xhtml" lang="'.$language.'" dir="'.$dir.'"[ >]~')
        ->toMatch('~<table class="wrapper"[^>]*dir="'.$dir.'"~')
        ->toMatch('~<td class="content-cell"[^>]*dir="'.$dir.'" align="'.($rtl ? 'right' : 'left').'"~')
        // The brand's colours, light and dark.
        ->toContain('<meta name="color-scheme" content="light dark">')->toContain('@media (prefers-color-scheme: dark)')
        ->toContain('background-color: #3FB8AF !important')
        // Red only for recording and deleting: no email's button is red.
        ->not->toContain('button-error')->not->toContain('button-red')
        // The footer: the legal pages, then the company and where to write.
        ->toContain('/privacy')->toContain('/terms')
        ->toContain(e(Company::legalName()))
        ->toContain('href="mailto:'.Company::supportEmail().'"')
        ->and($text)->toStartWith('EchoLedger')
        ->toContain(Company::legalName().' · '.Company::supportEmail())
        ->toContain(url('/privacy'))->toContain(url('/terms'))
        ->not->toMatch('~<(a|span|table|td|p|div)\b~');

    if ($rtl) {
        // The legal pages' names in Urdu in both parts, and nothing pinned to the left.
        expect($html)->toContain('رازداری')->toContain('شرائط')->not->toMatch('~<(p|h1|h2|h3)\b[^>]*text-align: left~')
            ->and($text)->toContain('رازداری: ')->toContain('شرائط: ');
    } else {
        expect($text)->toContain('Privacy: ')->toContain('Terms: ');
    }
})->with('mail layout classes')->with('mail layout languages');

it('puts the mark\'s gap and the panel\'s rule on the side the text starts from', function () {
    [$en] = mailLayoutParts(new EmailCodeMail('123456', 'sign_up', 10), 'en');
    [$ur] = mailLayoutParts(new EmailCodeMail('123456', 'sign_up', 10), 'ur');

    expect($en)->toContain('margin-right: 8px')->toMatch('~<table class="panel"[^>]*style="[^"]*border-left: #0F6E6A solid 4px~')
        ->and($ur)->toContain('margin-left: 8px')->not->toContain('margin-right: 8px')
        ->toMatch('~<table class="panel"[^>]*style="[^"]*border-right: #0F6E6A solid 4px~')
        ->not->toMatch('~<table class="panel"[^>]*style="[^"]*border-left: #0F6E6A~');
});

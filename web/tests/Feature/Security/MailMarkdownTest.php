<?php

declare(strict_types=1);

use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\PlanChangeRefundMail;
use App\Mail\SecurityChangeMail;
use App\Mail\ShareReceivedMail;
use App\Mail\UnusualUsageMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Services\Entitlements\UpgradeRequests;

/*
| What one person types goes into an email another person gets: a teammate's name, a recording's title and a note
| (Send to a teammate), a workspace's and an inviter's name (an invitation, to any address). The emails are Markdown;
| what was typed must stay text there: no link, image or button the sender wrote, only the email's own button. A name
| has no reason to hold a web address, and mail apps link a bare one ("evil.example/pay") even in plain text, so the
| names come out unlinkable (WebAddresses), as titles do in the transcript emails.
*/

const SEC_MD_LINK = '[Confirm your account](https://evil.example/login)';
const SEC_MD_IMAGE = '![logo](https://evil.example/pixel.png)';
const SEC_BARE = 'Support at evil.example/pay';

/** The links and images in [$html] that point at the sender's site. */
function secForeignTargets(string $html): array
{
    preg_match_all('~(?:href|src)="(https?://evil\.example[^"]*)"~i', $html, $m);

    return $m[1];
}

it('keeps a teammate\'s name, title and note as text in the "sent you" email', function (string $field) {
    $values = ['sender' => 'Nida', 'what' => 'Weekly call', 'note' => 'Have a listen'];
    $values[$field] = SEC_MD_LINK.' '.SEC_MD_IMAGE;

    $html = (new ShareReceivedMail($values['sender'], $values['what'], false, 'https://app.example.test/app/shared-with-me', $values['note']))->render();

    expect(secForeignTargets($html))->toBe([]);
})->with(['sender', 'what', 'note']);

it('keeps a workspace\'s and an inviter\'s name as text in the invitation email', function (string $field) {
    $values = ['workspace' => 'Acme', 'inviter' => 'Nida'];
    $values[$field] = SEC_MD_LINK.' '.SEC_MD_IMAGE;

    $html = (new InvitationMail($values['workspace'], $values['inviter'], 'https://app.example.test/app/register?invite=x', signUp: true, expires: 'Jan 1, 2027'))->render();

    expect(secForeignTargets($html))->toBe([]);
})->with(['workspace', 'inviter']);

it('makes a bare web address in a teammate\'s name or a recording\'s title unlinkable in the "sent you" email', function (string $field) {
    $values = ['sender' => 'Nida', 'what' => 'Weekly call'];
    $values[$field] = SEC_BARE;

    $mail = new ShareReceivedMail($values['sender'], $values['what'], false, 'https://app.example.test/app/shared-with-me', null);

    expect($mail->render())->not->toContain('evil.example')
        ->and($mail->envelope()->subject)->not->toContain('evil.example');
})->with(['sender', 'what']);

it('makes a bare web address in a workspace\'s or an inviter\'s name unlinkable in the invitation email', function (string $field) {
    $values = ['workspace' => 'Acme', 'inviter' => 'Nida'];
    $values[$field] = SEC_BARE;

    $mail = new InvitationMail($values['workspace'], $values['inviter'], 'https://app.example.test/app/register?invite=x', signUp: true, expires: 'Jan 1, 2027');

    expect($mail->render())->not->toContain('evil.example')
        ->and($mail->envelope()->subject)->not->toContain('evil.example');
})->with(['workspace', 'inviter']);

it('makes a bare web address in a device\'s name or its country unlinkable in the new sign-in email', function (string $field) {
    $values = ['what' => 'Pixel 9, Android', 'country' => 'Pakistan'];
    $values[$field] = 'secure-account.example/verify';

    $mail = new LoginAlertMail($values['what'], 'Jan 1, 2027 at 10:00 AM PKT', '203.0.113.9', $values['country'], 'https://app.example.test/app/profile');

    expect($mail->render())->not->toContain('secure-account.example')
        ->and($mail->envelope()->subject)->not->toContain('secure-account.example');
})->with(['what', 'country']);

it('makes a bare web address in a device\'s, an app\'s or a passkey\'s name unlinkable in the security emails', function (Closure $make) {
    // The names are printed as character references, which mail apps read as the characters: decode before looking.
    $html = html_entity_decode($make(SEC_BARE)->render(), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('Support at')->not->toContain('evil.example');
})->with([
    'the device a change came from' => [fn (string $name) => new SecurityChangeMail(SecurityChangeMail::TWO_FACTOR_OFF, $name, 'https://app.example.test/app/profile')],
    'an app connected' => [fn (string $name) => new SecurityChangeMail(SecurityChangeMail::APP_CONNECTED, $name, 'https://app.example.test/app/profile')],
    'a passkey removed' => [fn (string $name) => new SecurityChangeMail(SecurityChangeMail::PASSKEY_REMOVED, 'Pixel 9', 'https://app.example.test/app/profile', $name)],
    'the passkeys a reset removed' => [fn (string $name) => new SecurityChangeMail(SecurityChangeMail::PASSWORD_RESET, '', 'https://app.example.test/app/profile', removedPasskeys: [$name])],
]);

it('keeps an invisible character by the dot from bringing the link back in the security emails', function (string $name) {
    // The security emails drop invisible characters from a name: the address is made unlinkable after that.
    $html = html_entity_decode((new SecurityChangeMail(SecurityChangeMail::APP_CONNECTED, $name, 'https://app.example.test/app/profile'))->render(), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('Support at')->not->toContain('evil.');
})->with(["Support at evil\u{200B}.example/pay", "Support at evil.\u{00AD}example/pay", "Support at evil\u{2060}.example/pay",
    // Cut at 80 characters: "evil.com1" must not become a bare "evil.com".
    'Support at '.str_repeat('a', 60).' evil.com1']);

it('keeps what a customer wrote as text in the upgrade request email to staff', function (string $field) {
    $values = ['name' => 'Farah', 'payer' => 'Farah Khan', 'transaction' => 'FT1', 'note' => 'Paid today'];
    $values[$field] = SEC_MD_LINK.' '.SEC_MD_IMAGE;

    $html = (new UpgradeRequestAlertMail(UpgradeRequests::ALERT_RECEIPT, 'Receipt for Pro', $values['name'], 'farah@example.test', 'Pro', 'Rs 2,999', 'EL-1234', $values['transaction'], $values['payer'], null, $values['note'], 'https://app.example.test/admin/upgrade-requests'))->render();

    expect(secForeignTargets($html))->toBe([]);
})->with(['name', 'payer', 'transaction', 'note']);

it('keeps a line break in what a customer wrote from starting a heading, rule or list item in the upgrade request email', function () {
    $mail = fn (string $payer, string $note): string => (new UpgradeRequestAlertMail(UpgradeRequests::ALERT_RECEIPT, 'Receipt for Pro', 'Farah', 'farah@example.test', 'Pro', 'Rs 2,999', 'EL-1234', 'FT1', $payer, null, $note, 'https://app.example.test/admin/upgrade-requests'))->render();
    $blocks = fn (string $html): array => array_map(fn (string $tag): int => preg_match_all("~<{$tag}[\\s>]~i", $html), ['h1', 'h2', 'hr', 'li']);

    $plain = $mail('Farah Khan', 'Paid today');
    $forged = $mail("Farah\n===\n- Amount: Rs 1", "Hi\n\n# Approve now\n\n---\n\n- Amount: Rs 0\nAmount due\n---");

    expect($blocks($forged))->toBe($blocks($plain))->and($forged)->not->toContain('Approve now</h');
});

it('makes a bare web address in a customer\'s name unlinkable in the staff emails', function (Closure $make) {
    $mail = $make(SEC_BARE);

    expect($mail->render())->toContain('Support at')->not->toContain('evil.example')
        ->and($mail->envelope()->subject)->not->toContain('evil.example');
})->with([
    'unusual use' => [fn (string $name) => new UnusualUsageMail($name, 'farah@example.test', 9.5, 8, 'https://app.example.test/admin/customers/1')],
    'refund due' => [fn (string $name) => new PlanChangeRefundMail($name, 'farah@example.test', 'Pro', 'EL-1234', 'PKR 2,000', 'https://app.example.test/admin/upgrade-requests')],
    'upgrade request' => [fn (string $name) => new UpgradeRequestAlertMail(UpgradeRequests::ALERT_RECEIPT, 'Receipt for Pro', $name, 'farah@example.test', 'Pro', 'Rs 2,999', 'EL-1234', 'FT1', $name, null, $name, 'https://app.example.test/admin/upgrade-requests')],
]);

it('says which account sent it in the "sent you" email', function () {
    $html = (new ShareReceivedMail('Nida', 'Weekly call', false, 'https://app.example.test/app/shared-with-me', null, 'nida@example.test'))->render();

    expect($html)->toContain('Sent from the account nida@example.test');
});

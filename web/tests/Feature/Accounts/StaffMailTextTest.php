<?php

declare(strict_types=1);

use App\Mail\PlanChangeRefundMail;
use App\Mail\UnusualUsageMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Services\Entitlements\UpgradeRequests;
use Illuminate\Mail\Mailable;

/*
| The staff emails show what a customer typed exactly as typed: no stray backslash before an underscore or a star (the
| emails' own encoding and a second escape used to double up), and still no link, emphasis or HTML made from it. The
| staff emails are in English only.
*/

const STAFF_MAIL_TYPED = '_ * \ [x](https://example.com) <b>hi</b> **bold**';

/** @return array{0: string, 1: string, 2: string} [$mail]'s HTML, that HTML as a reader sees it, and its plain-text part */
function staffMailParts(Mailable $mail): array
{
    $html = $mail->render();
    $views = (new ReflectionMethod($mail, 'buildView'))->invoke($mail);

    return [$html, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), (string) $views['text']($mail->buildViewData())];
}

/** @return list<int> how many links, emphasis, code and images [$html] holds */
function staffMailMarkup(string $html): array
{
    return array_map(fn (string $tag): int => preg_match_all("~<{$tag}[\\s>]~i", $html), ['a', 'strong', 'em', 'b', 'code', 'img']);
}

function staffUpgradeAlert(string $typed, string $transaction = 'FT_2026_001'): UpgradeRequestAlertMail
{
    return new UpgradeRequestAlertMail(UpgradeRequests::ALERT_RECEIPT, 'Receipt for Pro', $typed, 'farah_k@example.test', 'Pro', 'Rs 2,999', 'EL-1234',
        $transaction, $typed, null, $typed, 'https://app.example.test/admin/upgrade-requests');
}

it('shows what a customer typed as typed in the staff emails, with no stray backslash and nothing made from it', function (Closure $make) {
    [$html, $seen, $text] = staffMailParts($make(STAFF_MAIL_TYPED));
    [$plain] = staffMailParts($make('Farah Khan'));

    foreach ([$seen, $text] as $part) {
        expect($part)->toContain('farah_k@example.test')->toContain('_ * \ [x](')->toContain('<b>hi</b> **bold**')
            ->not->toContain('\_')->not->toContain('\*')->not->toContain('\\\\ ');
    }
    expect(staffMailMarkup($html))->toBe(staffMailMarkup($plain));
})->with([
    'upgrade request' => [fn (string $typed) => staffUpgradeAlert($typed)],
    'refund due' => [fn (string $typed) => new PlanChangeRefundMail($typed, 'farah_k@example.test', 'Pro', 'EL-1234', 'PKR 2,000', 'https://app.example.test/admin/upgrade-requests')],
    'unusual use' => [fn (string $typed) => new UnusualUsageMail($typed, 'farah_k@example.test', 9.5, 8, 'https://app.example.test/admin/customers/1')],
]);

it('gives staff the transaction ID and our own values as typed, to match against the bank', function () {
    [, $seen, $text] = staffMailParts(staffUpgradeAlert('Farah Khan'));

    foreach ([$seen, $text] as $part) {
        expect($part)->toContain('Transaction ID: FT_2026_001')->toContain('Reference: EL-1234')->toContain('Amount: Rs 2,999')
            ->toContain('Farah Khan (farah_k@example.test)')->not->toContain('\\');
    }
    // A blank detail is left out, as before.
    expect(staffMailParts(staffUpgradeAlert('Farah Khan', ''))[1])->not->toContain('Transaction ID');
});

it('names the refund and the unusual use with our own values as typed', function () {
    expect(staffMailParts(new PlanChangeRefundMail('Farah Khan', 'farah_k@example.test', 'Pro', 'EL-1234', 'PKR 2,000', 'https://app.example.test/admin/upgrade-requests'))[1])
        ->toContain('Farah Khan (farah_k@example.test) cancelled their move to Pro')->toContain('They paid PKR 2,000 for it (reference EL-1234)')
        ->and(staffMailParts(new UnusualUsageMail('Farah Khan', 'farah_k@example.test', 9.5, 8, 'https://app.example.test/admin/customers/1'))[1])
        ->toContain('Farah Khan (farah_k@example.test) recorded 9.5 hours in the last 24 hours')->toContain('more than 8 hours a day');
});

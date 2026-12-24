<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Entitlements\UpgradeRequests;
use App\Support\MailText;
use App\Support\WebAddresses;
use Illuminate\Support\HtmlString;

/**
 * To each member of staff who answers upgrade requests, at once (owner decision of 23 Dec 2026): a new upgrade or
 * storage request, a receipt sent for one (or sent again after staff asked), or a plan switched on at once with a
 * promo code. The bell notice says the same; Admin panel › Upgrade requests is where it is answered.
 */
final class UpgradeRequestAlertMail extends AccountMail
{
    /** The customer's name, any web address in it unlinkable (SW-34). */
    public readonly string $name;

    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        string $name,
        public readonly string $email,
        public readonly string $what,
        public readonly string $amount,
        public readonly string $reference,
        public readonly ?string $transaction,
        public readonly ?string $payer,
        public readonly ?string $promo,
        public readonly ?string $note,
        public readonly string $url,
    ) {
        $this->name = WebAddresses::unlinked(self::oneLine($name));
    }

    /** [$text] on one line, so a line break in what the customer typed cannot start a heading, a rule or a list item. */
    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    protected function subjectLine(): string
    {
        return "{$this->title} from {$this->name}";
    }

    protected function template(): string
    {
        return 'mail.upgrade-request-alert';
    }

    protected function data(): array
    {
        // What the customer wrote (their name, the transfer's details, their message) never becomes a link, emphasis or a
        // heading, and reads as typed (MailText: escaped once). It goes to the view under its own key: Mailable hands
        // each public property to the view by its name, over anything data() gives under that name, so the raw values
        // must not share a name with the escaped ones. Their account's address and our own values are only escaped.
        $md = fn (?string $text): ?HtmlString => filled($text) ? MailText::of($text) : null;
        $typed = fn (?string $text): ?HtmlString => filled($text) ? $md(WebAddresses::unlinked(self::oneLine($text))) : null;

        return [
            'alert' => [
                'title' => $md($this->title),
                'name' => $md($this->name),
                'email' => $md($this->email),
                'what' => $md($this->what),
                'amount' => $md($this->amount),
                'reference' => $md($this->reference),
                'transaction' => $typed($this->transaction),
                'payer' => $typed($this->payer),
                'promo' => $md($this->promo),
                'note' => $typed($this->note),
                'next' => match ($this->kind) {
                    UpgradeRequests::ALERT_REQUESTED => 'They have the payment details and a receipt to send. You can approve it once the money is in.',
                    UpgradeRequests::ALERT_RECEIPT, UpgradeRequests::ALERT_RECEIPT_AGAIN => 'Check the receipt against your account, then approve it or ask for a new receipt.',
                    default => 'Nothing to approve: the promo code paid for it. It is here so you know.',
                },
            ],
        ];
    }
}

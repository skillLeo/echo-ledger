<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\MailText;
use App\Support\WebAddresses;

/**
 * To the staff who answer upgrade requests (since 2.0.0-ap): a customer cancelled a plan change they had paid for,
 * before it started, so the payment is to be refunded.
 */
final class PlanChangeRefundMail extends AccountMail
{
    /** The customer's name, any web address in it unlinkable (SW-34). */
    public readonly string $name;

    public function __construct(
        string $name,
        public readonly string $email,
        public readonly string $plan,
        public readonly string $reference,
        public readonly string $amount,
        public readonly string $url,
    ) {
        $this->name = WebAddresses::unlinked($name);
    }

    protected function subjectLine(): string
    {
        return "Refund due: {$this->name} cancelled their move to {$this->plan}";
    }

    protected function template(): string
    {
        return 'mail.plan-change-refund';
    }

    protected function data(): array
    {
        // What the customer wrote (their name) never becomes a link, emphasis or a heading, and reads as typed (MailText).
        // Under its own key: the view gets each public property by its name, over anything data() gives under that name.
        return ['refund' => ['name' => MailText::of($this->name), 'email' => MailText::of($this->email), 'plan' => MailText::of($this->plan),
            'reference' => MailText::of($this->reference), 'amount' => MailText::of($this->amount)]];
    }
}

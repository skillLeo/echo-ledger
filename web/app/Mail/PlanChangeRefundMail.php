<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\TranscriptExporter;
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
        // What the customer wrote (their name) never becomes a link or a heading in the Markdown email.
        $md = fn (string $text): string => TranscriptExporter::mdEscape($text);

        return ['name' => $md($this->name), 'email' => $md($this->email), 'plan' => $md($this->plan), 'reference' => $md($this->reference), 'amount' => $this->amount, 'url' => $this->url];
    }
}

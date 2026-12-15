<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * To the staff who answer upgrade requests (since 2.0.0-ap): a customer cancelled a plan change they had paid for,
 * before it started, so the payment is to be refunded.
 */
final class PlanChangeRefundMail extends AccountMail
{
    public function __construct(
        public readonly string $name,
        public readonly string $email,
        public readonly string $plan,
        public readonly string $reference,
        public readonly string $amount,
        public readonly string $url,
    ) {}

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
        return ['name' => $this->name, 'email' => $this->email, 'plan' => $this->plan, 'reference' => $this->reference, 'amount' => $this->amount, 'url' => $this->url];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

/** One press of the owner on "Send": to one person, one way. As it was typed; SendPage checks it. */
final readonly class Order
{
    /**
     * @param  string  $to  who gets it, by the id they have on the page
     * @param  list<string>  $answers  who must say yes; it counts only with the press that sends the page
     * @param  string  $seen  the fingerprint of the page the owner looked at
     * @param  bool|null  $locks  null: the press is on the page that waits, for the same message once more
     * @param  string  $press  one for each form that was shown: the same press twice is one email and one reminder
     */
    public function __construct(
        public How $how,
        public string $to,
        public array $answers,
        public string $seen,
        public string $press,
        public string $language,
        public string $message,
        public string $phone = '',
        public string $email = '',
        public string $last4 = '',
        public ?bool $locks = null,
        public bool $isReminder = false,
    ) {}
}

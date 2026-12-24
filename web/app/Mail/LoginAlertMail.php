<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\WebAddresses;

/**
 * A new device signed in to the account, or the console was opened from a browser it had not seen before. Whoever
 * signed in chose the device's name, so any web address in it (or in the country) comes out unlinkable (SW-34).
 */
final class LoginAlertMail extends AccountMail
{
    public readonly string $what;

    public readonly ?string $country;

    public function __construct(
        string $what,
        public readonly string $when,
        public readonly ?string $ip,
        ?string $country,
        public readonly string $devicesUrl,
    ) {
        $this->what = WebAddresses::unlinked($what);
        $this->country = $country === null ? null : WebAddresses::unlinked($country);
    }

    protected function subjectLine(): string
    {
        return __('New sign-in: :what', ['what' => $this->what]);
    }

    protected function template(): string
    {
        return 'mail.login-alert';
    }

    protected function data(): array
    {
        return ['what' => $this->what, 'when' => $this->when, 'ip' => $this->ip, 'country' => $this->country, 'devicesUrl' => $this->devicesUrl];
    }
}

<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Services\Accounts\Welcome;
use Illuminate\Auth\Events\Verified;

/** An address confirmed for the first time (the console's link, or a code that signs in): the welcome, when it is due. */
final class SendWelcomeMail
{
    public function __construct(private readonly Welcome $welcome) {}

    public function handle(Verified $event): void
    {
        if ($event->user instanceof User) {
            $this->welcome->send($event->user);
        }
    }
}

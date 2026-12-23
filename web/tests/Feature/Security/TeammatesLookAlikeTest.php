<?php

declare(strict_types=1);

use App\Mail\ShareReceivedMail;
use App\Models\SentItem;
use App\Models\User;
use App\Services\Sharing\Teammates;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/*
| "Send to a teammate" gives a recording or a project to the account whose address is the one typed, letter for letter.
| A database whose comparison ignores accents (MariaDB's utf8mb4_unicode_ci: á = a, ß = ss) must not hand it to an
| account someone made with a look-alike of that address. Run these against MariaDB too; SQLite cannot show it.
*/

dataset('look-alike accounts', [
    'accent in the name' => 'álissa@example.test',
    'accent in the domain' => 'alissa@exämple.test',
    'ß for ss' => 'alißa@example.test',
]);

beforeEach(function () {
    Mail::fake();
    $this->sender = Fx::user();
    $this->phone = Fx::device($this->sender);
});

/** Whether [$user] got anything sent to them, in Shared with me or by email. */
function secReceivedAnything(User $user): bool
{
    return SentItem::query()->where('to_user_id', $user->id)->exists()
        || Mail::queued(ShareReceivedMail::class, fn (ShareReceivedMail $m): bool => $m->hasTo($user->email))->isNotEmpty();
}

it('never sends a recording from the console to a look-alike account of the address typed', function (string $squatted) {
    $squatter = Fx::user(['email' => $squatted, 'email_verified_at' => now()]);

    app(Teammates::class)->send($this->sender, Fx::session($this->sender, $this->phone), ['alissa@example.test'], 'For you');

    expect(secReceivedAnything($squatter))->toBeFalse();
})->with('look-alike accounts');

it('never sends a recording from the apps to a look-alike account of the address typed', function (string $squatted) {
    $squatter = Fx::user(['email' => $squatted, 'email_verified_at' => now()]);
    $session = Fx::session($this->sender, $this->phone);

    $this->api(Fx::token($this->phone))->postJson("/api/sessions/{$session->id}/send", ['to' => ['alissa@example.test']]);

    expect(secReceivedAnything($squatter))->toBeFalse();
})->with('look-alike accounts');

it('never sends a project from the apps to a look-alike account of the address typed', function (string $squatted) {
    $squatter = Fx::user(['email' => $squatted, 'email_verified_at' => now()]);
    $project = Fx::client($this->sender);

    $this->api(Fx::token($this->phone))->postJson("/api/clients/{$project->id}/send", ['to' => ['alissa@example.test']]);

    expect(secReceivedAnything($squatter))->toBeFalse();
})->with('look-alike accounts');

it('still sends to the account whose address is the one typed, in any letter case', function () {
    $teammate = Fx::user(['email' => 'alissa@example.test', 'email_verified_at' => now()]);

    app(Teammates::class)->send($this->sender, Fx::session($this->sender, $this->phone), ['Alissa@Example.test'], null);

    expect(secReceivedAnything($teammate))->toBeTrue();
});

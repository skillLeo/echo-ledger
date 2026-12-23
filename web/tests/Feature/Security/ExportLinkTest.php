<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Mail\ExportReadyMail;
use App\Models\AccountExport;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| "Export my data" is the whole account in one ZIP. The emailed link may travel (forwarded mail, mail scanners, logs,
| history), so on its own it must not hand the ZIP to whoever holds it: it asks for the sign-in. The link that does
| serve the ZIP lives for minutes and works once.
*/

uses(InteractsWithDeviceApi::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** Starts an export of [$user]'s account through the API; returns the export id and the apps' token. */
function secStartExport(object $test, $user): array
{
    [, $token] = $test->enroll($user);
    $id = (string) $test->asToken($token)->postJson('/api/account/export')->assertStatus(202)->json('id');

    return [$id, $token];
}

it('gives no ZIP to someone who only has the emailed export link', function () {
    $user = Fx::user();
    secStartExport($this, $user);
    $emailed = null;
    Mail::assertQueued(ExportReadyMail::class, function (ExportReadyMail $mail) use (&$emailed): bool {
        $emailed = $mail->url;

        return true;
    });

    $this->app['auth']->forgetGuards();
    $this->flushHeaders();
    $response = $this->get((string) $emailed);

    expect($response->getStatusCode() === 200 && str_contains((string) $response->headers->get('Content-Type'), 'zip'))->toBeFalse();
});

it('serves the ZIP from a link that lives for minutes and works once', function () {
    $user = Fx::user();
    [$id, $token] = secStartExport($this, $user);
    $url = (string) $this->asToken($token)->getJson('/api/account/export/'.$id)->assertOk()->json('url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $this->app['auth']->forgetGuards();
    $this->flushHeaders();
    $first = $this->get($url);
    $second = $this->get($url);

    expect((int) ($query['expires'] ?? PHP_INT_MAX))->toBeLessThanOrEqual(now()->addMinutes(10)->timestamp)
        ->and($first->getStatusCode())->toBe(200)
        ->and($second->getStatusCode() === 200 && str_contains((string) $second->headers->get('Content-Type'), 'zip'))->toBeFalse();
});

it('sends a used link to Privacy & data, where the owner gets a new one, and never lets a link outlive the export', function () {
    $user = Fx::user();
    [$id, $token] = secStartExport($this, $user);
    $url = fn (): string => (string) $this->asToken($token)->getJson('/api/account/export/'.$id)->assertOk()->json('url');
    $used = $url();
    $this->app['auth']->forgetGuards();
    $this->flushHeaders();
    $this->get($used)->assertOk();

    $this->get($used)->assertRedirect(EditProfile::settingsUrl('privacy', 'privacy.export'));
    $this->get($url())->assertOk()->assertHeader('Content-Type', 'application/zip');

    // One instant for the export's end and the link's, so a second passing between them cannot split the two.
    $this->freezeTime();
    AccountExport::query()->whereKey($id)->update(['expires_at' => now()->addMinutes(3)]);
    parse_str((string) parse_url($url(), PHP_URL_QUERY), $query);
    expect((int) $query['expires'])->toBe(now()->addMinutes(3)->timestamp);
});

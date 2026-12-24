<?php

declare(strict_types=1);

use App\Mail\StaffNoticeMail;
use App\Mail\UpgradeDecidedMail;
use App\Models\FreemiusLicense;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/freemius_helpers.php';

/*
 * Freemius webhook bodies as they arrive, replayed byte for byte from tests/Fixtures/freemius: every field of Freemius's
 * Event, License, Payment and User objects (its API's OpenAPI schemas: ids as strings, dates "Y-m-d H:i:s" in UTC,
 * amounts as numbers, `environment` 0 for production) inside the event's `objects` and `data`, as its webhook
 * samples read them. Pretty-printed, UTF-8 as it is and with slashes unescaped, so a body re-encoded before its
 * signature is checked would fail. Replace them with events captured from the Freemius sandbox once it exists
 * (docs/runbooks/CARD_SANDBOX_TEST.md, step 7).
 */

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow(Carbon::parse('2027-01-15 09:59:00', 'UTC'));
    $this->staff = Fx::superAdmin(['email' => 'owner@example.test']);
    $this->person = Fx::user(['name' => 'Nida Shah', 'email' => 'nida.shah@example.test']);
    $this->workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $this->workspace->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
    fsxConfigure();
    fsxMapPlans();
    app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->person->id], 'off');
    $this->request = fsxStartedRequest($this->person);
    Mail::fake();
});

afterEach(fn () => Carbon::setTestNow());

/** The raw body of fixture [$name], as Freemius sends it. */
function fsrBody(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/freemius/{$name}.json"));
}

/** POSTs fixture [$name] at the time it was made, signed over its raw bytes with the made-up secret key. */
function fsrReplay(object $test, string $name): TestResponse
{
    $body = fsrBody($name);
    Carbon::setTestNow(Carbon::parse((string) json_decode($body, true)['created'], 'UTC'));

    return fsxPost($test, $body, fsxSign($body));
}

/** [$workspace]'s plan key and end, as stored. */
function fsrPlan(Workspace $workspace): array
{
    $workspace = $workspace->fresh();

    return [Plan::query()->whereKey($workspace->plan_id)->value('key'), $workspace->plan_expires_at?->toDateTimeString()];
}

it('keeps fixtures that only a check of the raw body accepts', function () {
    foreach (['license-created', 'payment-created', 'license-cancelled', 'license-expired', 'payment-refund', 'license-deleted'] as $name) {
        $body = fsrBody($name);
        expect(json_decode($body, true))->toBeArray()
            ->and((string) json_encode(json_decode($body, true)))->not->toBe($body, "{$name} reads the same re-encoded");
    }
});

it('turns the plan on from a bought license, keeps it through the cancel, and ends it when the license expires', function () {
    // Bought: Pro until the license's expiration and the grace after it, the request approved as a bank transfer is.
    fsrReplay($this, 'license-created')->assertOk()->assertExactJson(['received' => true]);
    expect(fsrPlan($this->workspace))->toBe(['pro', '2027-02-16 10:00:00'])
        ->and($this->request->fresh()->status)->toBe(UpgradeRequest::APPROVED);
    Mail::assertQueued(UpgradeDecidedMail::class, fn (UpgradeDecidedMail $m): bool => $m->hasTo('nida.shah@example.test'));

    // Its payment is kept on the license, to tell a full refund from a partial one later.
    fsrReplay($this, 'payment-created')->assertOk();
    expect(FreemiusLicense::query()->sole()->only(['fs_license_id', 'last_payment_id', 'last_payment_gross']))
        ->toBe(['fs_license_id' => '5001', 'last_payment_id' => '6100', 'last_payment_gross' => 12.0]);

    // Cancelled: no renewal, but what was paid for runs to its end.
    fsrReplay($this, 'license-cancelled')->assertOk();
    expect(fsrPlan($this->workspace))->toBe(['pro', '2027-02-16 10:00:00']);

    // Expired: the plan ends at once.
    fsrReplay($this, 'license-expired')->assertOk();
    expect(fsrPlan($this->workspace))->toBe([Plan::defaultPlan()->key, null])
        ->and(FreemiusLicense::query()->sole()->ended_at)->not->toBeNull();
    Mail::assertQueued(UpgradeDecidedMail::class, 1);
});

it('ends the plan when the payment is refunded in full, and a deleted license changes nothing more', function () {
    fsrReplay($this, 'license-created')->assertOk();
    fsrReplay($this, 'payment-created')->assertOk();

    fsrReplay($this, 'payment-refund')->assertOk();
    expect(fsrPlan($this->workspace))->toBe([Plan::defaultPlan()->key, null]);
    Mail::assertQueued(StaffNoticeMail::class, fn (StaffNoticeMail $m): bool => str_contains($m->body, 'payment 6201') && str_contains($m->body, 'Their card plan ended now.'));

    // license.deleted names its license only in `data`.
    fsrReplay($this, 'license-deleted')->assertOk();
    expect(fsrPlan($this->workspace))->toBe([Plan::defaultPlan()->key, null])->and(FreemiusLicense::query()->count())->toBe(1);
});

it('refuses a replayed, changed, unsigned or re-encoded event, and applies the real one once', function () {
    $body = fsrBody('license-created');
    Carbon::setTestNow(Carbon::parse('2027-01-15 10:00:00', 'UTC'));

    // Unsigned, signed over another body, or over the same event re-encoded: refused, nothing stored or applied.
    fsxPost($this, $body, '')->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
    fsxPost($this, str_replace('"Shāh"', '"Shah"', $body), fsxSign($body))->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
    fsxPost($this, $body, fsxSign((string) json_encode(json_decode($body, true))))->assertStatus(401);
    fsxPost($this, $body, fsxSign($body, 'sk_another_products_secret'))->assertStatus(401);
    expect(fsrPlan($this->workspace))->toBe(['free', null]);

    // The real one, then the same delivery again: applied once.
    fsxPost($this, $body, fsxSign($body))->assertOk()->assertExactJson(['received' => true]);
    fsxPost($this, $body, fsxSign($body))->assertOk()->assertJsonPath('duplicate', true);
    expect(fsrPlan($this->workspace))->toBe(['pro', '2027-02-16 10:00:00']);
    Mail::assertQueued(UpgradeDecidedMail::class, 1);
});

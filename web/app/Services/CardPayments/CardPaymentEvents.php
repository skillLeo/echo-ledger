<?php

declare(strict_types=1);

namespace App\Services\CardPayments;

use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\FreemiusLicense;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a verified Freemius event does (FreemiusWebhookController stores it, ProcessFreemiusWebhookJob runs it here).
 * Access follows the license, never the subscription:
 * - license.created, .updated, .extended, .shortened, .plan.changed and .cancelled: the workspace is on our plan for
 *   the license's Freemius plan until the license's expiration and GRACE_HOURS more, so a renewal whose event comes
 *   late never drops the person (cancelled is noted; the plan stays until then). The first one for a request that went
 *   to card checkout approves that request exactly as staff approve a bank transfer (UpgradeRequests::approveByCard()),
 *   only when the license's plan is the plan asked for (else staff are told); later ones change the workspace's plan
 *   or end date only when they differ, so the same state twice changes nothing and tells nobody twice, and only while
 *   the workspace is still on the plan this license last gave it, or back on the default plan only because this
 *   license's own end passed (a renewal that came late): a plan staff or a bank transfer gave since is never
 *   overwritten (staff are told).
 * - license.expired and .deleted: the license has ended. The workspace goes on the best plan of another card license
 *   of it that still runs, else off the paid plan the way an expiring bank plan does (UpgradeRequests::endPlan()). An
 *   ended license comes back only with an event newer than its end that grants it until later than it ran when it
 *   ended (a renewal); at the same time, the end wins. An end for a license not matched yet is kept, so a grant of it
 *   delivered late cannot bring it back.
 * - payment.created: the license's last payment and its amount are kept, to tell a full refund from a partial one.
 * - payment.refund: a full refund of the license's last payment ends the card plan at once, as license.deleted does;
 *   a partial one, or one that cannot be told, changes nothing. payment.dispute.created ends it at once. Either way
 *   the staff who answer upgrade requests are told (bell and email). A plan staff or a bank transfer gave stays.
 * - anything else: nothing.
 * Test payments (Freemius's sandbox): a license from a checkout opened in test mode (UpgradeRequest::card_sandbox), or
 * an event Freemius marks as not live (`is_live` false), counts only while test mode is on; afterwards it is ignored
 * (a license not matched yet, from a checkout opened in test mode: staff are told, in case it was paid for real). An
 * event without a readable `created` is ignored: it could not be put in order with the others.
 * The account is the one with the license's email (letters in either case); its workspace is the one of that account's
 * latest plan request that went to card checkout for the license's Freemius plan. Without such an account or request,
 * or for a Freemius plan we don't map, staff are told and nothing changes. Each license's state is kept in
 * freemius_licenses; an event older than the newest one applied to its license is ignored.
 */
final class CardPaymentEvents
{
    /** The license events that set the plan: the license's own, until its expiration. */
    public const LICENSE_STATE = ['license.created', 'license.updated', 'license.extended', 'license.shortened', 'license.plan.changed', 'license.cancelled'];

    /** The license events that end the paid plan. */
    public const LICENSE_ENDED = ['license.expired', 'license.deleted'];

    /** The payment events staff hear of: a full refund or a dispute ends the card plan at once. */
    public const PAYMENT_ALERTS = ['payment.refund', 'payment.dispute.created'];

    /** The payment event kept on its license, to tell a full refund from a partial one. */
    public const PAYMENT_MADE = 'payment.created';

    /**
     * Hours a card plan runs past its license's expiration, so a renewal whose event comes late never drops the person;
     * license.expired ends it at once.
     */
    public const GRACE_HOURS = 24;

    /** What handle() did, for the log of the event. */
    public const APPLIED = 'applied';

    public const UNCHANGED = 'unchanged';

    public const ENDED = 'ended';

    public const OUT_OF_ORDER = 'out_of_order';

    /** A license event for a license that has ended, not newer than its end or not granting it again. */
    public const ALREADY_ENDED = 'already_ended';

    /** A license ended while another card license of the workspace still runs: the workspace is on that one's plan. */
    public const MOVED = 'moved';

    public const STAFF_TOLD = 'staff_told';

    public const IGNORED = 'ignored';

    /** Kept on a license (a payment, or an end before the license was matched); no plan changed. */
    public const NOTED = 'noted';

    /** A test (sandbox) payment while test mode is off. */
    public const TEST_IGNORED = 'test_ignored';

    public function __construct(
        private readonly Freemius $freemius,
        private readonly UpgradeRequests $requests,
        private readonly AuditLog $audit,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * Applies one verified event; one of the outcomes above.
     *
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): string
    {
        $type = is_string($event['type'] ?? null) ? $event['type'] : '';
        // When it happened at Freemius, never later than now: a clock ahead there cannot make the next event look older
        // than this one. Without a readable time it could not be put in order with the others: ignored.
        $at = self::createdAt($event);
        if ($at === null) {
            return self::IGNORED;
        }
        $at = $at->isFuture() ? now() : $at;

        return match (true) {
            in_array($type, self::LICENSE_STATE, true) => $this->licenseState($type, $event, $at),
            in_array($type, self::LICENSE_ENDED, true) => $this->licenseEnded($type, $event, $at),
            $type === self::PAYMENT_MADE => $this->paymentMade($event),
            in_array($type, self::PAYMENT_ALERTS, true) => $this->paymentAlert($type, $event, $at),
            default => self::IGNORED,
        };
    }

    /**
     * The event's `created` (a "Y-m-d H:i:s" time in UTC), or null when it is missing or unreadable.
     *
     * @param  array<string, mixed>  $event
     */
    public static function createdAt(array $event): ?Carbon
    {
        $created = $event['created'] ?? null;
        if (! is_string($created) || trim($created) === '') {
            return null;
        }
        try {
            $parsed = Carbon::createFromFormat('Y-m-d H:i:s', trim($created), 'UTC');
        } catch (Throwable) {
            $parsed = null;
        }
        if (! $parsed instanceof Carbon) {
            try {
                $parsed = Carbon::parse(trim($created), 'UTC');
            } catch (Throwable) {
                return null;
            }
        }

        return $parsed->utc();
    }

    /** @param  array<string, mixed>  $event */
    private function licenseState(string $type, array $event, Carbon $at): string
    {
        $license = self::object($event, 'license');
        $licenseId = Freemius::id($license['id'] ?? null) ?? Freemius::id(self::data($event)['license_id'] ?? null);
        if ($licenseId === null) {
            return self::IGNORED;
        }
        if ($license === []) {
            // A cancellation that names only the license: noted, the plan stays until the license's end.
            return $type === 'license.cancelled' ? $this->noteCancelled($licenseId, $at) : self::IGNORED;
        }
        $fsPlanId = Freemius::id($license['plan_id'] ?? null);
        [$readable, $expiration] = self::expiration($license);
        $cancelled = $type === 'license.cancelled' || filter_var($license['is_cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $fsUser = self::object($event, 'user');
        $email = is_string($fsUser['email'] ?? null) ? trim($fsUser['email']) : '';
        $fsUserId = Freemius::id($fsUser['id'] ?? null) ?? Freemius::id($license['user_id'] ?? null) ?? Freemius::id($event['user_id'] ?? null);
        $live = self::live($event);

        return DB::transaction(function () use ($licenseId, $fsPlanId, $readable, $expiration, $cancelled, $email, $fsUserId, $at, $live): string {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if ($row instanceof FreemiusLicense && $row->last_event_at !== null && $at->lessThan($row->last_event_at)) {
                return self::OUT_OF_ORDER;
            }
            // Ended (expired, deleted, refunded): only an event newer than the end that grants the license until later
            // than it ran when it ended (a renewal) brings it back; one from the same second loses to the end.
            if ($row instanceof FreemiusLicense && $row->ended_at !== null
                && (! $at->greaterThan($row->ended_at) || ! $readable || ! self::grants($expiration) || ! self::runsLonger($expiration, $row->expiration))) {
                return self::ALREADY_ENDED;
            }
            // Whose it is: the license as matched before, else the account with its email and that account's checkout.
            $matched = $row instanceof FreemiusLicense && $row->user_id !== null && $row->user instanceof User;
            // Where this license's own end was before this event (its expiration and the grace), for a renewal that
            // comes after the hourly plan run put the workspace back on the default plan.
            $previousEnd = $matched ? self::endsAt($row->expiration) : null;
            if ($matched) {
                $customer = $row->user;
                $request = $row->upgradeRequest;
                $workspaceId = $row->workspace_id;
            } else {
                $customer = $email !== '' ? User::byEmail($email) : null;
                if (! $customer instanceof User) {
                    $this->alert('Card payment for an unknown account', "Freemius license {$licenseId} for ".($email !== '' ? $email : 'an account with no email')
                        .' (Freemius plan '.($fsPlanId ?? '?').'): no account here has that email. Nothing was changed.', null);

                    return self::STAFF_TOLD;
                }
                $request = $fsPlanId === null ? null : UpgradeRequest::query()->forPlans()->where('user_id', $customer->id)->where('card_plan_id', $fsPlanId)
                    ->whereNotNull('card_started_at')->orderByDesc('card_started_at')->orderByDesc('created_at')->first();
                if (! $request instanceof UpgradeRequest) {
                    $this->alert('Card payment with no request: '.self::who($customer), self::who($customer, true).' paid for Freemius plan '.($fsPlanId ?? '?')
                        ." (license {$licenseId}), but none of their requests went to card checkout for it. Nothing was changed.", $customer);

                    return self::STAFF_TOLD;
                }
                $workspaceId = $request->workspace_id;
            }
            // Test payments count only while test mode is on. What Freemius says decides; else the license's own mark once
            // it is matched. Before that, when Freemius does not say it is live, it may be a test (a test checkout link
            // carries no email or plan of its own, so one left open can be paid later, for another plan or account) when
            // this person ever opened a checkout in test mode, or test mode was on lately (Freemius::testModeRecent()).
            // Only a sign of a test marks the license as one for good; test mode on lately alone sends it to staff.
            $test = $live === false || ($live === null && ($matched ? $row->sandbox
                : UpgradeRequest::query()->where('user_id', $customer->id)->where('card_sandbox', true)->exists()));
            $maybeTest = $test || ($live === null && ! $matched && $this->freemius->testModeRecent());
            if ($maybeTest && ! $this->freemius->sandbox()) {
                if ($live === false) {
                    logger()->info('Ignored a test card payment event: test mode is off', ['license' => $licenseId]);

                    return self::TEST_IGNORED;
                }
                // Held, not dropped: kept as a possible test (so its later events stay held too, whenever they come) and
                // told to staff, so a real payment approved by hand never loses a renewal without anyone knowing.
                FreemiusLicense::query()->updateOrCreate(['fs_license_id' => $licenseId], [
                    'user_id' => $customer->id, 'workspace_id' => $workspaceId, 'upgrade_request_id' => $request?->id,
                    'plan_key' => $this->freemius->planFor($fsPlanId)?->key, 'fs_plan_id' => $fsPlanId, 'sandbox' => true, 'last_event_at' => $at,
                    'expiration' => $readable ? $expiration : now(),
                ]);
                $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." has Freemius license {$licenseId}, and it may be a test payment: "
                    .($matched ? 'it is held as one' : ($test ? 'they opened a card checkout in test mode' : 'test mode was on less than '.Freemius::SANDBOX_DOUBT_DAYS.' days ago'))
                    .', and Freemius did not say it is live. Nothing was changed. If Freemius shows a real payment for it, change their plan by hand.', $customer);

                return self::STAFF_TOLD;
            }
            $plan = $this->freemius->planFor($fsPlanId);
            if (! $plan instanceof Plan) {
                $this->alert('Card payment for a plan that is not mapped: '.self::who($customer), 'Freemius plan '.($fsPlanId ?? '?')." (license {$licenseId}) is not mapped to any plan on Admin › Plans › Card payments. Nothing was changed for "
                    .self::who($customer, true).'.', $customer);

                return self::STAFF_TOLD;
            }
            if (! $readable) {
                $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." paid for {$plan->name} by card (license {$licenseId}), but its end date could not be read. Nothing was changed.", $customer);

                return self::STAFF_TOLD;
            }
            // Only the plan asked for: plan IDs changed on Admin › Plans since the checkout never give another one. Nothing
            // is kept of such a license, so it never stands in for another either.
            if ($request instanceof UpgradeRequest && (! $matched || ! $request->isDecided()) && $plan->key !== $request->plan) {
                $asked = (string) (Plan::query()->where('key', $request->plan)->value('name') ?? $request->plan);
                $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." paid by card for Freemius plan {$fsPlanId} (license {$licenseId}), which is {$plan->name} on Admin › Plans › Card payments now, but their request was for {$asked}. "
                    .'It was not switched on by itself: check the Freemius plan IDs, then approve or change it by hand.', $customer);

                return self::STAFF_TOLD;
            }
            $row = FreemiusLicense::query()->updateOrCreate(['fs_license_id' => $licenseId], [
                'user_id' => $customer->id, 'workspace_id' => $workspaceId, 'upgrade_request_id' => $request?->id,
                'plan_key' => $plan->key, 'fs_plan_id' => (string) $fsPlanId, 'fs_user_id' => $fsUserId ?? $row?->fs_user_id,
                'expiration' => $expiration, 'is_cancelled' => $cancelled, 'last_event_at' => $at, 'ended_at' => null, 'sandbox' => $maybeTest,
            ]);

            return $this->apply($row, $customer, $plan, self::endsAt($expiration), $request, $previousEnd);
        });
    }

    /**
     * The license's state on the account: the request it paid for approved, the first time (as staff approve a bank
     * transfer), else the workspace's plan and end date set when they differ, while the workspace is still on the plan
     * this license last gave it (or back on the default plan only because this license's own end, [$previousEnd], passed).
     * [$until] is the license's expiration and the grace.
     */
    private function apply(FreemiusLicense $row, User $customer, Plan $plan, ?Carbon $until, ?UpgradeRequest $request, ?Carbon $previousEnd): string
    {
        // The first time: the request flow says the workspace waits for this payment, and approving checks the rest.
        if ($request instanceof UpgradeRequest && ! $request->isDecided()) {
            try {
                $this->requests->approveByCard($request, $plan, $until, Freemius::ACTOR);
            } catch (ApiError $e) {
                $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." paid for {$plan->name} by card (license {$row->fs_license_id}), but it could not be switched on by itself: "
                    .$e->getMessage().' Approve or change it by hand.', $customer);

                return self::STAFF_TOLD;
            }
            $row->forceFill(['applied_plan_key' => $plan->key])->save();

            return self::APPLIED;
        }

        $workspace = Workspace::query()->whereKey($row->workspace_id)->lockForUpdate()->first();
        if (! $workspace instanceof Workspace) {
            return self::IGNORED;
        }
        if ((int) $workspace->plan_id === $plan->id && $workspace->plan_expires_at?->getTimestamp() === $until?->getTimestamp()) {
            if ($row->applied_plan_key !== $plan->key) {
                $row->forceFill(['applied_plan_key' => $plan->key])->save();
            }

            return self::UNCHANGED;
        }
        // Staff, a bank transfer or another license changed the plan since this license last set it (or it never did,
        // its request decided some other way): theirs stands.
        $current = self::planKeyOf($workspace);
        if ($row->applied_plan_key === null || ! self::stillFromLicense($workspace, $row->applied_plan_key, $previousEnd)) {
            $now = $current !== null ? (string) (Plan::query()->where('key', $current)->value('name') ?? $current) : 'no plan';
            $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." has {$plan->name} by card (license {$row->fs_license_id})"
                .($until !== null ? ' until '.$until->toDateString() : '').', but '.($row->applied_plan_key === null
                    ? 'their request was already decided'
                    : 'their plan was changed since this card license last set it')
                .", so it was not applied by itself. They are on {$now} now. Change it by hand if it should be {$plan->name}.", $customer);

            return self::STAFF_TOLD;
        }
        if (UpgradeRequests::waitingFor($workspace->id, lock: true) instanceof UpgradeRequest) {
            $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." has {$plan->name} by card (license {$row->fs_license_id})"
                .($until !== null ? ' until '.$until->toDateString() : '').', but a plan change waits to start in their workspace, so it was not applied by itself. Change it by hand.', $customer);

            return self::STAFF_TOLD;
        }
        $this->setPlan($workspace, $customer, $plan, $until, " is now on the {$plan->name} plan");
        $row->forceFill(['applied_plan_key' => $plan->key])->save();

        return self::APPLIED;
    }

    /**
     * Puts [$workspace] on [$plan] until [$until], in the audit log in [$customer]'s name; a new plan is news for them
     * too, a new end date of the same plan (a renewal) is told by Freemius's own receipt.
     */
    private function setPlan(Workspace $workspace, User $customer, Plan $plan, ?Carbon $until, string $what): void
    {
        $planChanged = (int) $workspace->plan_id !== $plan->id;
        $workspace->forceFill(['plan_id' => $plan->id, 'plan_expires_at' => $until])->save();
        app(Entitlements::class)->forget();
        $this->audit->record('plan_assigned', $customer->id, $workspace, Freemius::ACTOR.': '.$customer->email.$what.($until !== null ? ' until '.$until->toDateString() : ''));
        if ($until === null && ! $plan->costsNothing()) {
            $this->audit->record('plan_no_end_date', $customer->id, $workspace, "{$plan->name} given to {$customer->email} with no end date by ".Freemius::ACTOR);
        }
        if ($planChanged) {
            $when = $until?->copy()->setTimezone($this->settings->timezoneFor($customer))->format('M j, Y');
            app(ActivityFeed::class)->post($customer, 'upgrade_approved', ActivityFeed::line('You are on :plan now', ['plan' => $plan->name]),
                $when !== null ? ActivityFeed::line('Until :date. Thank you!', ['date' => $when]) : ActivityFeed::line('Thank you! Everything in it is on.'), null, 'heroicon-o-check-badge');
        }
    }

    /** The key of [$workspace]'s plan, or null. */
    private static function planKeyOf(Workspace $workspace): ?string
    {
        $key = Plan::query()->whereKey($workspace->plan_id)->value('key');

        return is_string($key) ? $key : null;
    }

    /**
     * Whether [$workspace] is on the plan this license last gave it ([$applied]), or back on the default plan only
     * because this license's own end ([$end]: its expiration and the grace) passed: the hourly plan run (or the
     * entitlements) ended it there, and nobody gave it another plan since.
     */
    private static function stillFromLicense(Workspace $workspace, string $applied, ?Carbon $end): bool
    {
        $current = self::planKeyOf($workspace);
        if ($current === $applied) {
            return true;
        }

        return $end !== null && ! $end->isFuture() && $current === Plan::defaultPlan()->key
            && ($workspace->plan_expires_at === null || ! $workspace->plan_expires_at->isFuture());
    }

    /** When a card plan of a license with [$expiration] ends: GRACE_HOURS after it (null: it does not expire). */
    public static function endsAt(?Carbon $expiration): ?Carbon
    {
        return $expiration?->copy()->addHours(self::GRACE_HOURS);
    }

    /** Whether [$expiration] runs later than [$before], the expiration a license had when it ended (null: never ends). */
    private static function runsLonger(?Carbon $expiration, ?Carbon $before): bool
    {
        return $before !== null && ($expiration === null || $expiration->greaterThan($before));
    }

    /** Whether a license with [$expiration] grants its plan now (null: it does not expire). */
    private static function grants(?Carbon $expiration): bool
    {
        return $expiration === null || $expiration->isFuture();
    }

    /** license.cancelled with no license object: the known license is marked, its plan stays until its end. */
    private function noteCancelled(string $licenseId, Carbon $at): string
    {
        return DB::transaction(function () use ($licenseId, $at): string {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if (! $row instanceof FreemiusLicense) {
                return self::IGNORED;
            }
            if ($row->last_event_at !== null && $at->lessThan($row->last_event_at)) {
                return self::OUT_OF_ORDER;
            }
            if ($row->ended_at !== null) {
                return self::ALREADY_ENDED;
            }
            $row->forceFill(['is_cancelled' => true, 'last_event_at' => $at])->save();

            return self::UNCHANGED;
        });
    }

    /**
     * license.expired and license.deleted: the license has ended (endLicense()).
     *
     * @param  array<string, mixed>  $event
     */
    private function licenseEnded(string $type, array $event, Carbon $at): string
    {
        $licenseId = Freemius::id(self::object($event, 'license')['id'] ?? null) ?? Freemius::id(self::data($event)['license_id'] ?? null);

        return $licenseId === null ? self::IGNORED : $this->endLicense($licenseId, $type === 'license.deleted', $at);
    }

    /**
     * License [$licenseId] has ended at [$at] (expired, or [$deleted]: deleted, refunded in full or disputed), for good
     * unless a newer event grants it again for longer. If the workspace is still on the plan this license gave it, it
     * goes on the best plan of another card license of it that still runs, until that one's end; with none, off the
     * paid plan the way an expiring bank plan does. A plan staff or a bank transfer gave meanwhile stays. The end of a
     * license not matched yet is kept, so a grant of it delivered late cannot bring it back.
     */
    private function endLicense(string $licenseId, bool $deleted, Carbon $at, bool $paymentTrouble = false): string
    {
        $done = DB::transaction(function () use ($licenseId, $deleted, $at, $paymentTrouble): string|FreemiusLicense {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if (! $row instanceof FreemiusLicense) {
                FreemiusLicense::query()->create(['fs_license_id' => $licenseId, 'is_cancelled' => $deleted, 'last_event_at' => $at, 'ended_at' => $at]);

                return self::NOTED;
            }
            // Older than the newest state: out of order. From the same second as a grant: the end wins. A full refund or a
            // dispute ends it whatever the order (it concerns a payment, not the license's state), at the newest time
            // known, so no grant already applied comes back.
            if (! $paymentTrouble && $row->last_event_at !== null && $at->lessThan($row->last_event_at)) {
                return self::OUT_OF_ORDER;
            }
            $endAt = $row->last_event_at !== null && $row->last_event_at->greaterThan($at) ? $row->last_event_at : $at;
            $now = now();
            $wasEnded = $row->ended_at !== null;
            // Its expiration stays as it was: a grant comes back only for longer than that (runsLonger()).
            $row->forceFill(['is_cancelled' => $deleted || $row->is_cancelled, 'last_event_at' => $endAt, 'ended_at' => $endAt])->save();
            if ($wasEnded || $row->workspace_id === null) {
                return self::UNCHANGED;
            }
            $workspace = Workspace::query()->whereKey($row->workspace_id)->lockForUpdate()->first();
            if (! $workspace instanceof Workspace || $row->applied_plan_key === null || ! self::stillFromLicense($workspace, $row->applied_plan_key, self::endsAt($row->expiration))) {
                return self::UNCHANGED;
            }
            $current = self::planKeyOf($workspace);
            $next = $this->bestRunning($workspace->id, $row->id, $now);
            if ($next !== null) {
                [$other, $plan] = $next;
                $otherEnds = self::endsAt($other->expiration);
                if ($plan->key === $current) {
                    // The same plan through another license: only its end date is that license's.
                    $workspace->forceFill(['plan_expires_at' => $otherEnds])->save();
                    app(Entitlements::class)->forget();
                    $this->audit->record('plan_assigned', $row->user_id, $workspace, Freemius::ACTOR.": license {$row->fs_license_id} ended; {$plan->name} goes on with license {$other->fs_license_id}"
                        .($otherEnds !== null ? ' until '.$otherEnds->toDateString() : ''));
                } elseif ($row->user instanceof User) {
                    $this->setPlan($workspace, $row->user, $plan, $otherEnds, " is now on the {$plan->name} plan of license {$other->fs_license_id} (license {$row->fs_license_id} ended)");
                }
                $other->forceFill(['applied_plan_key' => $plan->key])->save();
                $row->forceFill(['applied_plan_key' => $plan->key])->save();

                return self::MOVED;
            }
            if ($current !== $row->applied_plan_key) {
                // Already back on the default plan: the hourly plan run ended it at this license's own end.
                $row->forceFill(['applied_plan_key' => $current])->save();

                return self::ENDED;
            }
            if ($workspace->plan_expires_at === null || $workspace->plan_expires_at->isFuture()) {
                $workspace->forceFill(['plan_expires_at' => $now])->save();
            }

            return $row;
        });
        if (! $done instanceof FreemiusLicense) {
            return $done;
        }
        // As the hourly plan run does for a plan that has ended: a change waiting to start goes on, else the default plan.
        $workspace = $done->workspace()->firstOrFail();
        $this->requests->endPlan($workspace, Plan::defaultPlan());
        $done->forceFill(['applied_plan_key' => self::planKeyOf($workspace->fresh() ?? $workspace)])->save();

        return self::ENDED;
    }

    /**
     * The other card license of the workspace that still runs with the highest-ranked plan (Plan::ranksAbove()), the
     * longest-running one of that plan; with its plan. Null when none runs.
     *
     * @return array{0: FreemiusLicense, 1: Plan}|null
     */
    private function bestRunning(int $workspaceId, int $exceptId, Carbon $now): ?array
    {
        $best = null;
        // Still running: not ended, and its expiration not more than the grace ago (a renewal may yet come); never a test
        // license or one held as a possible test, whatever the test mode.
        $running = FreemiusLicense::query()->where('workspace_id', $workspaceId)->whereKeyNot($exceptId)->whereNull('ended_at')->where('sandbox', false)
            ->where(fn ($q) => $q->whereNull('expiration')->orWhere('expiration', '>', $now->copy()->subHours(self::GRACE_HOURS)))->lockForUpdate()->get();
        foreach ($running as $license) {
            $plan = Plan::query()->where('key', $license->plan_key)->first();
            if (! $plan instanceof Plan) {
                continue;
            }
            $longer = $best !== null && $plan->is($best[1]) && $best[0]->expiration !== null
                && ($license->expiration === null || $license->expiration->greaterThan($best[0]->expiration));
            if ($best === null || $plan->ranksAbove($best[1]) || $longer) {
                $best = [$license, $plan];
            }
        }

        return $best;
    }

    /**
     * payment.created: the license's last payment (the newest by Freemius's id) and its amount, to tell a full refund
     * from a partial one. A license not matched yet keeps it too.
     *
     * @param  array<string, mixed>  $event
     */
    private function paymentMade(array $event): string
    {
        $payment = self::object($event, 'payment');
        $licenseId = self::licenseIdOf($event, $payment);
        $paymentId = Freemius::id($payment['id'] ?? null);
        $gross = self::amount($payment['gross'] ?? null);
        // Only a payment (Freemius's type "payment", or none given) is the license's last payment: never a refund, a
        // dispute or a chargeback, which are payments of their own.
        $type = $payment['type'] ?? null;
        if ($licenseId === null || $paymentId === null || $gross === null || $gross <= 0 || (is_string($type) && $type !== '' && $type !== 'payment')) {
            return self::IGNORED;
        }
        DB::transaction(function () use ($licenseId, $paymentId, $gross): void {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if (! $row instanceof FreemiusLicense) {
                FreemiusLicense::query()->create(['fs_license_id' => $licenseId, 'last_payment_id' => $paymentId, 'last_payment_gross' => $gross]);
            } elseif ($row->last_payment_id === null || strlen($paymentId) > strlen($row->last_payment_id)
                || (strlen($paymentId) === strlen($row->last_payment_id) && strcmp($paymentId, $row->last_payment_id) >= 0)) {
                $row->forceFill(['last_payment_id' => $paymentId, 'last_payment_gross' => $gross])->save();
            }
        });

        return self::NOTED;
    }

    /**
     * payment.refund and payment.dispute.created: a full refund of the license's last payment, or a dispute, ends the
     * card plan at once (endLicense(), as license.deleted); a partial refund, or one that cannot be told, leaves it.
     * Staff hear of it either way. Refunds are made by staff on Freemius, never by this server.
     *
     * @param  array<string, mixed>  $event
     */
    private function paymentAlert(string $type, array $event, Carbon $at): string
    {
        $payment = self::object($event, 'payment');
        $licenseId = self::licenseIdOf($event, $payment);
        $row = $licenseId !== null ? FreemiusLicense::query()->where('fs_license_id', $licenseId)->first() : null;
        $fsUser = self::object($event, 'user');
        $email = is_string($fsUser['email'] ?? null) ? trim($fsUser['email']) : '';
        $customer = $row->user ?? ($email !== '' ? User::byEmail($email) : null);
        $paymentId = Freemius::id($payment['id'] ?? null);
        $who = $customer instanceof User ? self::who($customer) : ($email !== '' ? $email : 'an unknown account');
        $whoFull = $customer instanceof User ? self::who($customer, true) : $who;
        $what = implode(', ', array_filter([$licenseId !== null ? "license {$licenseId}" : null, $paymentId !== null ? "payment {$paymentId}" : null]));
        $dispute = $type === 'payment.dispute.created';
        $full = $dispute ? true : self::fullRefund($payment, $row);

        $outcome = self::STAFF_TOLD;
        if ($full === true && $licenseId !== null) {
            $ended = $this->endLicense($licenseId, true, $at, true);
            $outcome = in_array($ended, [self::ENDED, self::MOVED], true) ? $ended : self::STAFF_TOLD;
            $result = match ($ended) {
                self::ENDED => 'Their card plan ended now.',
                self::MOVED => 'Their card plan ended now; they are on the plan of their other card license.',
                self::NOTED => 'No card license of theirs is known here, so no plan changed.',
                self::OUT_OF_ORDER => 'Their plan is still on: end it on their page.',
                default => 'Their plan was not given by this card license (or it had already ended), so it is unchanged.',
            };
        } else {
            $result = match (true) {
                $full === false => 'It was a partial refund: their plan is unchanged.',
                $dispute => 'It names no license, so their plan is unchanged: change it on their page if it should end now.',
                default => 'It could not be told whether the refund was full, so their plan is unchanged: end it on their page if it was.',
            };
        }
        $this->alert(($dispute ? 'Card payment disputed: ' : 'Card payment refunded: ').$who,
            $whoFull.($what !== '' ? " (Freemius {$what})" : '').($dispute ? ' opened a dispute with their bank. ' : ' was refunded. ').$result, $customer instanceof User ? $customer : null);

        return $outcome;
    }

    /**
     * Whether a refund event's payment refunds the license's last payment in full; null when that cannot be told (no
     * refund amount, no payment of the license is known, or it refunds an earlier one).
     *
     * @param  array<string, mixed>  $payment
     */
    private static function fullRefund(array $payment, ?FreemiusLicense $row): ?bool
    {
        // The refund itself: Freemius keeps it as a payment of its own (type "refund"), bound to the one it refunds. Its
        // amount is read either way: negative, or positive with that type (Freemius's API names no sign).
        $gross = self::amount($payment['gross'] ?? null);
        $refund = ($payment['type'] ?? null) === 'refund' || ($gross !== null && $gross < 0);
        if ($gross === null || abs($gross) < 0.005 || ! $refund || ! $row instanceof FreemiusLicense || $row->last_payment_gross === null || $row->last_payment_id === null) {
            return null;
        }
        $bound = Freemius::id($payment['bound_payment_id'] ?? null);
        if ($bound !== null && $bound !== $row->last_payment_id) {
            return null;
        }

        return abs($gross) + 0.005 >= $row->last_payment_gross;
    }

    /**
     * The event's license: its license object, else the payment's or the data's license_id.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $payment
     */
    private static function licenseIdOf(array $event, array $payment): ?string
    {
        return Freemius::id(self::object($event, 'license')['id'] ?? null) ?? Freemius::id($payment['license_id'] ?? null) ?? Freemius::id(self::data($event)['license_id'] ?? null);
    }

    /** An amount Freemius sends (a number, or digits in a string), or null. */
    private static function amount(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value))) ? (float) $value : null;
    }

    /**
     * Whether Freemius marks the event live (`is_live` or `environment` on the event, its license or its payment): false
     * when any says not live (a test payment), true when one says live, null when none says.
     *
     * @param  array<string, mixed>  $event
     */
    private static function live(array $event): ?bool
    {
        $said = [];
        foreach ([$event, self::object($event, 'license'), self::object($event, 'payment')] as $object) {
            $value = $object['is_live'] ?? null;
            $flag = is_bool($value) ? $value : (is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
            if ($flag !== null && $value !== '') {
                $said[] = $flag;
            }
            // Or `environment`: 0 or "production" / "live" is live, 1 or "sandbox" / "test" is not.
            $environment = $object['environment'] ?? null;
            $environment = is_string($environment) ? strtolower(trim($environment)) : $environment;
            if (in_array($environment, [0, '0', 'production', 'live'], true)) {
                $said[] = true;
            } elseif (in_array($environment, [1, '1', 'sandbox', 'test'], true)) {
                $said[] = false;
            }
        }

        return in_array(false, $said, true) ? false : (in_array(true, $said, true) ? true : null);
    }

    /** The bell and an email to the staff who answer upgrade requests, opening the customer's page when there is one. */
    private function alert(string $title, string $body, ?User $customer): void
    {
        $this->requests->alertStaffAbout($title, $body, $customer,
            $customer instanceof User ? ViewCustomer::getUrl(['record' => $customer], panel: 'admin') : UpgradeRequestsPage::getUrl(panel: 'admin'),
            $customer instanceof User ? 'Open their page' : 'Open upgrade requests');
    }

    /** "Nida Shah", or with [$email] "Nida Shah (nida@example.test)". */
    private static function who(User $customer, bool $email = false): string
    {
        $name = trim((string) $customer->name) !== '' ? (string) $customer->name : (string) $customer->email;

        return $email && $name !== $customer->email ? "{$name} ({$customer->email})" : $name;
    }

    /**
     * The license's expiration: whether it could be read, and the time (null: it does not expire). A license with no
     * expiration key at all counts as unreadable, never as one that does not expire.
     *
     * @param  array<string, mixed>  $license
     * @return array{0: bool, 1: Carbon|null}
     */
    private static function expiration(array $license): array
    {
        if (! array_key_exists('expiration', $license)) {
            return [false, null];
        }
        $value = $license['expiration'];
        if ($value === null || $value === '') {
            return [true, null];
        }
        if (! is_string($value)) {
            return [false, null];
        }
        try {
            return [true, Carbon::parse($value, 'UTC')->utc()];
        } catch (Throwable) {
            return [false, null];
        }
    }

    /**
     * One of the event's `objects` (license, user, payment…), or empty.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private static function object(array $event, string $name): array
    {
        $objects = $event['objects'] ?? null;
        $object = is_array($objects) ? ($objects[$name] ?? null) : null;

        return is_array($object) ? $object : [];
    }

    /**
     * The event's `data`, or empty.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private static function data(array $event): array
    {
        return is_array($event['data'] ?? null) ? $event['data'] : [];
    }
}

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
 *   the license's Freemius plan until the license's expiration (cancelled is noted; the plan stays until then). The
 *   first one for a request that went to card checkout approves that request exactly as staff approve a bank transfer
 *   (UpgradeRequests::approveByCard()); later ones change the workspace's plan or end date only when they differ, so
 *   the same state twice changes nothing and tells nobody twice.
 * - license.expired and .deleted: the paid plan ends the way an expiring bank plan does (UpgradeRequests::endPlan()).
 * - payment.refund and payment.dispute.created: the staff who answer upgrade requests are told (bell and email); no
 *   plan changes.
 * - anything else: nothing.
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

    /** The payment events staff hear of. */
    public const PAYMENT_ALERTS = ['payment.refund', 'payment.dispute.created'];

    /** What handle() did, for the log of the event. */
    public const APPLIED = 'applied';

    public const UNCHANGED = 'unchanged';

    public const ENDED = 'ended';

    public const OUT_OF_ORDER = 'out_of_order';

    public const STAFF_TOLD = 'staff_told';

    public const IGNORED = 'ignored';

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
        // When it happened at Freemius (now when it is missing), never later than now: a clock ahead there cannot make
        // the next event look older than this one.
        $at = self::createdAt($event) ?? now();
        $at = $at->isFuture() ? now() : $at;

        return match (true) {
            in_array($type, self::LICENSE_STATE, true) => $this->licenseState($type, $event, $at),
            in_array($type, self::LICENSE_ENDED, true) => $this->licenseEnded($type, $event, $at),
            in_array($type, self::PAYMENT_ALERTS, true) => $this->paymentAlert($type, $event),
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

        return DB::transaction(function () use ($licenseId, $fsPlanId, $readable, $expiration, $cancelled, $email, $fsUserId, $at): string {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if ($row instanceof FreemiusLicense && $row->last_event_at !== null && $at->lessThan($row->last_event_at)) {
                return self::OUT_OF_ORDER;
            }
            // Whose it is: the license as matched before, else the account with its email and that account's checkout.
            if ($row instanceof FreemiusLicense) {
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
            $row = FreemiusLicense::query()->updateOrCreate(['fs_license_id' => $licenseId], [
                'user_id' => $customer->id, 'workspace_id' => $workspaceId, 'upgrade_request_id' => $request?->id,
                'plan_key' => $plan->key, 'fs_plan_id' => (string) $fsPlanId, 'fs_user_id' => $fsUserId ?? $row?->fs_user_id,
                'expiration' => $expiration, 'is_cancelled' => $cancelled, 'last_event_at' => $at,
            ]);

            return $this->apply($row, $customer, $plan, $expiration, $request);
        });
    }

    /**
     * The license's state on the account: the request it paid for approved, the first time (as staff approve a bank
     * transfer), else the workspace's plan and end date set when they differ.
     */
    private function apply(FreemiusLicense $row, User $customer, Plan $plan, ?Carbon $until, ?UpgradeRequest $request): string
    {
        if ($request instanceof UpgradeRequest && ! $request->isDecided()) {
            try {
                $this->requests->approveByCard($request, $plan, $until, Freemius::ACTOR);
            } catch (ApiError $e) {
                $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." paid for {$plan->name} by card (license {$row->fs_license_id}), but it could not be switched on by itself: "
                    .$e->getMessage().' Approve or change it by hand.', $customer);

                return self::STAFF_TOLD;
            }

            return self::APPLIED;
        }

        $workspace = Workspace::query()->whereKey($row->workspace_id)->lockForUpdate()->first();
        if (! $workspace instanceof Workspace) {
            return self::IGNORED;
        }
        if ((int) $workspace->plan_id === $plan->id && $workspace->plan_expires_at?->getTimestamp() === $until?->getTimestamp()) {
            return self::UNCHANGED;
        }
        if (UpgradeRequests::waitingFor($workspace->id) instanceof UpgradeRequest) {
            $this->alert('Card payment needs a look: '.self::who($customer), self::who($customer, true)." has {$plan->name} by card (license {$row->fs_license_id})"
                .($until !== null ? ' until '.$until->toDateString() : '').', but a plan change waits to start in their workspace, so it was not applied by itself. Change it by hand.', $customer);

            return self::STAFF_TOLD;
        }
        $planChanged = (int) $workspace->plan_id !== $plan->id;
        $workspace->forceFill(['plan_id' => $plan->id, 'plan_expires_at' => $until])->save();
        app(Entitlements::class)->forget();
        $this->audit->record('plan_assigned', $customer->id, $workspace, Freemius::ACTOR.': '.$customer->email." is now on the {$plan->name} plan".($until !== null ? ' until '.$until->toDateString() : ''));
        if ($until === null && ! $plan->costsNothing()) {
            $this->audit->record('plan_no_end_date', $customer->id, $workspace, "{$plan->name} given to {$customer->email} with no end date by ".Freemius::ACTOR);
        }
        // A new plan is news; a new end date of the same plan (a renewal) is told by Freemius's own receipt.
        if ($planChanged) {
            $when = $until?->copy()->setTimezone($this->settings->timezoneFor($customer))->format('M j, Y');
            app(ActivityFeed::class)->post($customer, 'upgrade_approved', ActivityFeed::line('You are on :plan now', ['plan' => $plan->name]),
                $when !== null ? ActivityFeed::line('Until :date. Thank you!', ['date' => $when]) : ActivityFeed::line('Thank you! Everything in it is on.'), null, 'heroicon-o-check-badge');
        }

        return self::APPLIED;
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
            $row->forceFill(['is_cancelled' => true, 'last_event_at' => $at])->save();

            return self::UNCHANGED;
        });
    }

    /**
     * license.expired and license.deleted: the license ends now (or at its own end, when that has passed). Its workspace
     * goes off the paid plan the way an expiring bank plan does, unless staff gave it another plan meanwhile or another
     * card license of the workspace still runs.
     *
     * @param  array<string, mixed>  $event
     */
    private function licenseEnded(string $type, array $event, Carbon $at): string
    {
        $licenseId = Freemius::id(self::object($event, 'license')['id'] ?? null) ?? Freemius::id(self::data($event)['license_id'] ?? null);
        if ($licenseId === null) {
            return self::IGNORED;
        }
        $done = DB::transaction(function () use ($type, $licenseId, $at): string|Workspace {
            $row = FreemiusLicense::query()->where('fs_license_id', $licenseId)->lockForUpdate()->first();
            if (! $row instanceof FreemiusLicense) {
                return self::IGNORED;
            }
            if ($row->last_event_at !== null && $at->lessThan($row->last_event_at)) {
                return self::OUT_OF_ORDER;
            }
            $now = now();
            $row->forceFill([
                'expiration' => $row->expiration !== null && $row->expiration->lessThan($now) ? $row->expiration : $now,
                'is_cancelled' => $type === 'license.deleted' || $row->is_cancelled,
                'last_event_at' => $at,
            ])->save();
            $workspace = Workspace::query()->whereKey($row->workspace_id)->lockForUpdate()->first();
            $plan = Plan::query()->where('key', $row->plan_key)->first();
            if (! $workspace instanceof Workspace || ! $plan instanceof Plan || (int) $workspace->plan_id !== $plan->id) {
                return self::UNCHANGED;
            }
            $running = FreemiusLicense::query()->where('workspace_id', $workspace->id)->whereKeyNot($row->id)
                ->where(fn ($q) => $q->whereNull('expiration')->orWhere('expiration', '>', $now))->exists();
            if ($running) {
                return self::UNCHANGED;
            }
            if ($workspace->plan_expires_at === null || $workspace->plan_expires_at->isFuture()) {
                $workspace->forceFill(['plan_expires_at' => $now])->save();
            }

            return $workspace;
        });
        if (! $done instanceof Workspace) {
            return $done;
        }
        // As the hourly plan run does for a plan that has ended: a change waiting to start goes on, else the default plan.
        $this->requests->endPlan($done, Plan::defaultPlan());

        return self::ENDED;
    }

    /**
     * payment.refund and payment.dispute.created: staff hear of it; the plan is left as it is.
     *
     * @param  array<string, mixed>  $event
     */
    private function paymentAlert(string $type, array $event): string
    {
        $fsUser = self::object($event, 'user');
        $email = is_string($fsUser['email'] ?? null) ? trim($fsUser['email']) : '';
        $customer = $email !== '' ? User::byEmail($email) : null;
        $payment = self::object($event, 'payment');
        $licenseId = Freemius::id(self::object($event, 'license')['id'] ?? null) ?? Freemius::id($payment['license_id'] ?? null) ?? Freemius::id(self::data($event)['license_id'] ?? null);
        $paymentId = Freemius::id($payment['id'] ?? null);
        $who = $customer instanceof User ? self::who($customer) : ($email !== '' ? $email : 'an unknown account');
        $whoFull = $customer instanceof User ? self::who($customer, true) : $who;
        $what = implode(', ', array_filter([$licenseId !== null ? "license {$licenseId}" : null, $paymentId !== null ? "payment {$paymentId}" : null]));
        $this->alert(($type === 'payment.refund' ? 'Card payment refunded: ' : 'Card payment disputed: ').$who,
            $whoFull.($what !== '' ? " (Freemius {$what})" : '').($type === 'payment.refund' ? ' was refunded' : ' opened a dispute with their bank')
            .'. Their plan is unchanged: change it on their page if it should end now.', $customer);

        return self::STAFF_TOLD;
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

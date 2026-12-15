<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Exceptions\ApiError;
use App\Filament\Auth\EditProfile;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\UpgradeDecidedMail;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeUse;
use App\Models\UpgradeRequest;
use App\Models\UpgradeRequestProof;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAddons;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Upgrade requests (since v1.6, P1.4, docs/API.md "Upgrade requests"): a person asks for a plan on offer from the
 * workspace they are in, with an optional message, and sees the admin's payment instructions; one request waits at a
 * time. The super admin approves it (the workspace goes on the plan, until a date or not) or declines it with a reply;
 * either way the person gets an email and an activity item. No payment is taken here (a gateway comes later).
 *
 * Since v1.7 (docs/API.md "Payment receipts") each request has a reference code for the transfer and the amount due in
 * rupees; the customer sends receipts and the transaction ID (PaymentProofs), staff are told once it is in review,
 * and approving or declining runs under the request's row lock (`409 request_decided` when it was decided meanwhile).
 *
 * Since 2.0.0-ap (docs/API.md "Changing plan") a request may be for a lower plan, by the workspace's owner or an admin.
 * A lower plan approved while the paid plan still runs starts when that plan ends (no gap, no overlap, as a storage
 * renewal); one that costs nothing is approved at once. One change waits to start per workspace.
 */
final class UpgradeRequests
{
    public const DEFAULT_INSTRUCTIONS = 'We will email you how to pay. Once the payment is confirmed, we switch your plan on.';

    /** `403 not_allowed` for a plan change (since 2.0.0-ap, higher or lower). */
    public const NOT_ALLOWED = 'Only the owner or an admin can change this workspace\'s plan.';

    /** The reply when staff give the workspace another plan while a change waits (the web shows it translated). */
    public const TEAM_CHANGED = 'Our team changed your plan, so the change you asked for no longer applies.';

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditLog $audit) {}

    /**
     * What v1.6 apps show after asking (`payment_instructions`): since v1.7 written from the payment details, with the
     * request's reference, else the admin's free text (Admin → Plans → Payment instructions).
     */
    public function paymentInstructions(?UpgradeRequest $request = null): string
    {
        return app(PaymentDetails::class)->instructions($request?->reference_code);
    }

    /** Where a customer's emails about a request send them: Account → Plan & usage. */
    public static function accountUrl(): string
    {
        try {
            return EditProfile::settingsUrl('plan');
        } catch (\Throwable) {
            return url('/app/settings/plan');
        }
    }

    /** A notice in the bell of every member of staff who answers upgrade requests; [$customer] is who it is about. */
    public function tellStaff(string $title, string $body, ?User $customer = null): void
    {
        User::query()->where(fn ($q) => $q->where('is_super_admin', true)->orWhereNotNull('staff_role_id'))->get()
            ->filter(fn (User $staff): bool => StaffAccess::can('upgrades.manage', $staff))
            ->each(fn (User $staff) => app(ActivityFeed::class)->post($staff, 'upgrade_requested', $title, $body, null, 'heroicon-o-arrow-trending-up', actor: $customer));
    }

    /** The person's plan request still waiting (since STO-D a storage request is not one; StorageAddons has those). */
    public function pendingFor(User $user): ?UpgradeRequest
    {
        return UpgradeRequest::query()->forPlans()->where('user_id', $user->id)->where('status', UpgradeRequest::PENDING)->latest('created_at')->first();
    }

    /** The person's newest plan request, as `GET /api/upgrade-requests/latest` and the entitlements give it. */
    public function latestFor(User $user): ?UpgradeRequest
    {
        return UpgradeRequest::query()->forPlans()->where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * What the request is for, as staff and emails name it: the plan's name, or since STO-D "+5 GB storage" (English;
     * the console and the apps' words are translated where they are shown).
     */
    public static function subjectName(UpgradeRequest $request): string
    {
        if ($request->isStorage()) {
            return StorageAddons::label($request->addonBytes());
        }

        return (string) (Plan::query()->where('key', $request->plan)->value('name') ?? $request->plan);
    }

    /**
     * A new request for the plan [$planKey] (one on offer, other than the one the workspace is on). `409
     * request_pending` with the pending one while another waits. Since v1.6.2 with an optional promo code for that plan
     * (`422 invalid_promo_code`, `422 promo_other_plan`): the request keeps the code, the percent and the amount due,
     * and at 100 % it is approved at once, the plan on for the code's months.
     *
     * Since 2.0.0-ap a lower plan too, and any plan only by the workspace's owner or an admin (`403 not_allowed`). A
     * lower plan that costs nothing is approved at once; approved while the paid plan runs, it starts when that plan
     * ends. A lower plan that keeps recordings for fewer days needs [$confirmRetention] (`422 needs_confirm` with
     * `retention_days` as the preview gives it). `409 plan_change_waiting` while an approved change waits to start.
     */
    public function create(User $user, int $workspaceId, string $planKey, ?string $message, ?string $promoCode = null, bool $confirmRetention = false): UpgradeRequest
    {
        $plan = Plan::query()->where('key', $planKey)->where('on_offer', true)->whereNull('archived_at')->first();
        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages(['plan' => 'Choose one of the plans on offer.']);
        }
        $current = app(Entitlements::class)->plan($workspaceId);
        $change = Plan::changeBetween($current, $plan);
        if ($change === Plan::SAME) {
            // The plan in use, or one at the same place and price (Plan::changeBetween()).
            throw ValidationException::withMessages(['plan' => $current->is($plan) ? "You are on {$plan->name} already." : 'Choose one of the plans on offer.']);
        }
        $lower = $change === Plan::LOWER;
        if (! self::mayChange($user, $workspaceId)) {
            throw new ApiError(403, 'not_allowed', self::NOT_ALLOWED);
        }
        // Any change, higher or lower, that keeps the workspace's recordings for fewer days (PlanChange::keeping()).
        if (! $confirmRetention) {
            $keeping = app(PlanChange::class)->keeping($user, $workspaceId, $plan);
            if ($keeping['shorter'] === true) {
                throw new ApiError(422, 'needs_confirm', (string) $keeping['message'], ['retention_days' => $keeping]);
            }
        }
        $promoCode = filled($promoCode) ? (string) $promoCode : null;

        $request = DB::transaction(function () use ($user, $workspaceId, $plan, $message, $promoCode, $lower, $current): UpgradeRequest {
            // The workspace first, then the person: two admins asking at once take turns (one change waits at a time).
            Workspace::query()->whereKey($workspaceId)->lockForUpdate()->first();
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $pending = $this->pendingFor($user);
            if ($pending instanceof UpgradeRequest) {
                throw new ApiError(409, 'request_pending', "Your request for {$this->planName($pending->plan)} is still waiting. We will tell you once it is decided.", ['request' => $this->payload($pending, created: true)]);
            }
            self::assertNothingWaiting($workspaceId);
            // The code is read again under a lock, so two people cannot take its last use at once.
            $promo = $promoCode !== null ? app(PromoCodes::class)->usable($user, $promoCode, lock: true) : null;
            if ($promo instanceof PromoCode && $promo->plan !== $plan->key) {
                throw PromoCodes::otherPlan(app(PromoCodes::class)->planOf($promo));
            }
            $promoFree = $promo instanceof PromoCode && $promo->percent >= 100;
            // Since 2.0.0-ap a lower plan that costs nothing needs no payment either (approvedAtOnce()); it has no end.
            $free = $promoFree || self::approvedAtOnce($current, $plan);
            // A lower plan starts when the paid plan ends (null: at once).
            $startsAt = $lower ? self::paidEnd($workspaceId) : null;
            $until = $promoFree ? ($startsAt ?? now())->copy()->addMonths(max(1, $promo->months)) : null;
            // Since v1.7: whole rupees to pay, after the code.
            $pkr = $plan->pricePkr();
            $duePkr = $pkr === null ? null : ($promo instanceof PromoCode ? (int) round($pkr * (100 - min(100, $promo->percent)) / 100) : $pkr);

            $request = UpgradeRequest::query()->create([
                'user_id' => $user->id,
                'workspace_id' => $workspaceId,
                'plan' => $plan->key,
                'message' => filled($message) ? mb_substr(trim((string) $message), 0, 1000) : null,
                'promo_code' => $promo?->code,
                'percent' => $promo?->percent,
                // Since v1.7 written from the rupee price when the plan has one, so the text and the number agree.
                'amount_due' => match (true) {
                    $free => 'Free',
                    $duePkr !== null => Plan::rupees($duePkr).' a month',
                    $promo instanceof PromoCode => PromoCodes::discounted($plan, $promo->percent),
                    default => $plan->displayPrice(),
                },
                // 0: nothing to pay (a 100 % code, or a lower plan that costs nothing).
                'amount_due_pkr' => $free ? 0 : $duePkr,
                'status' => $free ? UpgradeRequest::APPROVED : UpgradeRequest::PENDING,
                'direction' => $lower ? UpgradeRequest::LOWER : UpgradeRequest::HIGHER,
            ]);
            if ($free) {
                // Nothing to pay: the plan is on at once (for a promo code's months), or a lower plan when the paid one ends.
                if ($startsAt === null) {
                    Workspace::query()->whereKey($workspaceId)->update(['plan_id' => $plan->id, 'plan_expires_at' => $until]);
                }
                $request->forceFill(['approved_plan' => $plan->key, 'approved_until' => $until, 'decided_at' => now(),
                    'starts_at' => $startsAt ?? now(), 'started_at' => $startsAt === null ? now() : null])->save();
            }
            if ($promo instanceof PromoCode) {
                PromoCodeUse::query()->create(['promo_code_id' => $promo->id, 'user_id' => $user->id, 'upgrade_request_id' => $request->id, 'used_at' => now()]);
            }

            return $request;
        });
        if ($request->promo_code !== null) {
            $this->audit->record('promo_code_used', $user->id, $request, "Used the promo code {$request->promo_code} ({$request->percent} %) for {$plan->name}");
        }
        if ($request->status === UpgradeRequest::APPROVED) {
            app(Entitlements::class)->forget();
            $how = $request->promo_code !== null ? "with the promo code {$request->promo_code}" : 'by the person (nothing to pay)';
            $this->audit->record('upgrade_approved', $user->id, $request, self::waitsToStart($request)
                ? "{$plan->name} from {$request->starts_at?->toDateString()}, {$how}" : "{$plan->name} switched on {$how}");
            $this->tell($request, true, $plan->name, $request->approved_until, null);

            return $request;
        }
        $this->audit->record('upgrade_requested', $user->id, $request, "Asked for the {$plan->name} plan ({$request->reference_code})");
        // Since v1.7 staff are told once a receipt or transaction ID arrives (PaymentProofs::markPaid), not now; the
        // request is listed on Admin panel → Upgrade requests from the start.

        return $request;
    }

    /**
     * Approves: the workspace goes on [$planKey], until [$until] or not, with an optional [$message]; the person is told.
     * Since 2.0.0-ap a plan below the one the workspace is on while its paid time runs starts when that ends
     * (startsAt()); [$until] must then be after that (`422 validation_failed`), and `409 plan_change_waiting` while
     * another approved change waits to start in the workspace.
     */
    public function approve(UpgradeRequest $request, User $admin, string $planKey, ?Carbon $until, ?string $message = null): void
    {
        $message = filled($message) ? mb_substr(trim((string) $message), 0, 1000) : null;
        self::assertKind($request, UpgradeRequest::KIND_PLAN);
        $plan = Plan::query()->where('key', $planKey)->firstOrFail();
        DB::transaction(function () use ($request, $admin, $plan, $until, $message): void {
            // The workspace first (as create() and cancelWaiting()), then the request.
            Workspace::query()->whereKey($request->workspace_id)->lockForUpdate()->first();
            self::assertOpen(self::lock($request));
            self::assertNothingWaiting($request->workspace_id, $request->id);
            $startsAt = self::startsFor($request->workspace_id, $plan);
            if ($startsAt !== null && $until !== null && $until->lessThanOrEqualTo($startsAt)) {
                throw new ApiError(422, 'validation_failed', 'The end date must be after '.$startsAt->format('M j, Y H:i').', when the plan starts.');
            }
            if ($startsAt === null) {
                Workspace::query()->whereKey($request->workspace_id)->update(['plan_id' => $plan->id, 'plan_expires_at' => $until]);
            }
            $request->forceFill([
                'status' => UpgradeRequest::APPROVED, 'approved_plan' => $plan->key, 'approved_until' => $until,
                'decided_by' => $admin->id, 'decided_at' => now(), 'reply' => $message,
                'starts_at' => $startsAt ?? now(), 'started_at' => $startsAt === null ? now() : null,
            ])->save();
        });
        app(Entitlements::class)->forget();
        $this->audit->record('upgrade_approved', $admin->id, $request, self::waitsToStart($request)
            ? "{$plan->name} approved for {$request->user->email} from {$request->starts_at?->toDateString()}"
            : "Upgrade to {$plan->name} approved for ".$request->user->email);
        $this->tell($request, true, $plan->name, $until, $message);
    }

    /**
     * Whether [$user] may change the workspace's plan, higher or lower, or cancel a change waiting to start: its owner or
     * an admin. Anyone without a role in it (a device left from a membership that ended) may not.
     */
    public static function mayChange(User $user, int $workspaceId): bool
    {
        return app(Workspaces::class)->roleOf($user, $workspaceId)?->manages() === true;
    }

    /**
     * Since 2.0.0-ap: whether asking for [$plan] from [$current] needs no payment and no staff: a lower plan that costs
     * nothing and sits at or below the current plan's place. A free plan placed above it (more in it), and any plan
     * with a price, waits for staff like any other request.
     */
    public static function approvedAtOnce(Plan $current, Plan $plan): bool
    {
        return Plan::changeBetween($current, $plan) === Plan::LOWER && $plan->costsNothing() && $plan->sort_order <= $current->sort_order;
    }

    /** When the workspace's paid time ends, if it is still running; null when it has no end or it is past. */
    public static function paidEnd(int $workspaceId): ?Carbon
    {
        $end = Workspace::query()->whereKey($workspaceId)->value('plan_expires_at');
        $end = $end === null ? null : Carbon::parse($end);

        return $end !== null && $end->isFuture() ? $end : null;
    }

    /**
     * When [$plan] would start in the workspace if approved now: when the paid plan ends for a plan below it while it
     * runs, else null (at once).
     */
    public static function startsFor(int $workspaceId, Plan $plan): ?Carbon
    {
        $current = app(Entitlements::class)->plan($workspaceId);

        return Plan::changeBetween($current, $plan) === Plan::LOWER ? self::paidEnd($workspaceId) : null;
    }

    /** What the admin's approval would start from for [$request]'s plan: as startsFor(), else now. */
    public static function startsAt(UpgradeRequest $request, ?string $planKey = null): Carbon
    {
        $plan = Plan::query()->where('key', $planKey ?? $request->plan)->first();

        return ($plan instanceof Plan ? self::startsFor($request->workspace_id, $plan) : null) ?? now();
    }

    /** Whether the approved [$request] waits for the plan before it to end. */
    public static function waitsToStart(UpgradeRequest $request): bool
    {
        return $request->status === UpgradeRequest::APPROVED && $request->starts_at !== null && $request->started_at === null;
    }

    /** The approved plan change waiting to start in the workspace (one at a time), or null. */
    public static function waitingFor(int $workspaceId): ?UpgradeRequest
    {
        return UpgradeRequest::query()->waitingToStart()->where('workspace_id', $workspaceId)->latest('starts_at')->first();
    }

    /** `409 plan_change_waiting` (with `plan` and `starts_at`) while an approved change waits to start in the workspace. */
    private static function assertNothingWaiting(int $workspaceId, ?string $except = null): void
    {
        $waiting = self::waitingFor($workspaceId);
        if ($waiting instanceof UpgradeRequest && $waiting->id !== $except) {
            $name = (string) (Plan::query()->where('key', $waiting->approved_plan)->value('name') ?? $waiting->approved_plan);
            $when = $waiting->starts_at?->format('M j, Y');
            throw new ApiError(409, 'plan_change_waiting', "This workspace moves to {$name} on {$when}. To choose another plan, cancel that change first.", [
                'plan' => $waiting->approved_plan, 'starts_at' => $waiting->starts_at?->toAtomString(),
            ]);
        }
    }

    /**
     * The plan the workspace moves to when its paid plan ends (an approved change waiting to start whose own end has
     * not passed), or null: what Entitlements::plan() gives once the end has passed, before the hourly run switches it.
     */
    public static function nextPlan(int $workspaceId): ?Plan
    {
        $waiting = self::waitingFor($workspaceId);
        if (! $waiting instanceof UpgradeRequest || $waiting->starts_at?->isFuture() || ($waiting->approved_until !== null && $waiting->approved_until->isPast())) {
            return null;
        }

        return Plan::query()->where('key', $waiting->approved_plan)->first();
    }

    /**
     * The hourly plan run (echoledger:end-plans): the workspace's paid plan ended; when an approved change waits, it
     * starts now, until its own end; returns whether it did. A waiting change whose own end passed meanwhile is closed.
     */
    public function startWaiting(Workspace $workspace): bool
    {
        $request = self::waitingFor($workspace->id);
        if (! $request instanceof UpgradeRequest || $request->starts_at?->isFuture()) {
            return false;
        }
        $plan = Plan::query()->where('key', $request->approved_plan)->first();
        $over = $request->approved_until !== null && $request->approved_until->isPast();
        DB::transaction(function () use ($workspace, $request, $plan, $over): void {
            if ($plan instanceof Plan && ! $over) {
                $workspace->forceFill(['plan_id' => $plan->id, 'plan_expires_at' => $request->approved_until])->save();
            }
            $request->forceFill(['started_at' => now()])->save();
        });
        if (! $plan instanceof Plan || $over) {
            return false;
        }
        app(Entitlements::class)->forget();
        $this->audit->record('plan_assigned', null, $workspace, "{$workspace->name}'s plan ended: on {$plan->name} as asked ({$request->reference_code})");
        $when = $request->approved_until?->copy()->setTimezone($this->settings->displayTimezone())->format('M j, Y');
        app(ActivityFeed::class)->post($request->user, 'upgrade_approved', ActivityFeed::line('You are on :plan now', ['plan' => $plan->name]),
            $when !== null ? ActivityFeed::line('Until :date. Thank you!', ['date' => $when]) : ActivityFeed::line('Thank you! Everything in it is on.'), null, 'heroicon-o-check-badge');

        return true;
    }

    /**
     * Cancels the plan change waiting to start in the workspace (since 2.0.0-ap): by its owner or an admin ([$staff]
     * false; else `403 not_allowed`) or by our team with [$reason]. The workspace stays on its plan; a promo code used
     * for it comes back; the person who asked is told (email and activity). `404 not_found` when nothing waits, `409
     * plan_change_started` once its start has come (unless [$evenIfDue]: staff changed the plan meanwhile).
     */
    public function cancelWaiting(int $workspaceId, User $by, bool $staff = false, ?string $reason = null, bool $evenIfDue = false): UpgradeRequest
    {
        if (! $staff && ! self::mayChange($by, $workspaceId)) {
            throw new ApiError(403, 'not_allowed', self::NOT_ALLOWED);
        }
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 1000) : null;
        $request = DB::transaction(function () use ($workspaceId, $by, $staff, $reason, $evenIfDue): UpgradeRequest {
            Workspace::query()->whereKey($workspaceId)->lockForUpdate()->first();
            $waiting = self::waitingFor($workspaceId);
            $waiting = $waiting instanceof UpgradeRequest ? self::lock($waiting) : null;
            if (! $waiting instanceof UpgradeRequest || ! self::waitsToStart($waiting)) {
                throw new ApiError(404, 'not_found', 'No plan change is waiting in this workspace.');
            }
            if (! $evenIfDue && ($waiting->starts_at === null || ! $waiting->starts_at->isFuture())) {
                throw new ApiError(409, 'plan_change_started', 'This plan change has started already.');
            }
            $now = now();
            $waiting->forceFill(['status' => UpgradeRequest::DECLINED, 'cancelled_at' => $now, 'decided_at' => $now,
                'decided_by' => $staff ? $by->id : null, 'reply' => $staff ? ($reason ?? 'Cancelled by our team') : 'Cancelled by you'])->save();
            PromoCodeUse::query()->where('upgrade_request_id', $waiting->id)->delete();

            return $waiting;
        });
        app(Entitlements::class)->forget();
        $name = $this->planName((string) ($request->approved_plan ?? $request->plan));
        $this->audit->record('plan_change_cancelled', $by->id, $request, "Move to {$name} on {$request->starts_at?->toDateString()} cancelled".($staff ? ' by staff' : ''));
        $this->tellCancelled($request, $name, $staff ? $reason : null, $staff);

        return $request;
    }

    /**
     * Staff put the workspace on [$plan] until [$until] (Admin → Customers or Plans → Assign) while a plan change waits
     * to start (since 2.0.0-ap): on the same plan with a new end, the change moves to that end (its start and its own
     * end together); on another plan, or with no end, it is cancelled and the person told. Returns what happened, for
     * staff ("moved" | "cancelled"), or null when nothing waited.
     */
    public function afterStaffChange(int $workspaceId, Plan $before, Plan $plan, ?Carbon $until, User $staff): ?string
    {
        $waiting = self::waitingFor($workspaceId);
        if (! $waiting instanceof UpgradeRequest || $waiting->starts_at === null) {
            return null;
        }
        if (! $before->is($plan) || $until === null || ! $until->isFuture()) {
            $this->cancelWaiting($workspaceId, $staff, true, self::TEAM_CHANGED, evenIfDue: true);

            return 'cancelled';
        }
        $shift = (int) $waiting->starts_at->diffInSeconds($until, false);
        DB::transaction(function () use ($waiting, $until, $shift): void {
            $current = self::lock($waiting);
            $current->forceFill(['starts_at' => $until, 'approved_until' => $current->approved_until?->copy()->addSeconds($shift)])->save();
        });
        $waiting->refresh();
        $name = $this->planName((string) $waiting->approved_plan);
        $from = $waiting->starts_at?->copy()->setTimezone($this->settings->displayTimezone())->format('M j, Y');
        $this->audit->record('plan_change_moved', $staff->id, $waiting, "Move to {$name} now on {$waiting->starts_at?->toDateString()}");
        app(ActivityFeed::class)->post($waiting->user, 'upgrade_approved', ActivityFeed::line('You move to :plan on :date', ['plan' => $name, 'date' => (string) $from]),
            ActivityFeed::line('Your plan stays as it is until then. Nothing is deleted.'), null, 'heroicon-o-check-badge');

        return 'moved';
    }

    /**
     * What staff read before changing a workspace's plan while a change waits to start there (Admin → Customers and
     * Plans → Assign), or null.
     */
    public static function staffWarning(?int $workspaceId): ?string
    {
        $waiting = $workspaceId !== null ? self::waitingFor($workspaceId) : null;
        if (! $waiting instanceof UpgradeRequest || $waiting->starts_at === null) {
            return null;
        }
        $name = (string) (Plan::query()->where('key', $waiting->approved_plan)->value('name') ?? $waiting->approved_plan);

        return "A move to {$name} waits to start on ".$waiting->starts_at->copy()->setTimezone(app(SettingsRepository::class)->displayTimezone())->format('M j, Y H:i')
            .'. A new end date on the same plan moves it to that date (its end moves with it); another plan, or no end date, cancels it, and the customer is told.';
    }

    /** The person who asked hears that their waiting change was cancelled (email and activity). */
    private function tellCancelled(UpgradeRequest $request, string $planName, ?string $reply, bool $byTeam): void
    {
        $user = $request->user;
        $current = app(Entitlements::class)->plan($request->workspace_id)->name;
        Mail::to($user->email)->queue(new PlanChangeCancelledMail($planName, $current, $reply, $byTeam, self::accountUrl()));
        app(ActivityFeed::class)->post($user, 'upgrade_declined', ActivityFeed::line('Your move to :plan is cancelled', ['plan' => $planName]),
            $reply ?? ActivityFeed::line('You stay on :plan. Nothing is deleted.', ['plan' => $current]), null, 'heroicon-o-x-circle');
    }

    /** Declines with [$reply]; the person is told. */
    public function decline(UpgradeRequest $request, User $admin, string $reply): void
    {
        self::assertKind($request, UpgradeRequest::KIND_PLAN);
        DB::transaction(function () use ($request, $admin, $reply): void {
            self::assertOpen(self::lock($request));
            $request->forceFill(['status' => UpgradeRequest::DECLINED, 'reply' => mb_substr(trim($reply), 0, 1000), 'decided_by' => $admin->id, 'decided_at' => now()])->save();
            // A declined request gives its promo code back to the person (since v1.6.2): nothing was bought with it.
            PromoCodeUse::query()->where('upgrade_request_id', $request->id)->delete();
        });
        $this->audit->record('upgrade_declined', $admin->id, $request, 'Upgrade request declined for '.$request->user->email);
        $this->tell($request, false, $this->planName($request->plan), null, $request->reply);
    }

    private function tell(UpgradeRequest $request, bool $approved, string $planName, ?Carbon $until, ?string $reply): void
    {
        $user = $request->user;
        $when = $until?->copy()->setTimezone($this->settings->displayTimezone())->format('M j, Y');
        if ($approved && self::waitsToStart($request)) {
            // Since 2.0.0-ap: a lower plan that starts when the paid one ends.
            $from = $request->starts_at?->copy()->setTimezone($this->settings->displayTimezone())->format('M j, Y');
            Mail::to($user->email)->queue(new UpgradeDecidedMail(true, $planName, $when, $reply, url('/app'), $from));
            app(ActivityFeed::class)->post($user, 'upgrade_approved', ActivityFeed::line('You move to :plan on :date', ['plan' => $planName, 'date' => (string) $from]),
                $reply ?? ActivityFeed::line('Your plan stays as it is until then. Nothing is deleted.'), null, 'heroicon-o-check-badge');

            return;
        }
        Mail::to($user->email)->queue(new UpgradeDecidedMail($approved, $planName, $when, $reply, url('/app')));
        $approved
            // Lines in the reader's language (W-218); staff's reply as they wrote it.
            ? app(ActivityFeed::class)->post($user, 'upgrade_approved', ActivityFeed::line('You are on :plan now', ['plan' => $planName]),
                $reply ?? ($when !== null ? ActivityFeed::line('Until :date. Thank you!', ['date' => $when]) : ActivityFeed::line('Thank you! Everything in it is on.')), null, 'heroicon-o-check-badge')
            : app(ActivityFeed::class)->post($user, 'upgrade_declined', ActivityFeed::line('Your request for :plan was declined', ['plan' => $planName]),
                $reply ?? ActivityFeed::line('Write to us if you have a question.'), null, 'heroicon-o-x-circle');
    }

    /** `409 wrong_kind` when [$request] is not a request of [$kind] (a plan decision on a storage request, or back). */
    public static function assertKind(UpgradeRequest $request, string $kind): void
    {
        if ($request->kind !== $kind) {
            throw new ApiError(409, 'wrong_kind', $kind === UpgradeRequest::KIND_PLAN ? 'This is a request for storage, not a plan.' : 'This is a request for a plan, not storage.');
        }
    }

    /** The request's row, held until the transaction ends. */
    public static function lock(UpgradeRequest $request): UpgradeRequest
    {
        return UpgradeRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }

    /** `409 request_decided` once approved, declined or cancelled (two members of staff at once, or a cancel). */
    public static function assertOpen(UpgradeRequest $request): void
    {
        if ($request->isDecided()) {
            $who = $request->decided_by !== null ? User::query()->whereKey($request->decided_by)->value('name') : null;
            throw new ApiError(409, 'request_decided', match ($request->stage()) {
                UpgradeRequest::STAGE_APPROVED => 'This request was approved already'.($who !== null ? " by {$who}." : '.'),
                UpgradeRequest::STAGE_CANCELLED => 'The customer cancelled this request.',
                default => 'This request was declined already'.($who !== null ? " by {$who}." : '.'),
            });
        }
    }

    private function planName(string $key): string
    {
        return (string) (Plan::query()->where('key', $key)->value('name') ?? $key);
    }

    /**
     * The request as the API answers it: since its creation with the payment instructions, once decided with the
     * reply and when. Since v1.7 also the reference code, the amount in rupees, `payment` (stage, the account to pay
     * into, the receipts) and `timeline`; since STO-D `kind` and `addon`.
     *
     * @return array<string, mixed>
     */
    public function payload(UpgradeRequest $request, bool $created = false): array
    {
        $out = $this->basePayload($request);
        $receipts = [
            'reference_code' => $request->reference_code,
            'amount_due_pkr' => $request->amount_due_pkr,
            // Saved with the request since STO-D (a pack's currency may change later); PKR before.
            'currency' => $request->currency ?? 'PKR',
            'payment' => $this->paymentPayload($request),
            'timeline' => self::timeline($request),
            // Since STO-D (additive, last): `plan`, or `storage` with the pack in `addon` (null for a plan).
            'kind' => $request->kind,
            'addon' => $request->isStorage() ? StorageAddons::requestAddon($request) : null,
            // Since 2.0.0-ap (additive, last): `higher` or `lower` (null for storage and older requests), and when the
            // approved plan starts (in the future: it waits for the paid plan to end; null until approved).
            'change' => $request->isStorage() ? null : $request->direction,
            'starts_at' => $request->starts_at?->toAtomString(),
        ];
        if ($created) {
            // A 100 % promo code (since 2.0.0-ap also a lower plan that costs nothing) approves the request at once: the
            // answer says so, with the plan and until when.
            return [...$out, ...($request->status === UpgradeRequest::APPROVED
                ? ['approved_plan' => $request->approved_plan, 'approved_until' => $request->approved_until?->toAtomString()] : []), ...$receipts];
        }

        return [...$out, 'decided_at' => $request->decided_at?->toAtomString(), 'reply' => $request->reply,
            'approved_plan' => $request->approved_plan, 'approved_until' => $request->approved_until?->toAtomString(), ...$receipts];
    }

    /** @return array<string, mixed> the v1.6 fields */
    private function basePayload(UpgradeRequest $request): array
    {
        return [
            'id' => $request->id,
            'plan' => $request->plan,
            'status' => $request->status,
            'message' => $request->message,
            // Since v1.6.2: the promo code, its percent and the price after it; nothing to pay at 100 %.
            'promo_code' => $request->promo_code,
            'percent' => $request->percent,
            'amount_due' => $request->amount_due ?? (string) (Plan::query()->where('key', $request->plan)->first()?->displayPrice() ?? ''),
            // Nothing to pay (0 rupees due: a 100 % code or a lower plan that costs nothing): no instructions.
            'payment_instructions' => ($request->percent !== null && $request->percent >= 100) || ($request->status === UpgradeRequest::APPROVED && $request->amount_due_pkr === 0)
                ? null : $this->paymentInstructions($request),
            'created_at' => $request->created_at->toAtomString(),
        ];
    }

    /** @return array<string, mixed> `payment`: the stage, where to pay, what was sent, and what files are taken */
    private function paymentPayload(UpgradeRequest $request): array
    {
        $details = app(PaymentDetails::class);
        $stage = $request->stage();

        return [
            'stage' => $stage,
            'accounts' => $details->accounts(),
            'note' => $details->note($request->reference_code),
            'review_hours' => PaymentDetails::REVIEW_HOURS,
            'paid_at' => $request->paid_at?->toAtomString(),
            'reference' => $request->payment_reference,
            'payer_name' => $request->payer_name,
            'proof_request' => $stage === UpgradeRequest::STAGE_NEEDS_RECEIPT && $request->proof_requested_at !== null
                ? ['note' => $request->proof_request_note, 'at' => $request->proof_requested_at->toAtomString()] : null,
            'proofs' => $request->proofs()->whereNull('erased_at')->get()->map(fn (UpgradeRequestProof $p): array => self::proofPayload($request, $p))->values()->all(),
            'max_proofs' => PaymentProofs::MAX_UNSENT,
            'max_bytes' => PaymentProofs::MAX_BYTES,
            'accepts' => PaymentProofs::ACCEPTS,
        ];
    }

    /** @return array<string, mixed> a receipt as the API shows it; its links need the device token */
    public static function proofPayload(UpgradeRequest $request, UpgradeRequestProof $proof): array
    {
        $url = fn (string $variant): string => route('api.upgrade-requests.proofs.show', ['id' => $request->id, 'proof' => $proof->id, 'variant' => $variant]);

        return [
            'id' => $proof->id,
            'kind' => $proof->kind,
            'mime' => $proof->mime,
            'name' => $proof->name,
            'bytes' => $proof->bytes,
            'width' => $proof->width,
            'height' => $proof->height,
            'created_at' => $proof->created_at->toAtomString(),
            'locked' => $proof->isLocked(),
            'thumb_url' => $proof->isPdf() ? null : $url('thumb'),
            'file_url' => $url('full'),
        ];
    }

    /** @return list<array{step: string, at: string}> what happened, oldest first */
    public static function timeline(UpgradeRequest $request): array
    {
        $steps = [['step' => 'requested', 'at' => $request->created_at]];
        if ($request->paid_at !== null) {
            $steps[] = ['step' => 'receipt_sent', 'at' => $request->paid_at];
        }
        if ($request->proof_requested_at !== null) {
            $steps[] = ['step' => 'receipt_requested', 'at' => $request->proof_requested_at];
        }
        if ($request->cancelled_at !== null) {
            $steps[] = ['step' => 'cancelled', 'at' => $request->cancelled_at];
        } elseif ($request->status !== UpgradeRequest::PENDING && $request->decided_at !== null) {
            $steps[] = ['step' => 'decided', 'at' => $request->decided_at];
        }
        usort($steps, fn (array $a, array $b): int => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        return array_map(fn (array $s): array => ['step' => $s['step'], 'at' => $s['at']->copy()->utc()->toIso8601ZuluString()], $steps);
    }

    /** @return array<string, mixed>|null the newest request as the entitlements show it: since v1.7 the whole request */
    public function latestPayload(User $user): ?array
    {
        $request = $this->latestFor($user);

        return $request === null ? null : $this->payload($request);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Exceptions\ApiError;
use App\Filament\Pages\Storage\GetMoreStorage;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\UpgradeFlow;
use App\Mail\StorageAddonMail;
use App\Models\Plan;
use App\Models\StorageAddon;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\UserAddon;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Staff\StaffAccess;
use App\Support\Formats;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Storage add-ons (STO-D, docs/PLAN_STORAGE.md §5, docs/API.md "Storage add-ons"): extra storage bought without changing
 * plan, on the payment receipts flow of upgrade requests.
 *
 * - Staff offer packs (Admin → Plans → Storage add-ons); a plan takes add-ons or not (Plan::$addons_allowed), and a
 *   pack may be for some plans only.
 * - A person asks for a pack (a month, or a year when it has a yearly price): an upgrade request of kind `storage` with
 *   its own reference code and amount. One storage request waits at a time, beside any plan request. They pay and send
 *   receipts with the upgrade request endpoints, as for a plan.
 * - Staff who answer upgrade requests approve it (the storage counts from now until the end of the period, or a date
 *   they choose) or decline it with a reason. The person gets an email and an Activity item when they ask, and when it
 *   is decided, in their language; each step is in the audit log.
 * - When an add-on's period is over, or staff end it as a refund, it stops counting. Nothing the person stored is ever
 *   deleted for it: an account over its storage is full, and only new uploads wait (StorageAccount::assertRoom).
 * - Payment is by bank transfer, so nothing renews by itself and nothing is prorated. The person is told 3 days before
 *   the end and on the end day, with a Renew link to the same pack and period. Renewing is a new request; approved
 *   before the end, the new period starts when the old one ends (no gap, no overlap). Not renewing is how to cancel.
 */
final class StorageAddons
{
    public const PERIODS = StorageAddon::PERIODS;

    public const GB = 1024 ** 3;

    /** Requests a day per person, apps and website together (AppServiceProvider's `upgrade-request` limiter). */
    public const REQUESTS_A_DAY = 5;

    /** The person is told this many days before an add-on ends. */
    public const REMIND_DAYS = 3;

    public function __construct(
        private readonly StorageAccount $account,
        private readonly StorageMeter $meter,
        private readonly AuditLog $audit,
    ) {}

    /** "+5 GB storage" (English, for staff, emails' subjects in English and the audit log). */
    public static function label(int $bytes): string
    {
        return '+'.Formats::size($bytes).' storage';
    }

    /** "+5 GB". */
    public static function size(int $bytes): string
    {
        return '+'.Formats::size($bytes);
    }

    /** Whether the person's plan takes add-ons (the biggest plan among their workspaces, as their storage is). */
    public function allowed(User $user): bool
    {
        return $this->account->plan($user->id)->addons_allowed;
    }

    /**
     * The packs the person may buy now: on, and for their plan; none when the plan takes no add-ons.
     *
     * @return Collection<int, StorageAddon>
     */
    public function packsFor(User $user): Collection
    {
        $plan = $this->account->plan($user->id);
        if (! $plan->addons_allowed) {
            return collect();
        }

        return StorageAddon::query()->offered()->get()->filter(fn (StorageAddon $pack): bool => $pack->forPlan($plan))->values();
    }

    /**
     * The person's add-ons counting now, the one ending first at the top.
     *
     * @return Collection<int, UserAddon>
     */
    public function running(int $userId): Collection
    {
        return UserAddon::query()->with('pack:id,name')->where('user_id', $userId)->running()
            ->orderByRaw('CASE WHEN ends_at IS NULL THEN 1 ELSE 0 END')->orderBy('ends_at')->orderBy('id')->get();
    }

    /**
     * The person's add-ons that start later (renewals approved before the current one ends).
     *
     * @return Collection<int, UserAddon>
     */
    public function upcoming(int $userId): Collection
    {
        return UserAddon::query()->with('pack:id,name')->where('user_id', $userId)->whereNull('ended_reason')->where('starts_at', '>', now())
            ->orderBy('starts_at')->orderBy('id')->get();
    }

    /** The person's newest storage request, open or decided. */
    public function latestFor(User $user): ?UpgradeRequest
    {
        return UpgradeRequest::query()->forStorage()->where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The person's storage request still waiting. */
    public function openFor(User $user): ?UpgradeRequest
    {
        return UpgradeRequest::query()->forStorage()->where('user_id', $user->id)->where('status', UpgradeRequest::PENDING)
            ->whereNull('cancelled_at')->latest('created_at')->first();
    }

    /**
     * A request for the pack [$addonId] for a [$period] (`month`, or `year` when the pack has a yearly price), from
     * [$workspaceId] (where it was asked; the storage is the person's). `403 addons_not_allowed` on a plan without
     * add-ons; `404 addon_not_found` for a pack that is off, for other plans or unknown; `409 request_pending` with the
     * storage request already waiting.
     */
    public function request(User $user, int $workspaceId, int $addonId, string $period = 'month', ?string $message = null): UpgradeRequest
    {
        if (! in_array($period, self::PERIODS, true)) {
            throw ValidationException::withMessages(['period' => 'Choose month or year.']);
        }
        $plan = $this->account->plan($user->id);
        if (! $plan->addons_allowed) {
            throw new ApiError(403, 'addons_not_allowed', 'Your plan doesn\'t include storage add-ons. Change plan to get more storage.');
        }
        $pack = $this->packsFor($user)->firstWhere('id', $addonId);
        if (! $pack instanceof StorageAddon) {
            throw new ApiError(404, 'addon_not_found', 'This storage add-on is not available.');
        }
        $amount = $pack->priceFor($period);
        if ($amount === null) {
            throw ValidationException::withMessages(['period' => 'This storage add-on is sold by the month only.']);
        }

        $request = DB::transaction(function () use ($user, $workspaceId, $plan, $pack, $period, $amount, $message): UpgradeRequest {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $pending = $this->openFor($user);
            if ($pending instanceof UpgradeRequest) {
                throw new ApiError(409, 'request_pending', 'Your request for '.UpgradeRequests::subjectName($pending).' is still waiting. We will tell you once it is decided.',
                    ['request' => app(UpgradeRequests::class)->payload($pending, created: true)]);
            }

            return UpgradeRequest::query()->create([
                'user_id' => $user->id,
                'workspace_id' => $workspaceId,
                'kind' => UpgradeRequest::KIND_STORAGE,
                'plan' => $plan->key,
                'storage_addon_id' => $pack->id,
                'addon_bytes' => $pack->bytes,
                'addon_period' => $period,
                'message' => filled($message) ? mb_substr(trim((string) $message), 0, 1000) : null,
                'amount_due' => $pack->priceText($period),
                'amount_due_pkr' => $pack->currency === 'PKR' ? $amount : null,
                'currency' => $pack->currency,
                'status' => UpgradeRequest::PENDING,
            ]);
        });
        $this->audit->record('storage_addon_requested', $user->id, $request, 'Asked for '.self::label($pack->bytes)." ({$request->reference_code})",
            ['addon_id' => $pack->id, 'bytes' => $pack->bytes, 'period' => $period]);
        $this->tell($request, StorageAddonMail::REQUESTED);
        // Staff hear of it at once, bell and email, as of a plan request.
        app(UpgradeRequests::class)->alertStaff($request, UpgradeRequests::ALERT_REQUESTED);

        return $request;
    }

    /**
     * When the storage of [$request] would start if approved now: when the person's add-on of the same pack ends, while
     * one is running or waiting to start (a renewal: no gap, no overlap); otherwise now.
     */
    public function startsAt(UpgradeRequest $request): Carbon
    {
        $end = $request->storage_addon_id === null ? null : UserAddon::query()->where('user_id', $request->user_id)
            ->where('storage_addon_id', $request->storage_addon_id)->whereNull('ended_reason')->where('ends_at', '>', now())->max('ends_at');

        return $end !== null ? Carbon::parse($end) : now();
    }

    /** Until when [$request]'s storage lasts by default: its month or year from startsAt(). */
    public function defaultUntil(UpgradeRequest $request): Carbon
    {
        return self::addPeriod($this->startsAt($request), $request->addon_period ?? 'month');
    }

    /**
     * Approves a storage request: the pack's storage counts from startsAt() (now, or when the same pack's add-on ends
     * for a renewal) until [$until] (by default the end of the month or year asked for), with an optional word to the
     * person. `403` for anyone but staff who answer upgrade requests, `409 request_decided` once decided, `409
     * wrong_kind` for a plan request, `422 validation_failed` for an end before the start.
     */
    public function approve(UpgradeRequest $request, User $staff, ?Carbon $until = null, ?string $message = null): UserAddon
    {
        self::authorize($staff);
        UpgradeRequests::assertKind($request, UpgradeRequest::KIND_STORAGE);
        $message = filled($message) ? mb_substr(trim((string) $message), 0, 1000) : null;

        [$request, $addon] = DB::transaction(function () use ($request, $staff, $until, $message): array {
            $current = UpgradeRequests::lock($request);
            UpgradeRequests::assertOpen($current);
            $bytes = $current->addonBytes();
            if ($bytes <= 0) {
                throw new ApiError(409, 'addon_not_found', 'This request has no storage add-on any more.');
            }
            $starts = $this->startsAt($current);
            $ends = $until ?? self::addPeriod($starts, $current->addon_period ?? 'month');
            if ($ends->lessThanOrEqualTo($starts)) {
                throw new ApiError(422, 'validation_failed', 'Choose an end after '.$starts->toDayDateTimeString().'.', ['errors' => ['until' => ['Choose an end after the start.']]]);
            }
            $addon = UserAddon::query()->create([
                'user_id' => $current->user_id,
                'storage_addon_id' => $current->storage_addon_id,
                'upgrade_request_id' => $current->id,
                'bytes' => $bytes,
                'period' => $current->addon_period ?? 'month',
                'starts_at' => $starts,
                'ends_at' => $ends,
            ]);
            $current->forceFill([
                'status' => UpgradeRequest::APPROVED, 'approved_until' => $ends,
                'decided_by' => $staff->id, 'decided_at' => now(), 'reply' => $message,
            ])->save();

            return [$current, $addon];
        });
        $this->meter->refresh($request->user_id);
        $this->audit->record('storage_addon_approved', $staff->id, $request, self::label($addon->bytes).' approved for '.Str::limit($request->user->email, 120, '')
            .' until '.$addon->ends_at?->toDateString(), ['user_addon_id' => $addon->id, 'bytes' => $addon->bytes, 'ends_at' => $addon->ends_at?->toIso8601String()]);
        $this->tell($request, StorageAddonMail::APPROVED, $addon->starts_at->isFuture() ? $addon->starts_at : null);

        return $addon;
    }

    /** Declines a storage request with [$reply]; nothing is added. Same checks as approve(). */
    public function decline(UpgradeRequest $request, User $staff, string $reply): void
    {
        self::authorize($staff);
        UpgradeRequests::assertKind($request, UpgradeRequest::KIND_STORAGE);
        $request = DB::transaction(function () use ($request, $staff, $reply): UpgradeRequest {
            $current = UpgradeRequests::lock($request);
            UpgradeRequests::assertOpen($current);
            $current->forceFill(['status' => UpgradeRequest::DECLINED, 'reply' => mb_substr(trim($reply), 0, 1000), 'decided_by' => $staff->id, 'decided_at' => now()])->save();

            return $current;
        });
        $this->audit->record('storage_addon_declined', $staff->id, $request, UpgradeRequests::subjectName($request).' declined for '.Str::limit($request->user->email, 120, ''));
        $this->tell($request, StorageAddonMail::DECLINED);
    }

    /**
     * Ends a running add-on now: `refunded` (the money went back) or `ended`. It stops counting at once; nothing the
     * person stored is deleted. Staff who answer upgrade requests only.
     */
    public function end(UserAddon $addon, User $staff, string $reason): void
    {
        self::authorize($staff);
        if (! in_array($reason, ['refunded', 'ended'], true)) {
            throw new \InvalidArgumentException('Say refunded or ended.');
        }
        DB::transaction(function () use ($addon, $staff, $reason): void {
            $current = UserAddon::query()->lockForUpdate()->findOrFail($addon->id);
            $ends = $current->ends_at !== null && $current->ends_at->isPast() ? $current->ends_at : now();
            $current->forceFill(['ends_at' => $ends, 'ended_reason' => $reason, 'ended_by' => $staff->id])->save();
        });
        $user = User::query()->find($addon->user_id);
        $this->audit->record($reason === 'refunded' ? 'storage_addon_refunded' : 'storage_addon_ended', $staff->id, $user,
            ($reason === 'refunded' ? 'Refunded ' : 'Ended ').self::label($addon->bytes).($user !== null ? ' of '.Str::limit($user->email, 120, '') : ''),
            ['user_addon_id' => $addon->id, 'bytes' => $addon->bytes]);
        $this->meter->refresh($addon->user_id);
    }

    /**
     * Add-ons whose period is over (scheduled, `storage:expire-addons`): each is marked `expired` once, logged, and the
     * person's level settled again. They stopped counting at their end already; this only writes it down.
     */
    public function expire(): int
    {
        $count = 0;
        UserAddon::query()->whereNull('ended_reason')->whereNotNull('ends_at')->where('ends_at', '<=', now())
            ->lazyById(200)
            ->each(function (UserAddon $addon) use (&$count): void {
                $marked = UserAddon::query()->whereKey($addon->id)->whereNull('ended_reason')->update(['ended_reason' => 'expired', 'updated_at' => now()]);
                if ($marked === 0) {
                    return;
                }
                $count++;
                try {
                    $user = User::query()->find($addon->user_id);
                    $this->audit->record('storage_addon_expired', null, $user, self::label($addon->bytes).' ended'.($user !== null ? ' for '.Str::limit($user->email, 120, '') : ''),
                        ['user_addon_id' => $addon->id, 'bytes' => $addon->bytes]);
                    $this->meter->refresh($addon->user_id);
                    // The end day: the person is told once, unless a renewal carries on from here.
                    if (! $this->renewed($addon) && UserAddon::query()->whereKey($addon->id)->whereNull('ended_notice_at')->update(['ended_notice_at' => now()]) === 1) {
                        $this->tellEnd($addon, StorageAddonMail::ENDED);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $count;
    }

    /**
     * Add-ons ending within 3 days (scheduled with expire()): the person is told once, with a Renew link, unless a
     * renewal already carries on from the end.
     */
    public function remind(): int
    {
        $count = 0;
        UserAddon::query()->whereNull('ended_reason')->whereNull('ending_notice_at')->where('starts_at', '<=', now())
            ->whereNotNull('ends_at')->where('ends_at', '>', now())->where('ends_at', '<=', now()->addDays(self::REMIND_DAYS))
            ->lazyById(200)
            ->each(function (UserAddon $addon) use (&$count): void {
                if (UserAddon::query()->whereKey($addon->id)->whereNull('ending_notice_at')->update(['ending_notice_at' => now()]) === 0 || $this->renewed($addon)) {
                    return;
                }
                $count++;
                try {
                    $this->tellEnd($addon, StorageAddonMail::ENDING);
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $count;
    }

    /** Whether an add-on of the same pack starts by [$addon]'s end and lasts past it: a renewal. */
    public function renewed(UserAddon $addon): bool
    {
        return $addon->storage_addon_id !== null && $addon->ends_at !== null && UserAddon::query()->where('user_id', $addon->user_id)
            ->where('storage_addon_id', $addon->storage_addon_id)->whereKeyNot($addon->id)->whereNull('ended_reason')
            ->where('starts_at', '<=', $addon->ends_at)->where('ends_at', '>', $addon->ends_at)->exists();
    }

    /** Renew: Get more storage with [$addon]'s pack and period chosen. */
    public static function renewUrl(UserAddon $addon): string
    {
        if ($addon->storage_addon_id === null) {
            return self::packsUrl();
        }
        $query = ['pack' => $addon->storage_addon_id, 'period' => $addon->period];
        try {
            return GetMoreStorage::getUrl($query, panel: 'app');
        } catch (Throwable) {
            return url('/app/settings/storage/more').'?'.http_build_query($query);
        }
    }

    /**
     * The rate limiter key of [$userId]'s requests: the one `throttle:upgrade-request` uses for the person's devices
     * (Illuminate\Routing\Middleware\ThrottleRequests hashes the limiter's name with its key), so the website and the
     * apps share one bucket.
     */
    public static function requestLimiterKey(int $userId): string
    {
        return md5('upgrade-request'.'upgrade-request:'.$userId);
    }

    /** Settings › Storage on the website. */
    public static function storageUrl(): string
    {
        return StorageAlerts::freeUpUrl();
    }

    private static function addPeriod(Carbon $from, string $period): Carbon
    {
        return $period === 'year' ? $from->copy()->addYearNoOverflow() : $from->copy()->addMonthNoOverflow();
    }

    /** @return array<string, mixed> a pack as the API lists it */
    public static function packPayload(StorageAddon $pack): array
    {
        return [
            'id' => $pack->id,
            'name' => $pack->name,
            'bytes' => $pack->bytes,
            'currency' => $pack->currency,
            'price' => $pack->price,
            'yearly_price' => $pack->yearly_price,
            'price_text' => $pack->priceText('month'),
            'yearly_price_text' => $pack->priceText('year'),
        ];
    }

    /** @return array<string, mixed> a bought add-on as the API shows it */
    public static function addonPayload(UserAddon $addon): array
    {
        return [
            'id' => $addon->id,
            'name' => $addon->pack->name ?? self::size($addon->bytes),
            'bytes' => $addon->bytes,
            'period' => $addon->period,
            'starts_at' => $addon->starts_at->toAtomString(),
            'ends_at' => $addon->ends_at?->toAtomString(),
        ];
    }

    /** @return array{id: int|null, name: string, bytes: int, period: string} `addon` of a storage request */
    public static function requestAddon(UpgradeRequest $request): array
    {
        $bytes = $request->addonBytes();

        return [
            'id' => $request->storage_addon_id,
            'name' => $request->storageAddon->name ?? self::size($bytes),
            'bytes' => $bytes,
            'period' => $request->addon_period ?? 'month',
        ];
    }

    /** Where Get more storage opens on the website: the packs, or the plans when the person's plan takes none. */
    public function buyUrl(User $user): string
    {
        return $this->allowed($user) ? self::packsUrl() : UpgradeFlow::chooseUrl();
    }

    public static function packsUrl(): string
    {
        try {
            return GetMoreStorage::getUrl(panel: 'app');
        } catch (Throwable) {
            return url('/app/settings/storage/more');
        }
    }

    /**
     * `GET /api/v1/storage/addons`: whether the plan takes add-ons, the packs, the person's running add-ons, their
     * newest storage request and where to buy.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $plan = $this->account->plan($user->id);
        $latest = $this->latestFor($user);

        return [
            'allowed' => $plan->addons_allowed,
            'plan' => ['key' => $plan->key, 'name' => $plan->name],
            'packs' => $this->packsFor($user)->map(fn (StorageAddon $pack): array => self::packPayload($pack))->values()->all(),
            'active' => $this->running($user->id)->map(fn (UserAddon $addon): array => self::addonPayload($addon))->values()->all(),
            // Renewals approved before the current one ends, starting then.
            'upcoming' => $this->upcoming($user->id)->map(fn (UserAddon $addon): array => self::addonPayload($addon))->values()->all(),
            'request' => $latest !== null ? app(UpgradeRequests::class)->payload($latest) : null,
            'buy_url' => self::packsUrl(),
            'upgrade_url' => UpgradeFlow::chooseUrl(),
        ];
    }

    /** Only staff who answer upgrade requests decide on storage add-ons. */
    private static function authorize(User $staff): void
    {
        if (! StaffAccess::can('upgrades.manage', $staff)) {
            throw new AuthorizationException('Only staff who answer upgrade requests can do this.');
        }
    }

    /** The email and the Activity item when [$addon] ends in 3 days ([$state] ENDING) or ended (ENDED), with Renew. */
    private function tellEnd(UserAddon $addon, string $state): void
    {
        $user = User::query()->find($addon->user_id);
        if ($user === null || $addon->ends_at === null) {
            return;
        }
        $size = self::size($addon->bytes);
        $language = StorageAlerts::language($user);
        $end = $addon->ends_at->copy()->setTimezone(app(SettingsRepository::class)->timezoneFor($user));
        $renew = self::renewUrl($addon);
        try {
            Mail::to($user->email)->queue(new StorageAddonMail(state: $state, language: $language, size: $size, amount: '', reference: '',
                until: ConsoleDates::date($end, $language), reply: null, url: $renew));
        } catch (Throwable $e) {
            report($e);
        }
        $date = $end->format('M j, Y');
        $state === StorageAddonMail::ENDING
            ? app(ActivityFeed::class)->post($user, 'storage_addon_ending', ActivityFeed::line(':size storage ends on :date', ['size' => $size, 'date' => $date]),
                ActivityFeed::line("Add-ons don't renew on their own. Renew to keep it; the new period starts when this one ends."), null, 'heroicon-o-clock', url: $renew)
            : app(ActivityFeed::class)->post($user, 'storage_addon_ended', ActivityFeed::line(':size storage ended', ['size' => $size]),
                ActivityFeed::line('Nothing you stored was deleted. Renew to get the storage back.'), null, 'heroicon-o-circle-stack', url: $renew);
    }

    /** The email and the Activity item of [$state], in the person's language. */
    private function tell(UpgradeRequest $request, string $state, ?Carbon $from = null): void
    {
        $user = $request->user;
        $bytes = $request->addonBytes();
        $size = self::size($bytes);
        $language = StorageAlerts::language($user);
        $zone = app(SettingsRepository::class)->timezoneFor($user);
        $until = $request->approved_until?->copy()->setTimezone($zone);
        $from = $from?->copy()->setTimezone($zone);
        $amount = $request->amount_due_pkr !== null ? Plan::rupees($request->amount_due_pkr) : trim(str_replace([' a month', ' a year'], '', (string) $request->amount_due));
        $statusUrl = UpgradeFlow::statusUrl($request);
        try {
            Mail::to($user->email)->queue(new StorageAddonMail(
                state: $state,
                language: $language,
                size: $size,
                amount: $amount,
                reference: (string) $request->reference_code,
                until: $until !== null ? ConsoleDates::date($until, $language) : null,
                reply: $state === StorageAddonMail::REQUESTED ? null : $request->reply,
                url: match ($state) {
                    StorageAddonMail::APPROVED => self::storageUrl(),
                    StorageAddonMail::REQUESTED => UpgradeFlow::payUrl($request),
                    default => $statusUrl,
                },
                startsOn: $from !== null ? ConsoleDates::date($from, $language) : null,
            ));
        } catch (Throwable $e) {
            report($e);
        }
        $feed = app(ActivityFeed::class);
        match ($state) {
            StorageAddonMail::APPROVED => $feed->post($user, 'storage_addon_approved', ActivityFeed::line(':size storage added', ['size' => $size]),
                $request->reply ?? match (true) {
                    $from !== null && $until !== null => ActivityFeed::line('From :from until :date. Thank you!', ['from' => $from->format('M j, Y'), 'date' => $until->format('M j, Y')]),
                    $until !== null => ActivityFeed::line('Until :date. Thank you!', ['date' => $until->format('M j, Y')]),
                    default => ActivityFeed::line('Thank you!'),
                },
                null, 'heroicon-o-check-badge', url: self::storageUrl()),
            StorageAddonMail::DECLINED => $feed->post($user, 'storage_addon_declined', ActivityFeed::line('Your request for :size storage was declined', ['size' => $size]),
                $request->reply ?? ActivityFeed::line('Write to us if you have a question.'), null, 'heroicon-o-x-circle', url: $statusUrl),
            default => $feed->post($user, 'storage_addon_requested', ActivityFeed::line('You asked for :size storage', ['size' => $size]),
                ActivityFeed::line('Send :amount, then add the receipt. Reference :reference.', ['amount' => $amount, 'reference' => (string) $request->reference_code]),
                null, 'heroicon-o-circle-stack', url: UpgradeFlow::payUrl($request)),
        };
    }
}

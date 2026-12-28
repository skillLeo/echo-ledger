<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Enums\SttProviderKey;
use App\Exceptions\ApiError;
use App\Filament\Pages\StartTrial;
use App\Models\Plan;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\PrepLimits;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAlerts;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsagePeriod;
use App\Services\Workspaces\PlanLimits;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Support\Brand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a person may use (since v1.6, P1, docs/API.md "Entitlements"): the server alone decides. A person acting in a
 * workspace has its plan's features and limits (the default plan once the plan's end date has passed), with the super
 * admin's overrides for that person on top (a feature on or off, a limit higher, lower or none). Every route that uses
 * something paid asks here (through App\Services\Workspaces\PlanLimits for the limits); the apps only show the answer
 * of `GET /api/me/entitlements`.
 */
final class Entitlements
{
    /** What `403 feature_not_in_plan` says for each feature. */
    public const LOCKED = [
        'platform_transcription' => 'Transcription on '.Brand::TOKEN.' is not in your plan: add your free Groq key in Settings › Transcription key, or upgrade',
        'views' => 'Roman Urdu, English and Urdu views are not in your plan',
        'double_check' => 'Double-check is not in your plan',
        'screen_moments' => 'Screen moments are not in your plan',
        'connector' => 'Asking an AI assistant about your recordings is not in your plan',
        'team' => 'Team workspaces are not in your plan',
        'premium_engines' => 'Premium engines are not in your plan',
        'live_translate' => 'Live Translate is not in your plan',
        'ai_notes' => 'AI notes are not in your plan',
    ];

    /** Since GT-01: the premium engines `routing.open_premium_for` may open by language (opensPremiumFor). */
    public const OPEN_PREMIUM_ENGINES = ['elevenlabs'];

    /** And for a feature with no sentence of its own. */
    public const LOCKED_OTHER = 'This is not in your plan';

    /** What `403 feature_not_in_plan` says for [$feature], in English, with the product's name where it has one. */
    public static function lockedMessage(string $feature): string
    {
        return Brand::fill(self::LOCKED[$feature] ?? self::LOCKED_OTHER);
    }

    /** @var array<int, Plan> */
    private array $plans = [];

    /** @var array<int, Plan> */
    private array $paid = [];

    /** @var array<int, Workspace|null> */
    private array $workspaces = [];

    /** @var array<int, array{features: array<string, bool>, limits: array<string, int|float|null>}> overrides() by user */
    private array $overrides = [];

    /** Whether this reader serves one request (forRequest()): only then are the overrides kept between calls. */
    private bool $forRequest = false;

    /** @var list<Plan>|null offered(), kept while this reader serves one request */
    private ?array $offered = null;

    /**
     * Marks this reader as the one a request shares (AppServiceProvider): it keeps each person's overrides it read
     * until forget(), which every change of them calls. Anywhere else each call reads them afresh.
     */
    public function forRequest(): self
    {
        $this->forRequest = true;

        return $this;
    }

    /**
     * The workspace's plan as it applies now: past its end date, the default plan, or since 2.0.0-ap the lower plan
     * approved to start then (until the hourly run switches it). Since PR-H06 the free trial's plan while the trial
     * runs and the workspace's own plan costs nothing (Trials::covers()).
     */
    public function plan(int $workspaceId): Plan
    {
        if (isset($this->plans[$workspaceId])) {
            return $this->plans[$workspaceId];
        }
        $paid = $this->paidPlan($workspaceId);
        $trial = Trials::covers($this->workspaces[$workspaceId] ?? null, $paid) ? Trials::plan() : null;

        // Kept for this request only (the service is made again for the next one).
        return $this->plans[$workspaceId] = $trial instanceof Plan && $trial->ranksAbove($paid) ? $trial : $paid;
    }

    /**
     * Since PR-H06: the plan the workspace is on without the free trial, which plan changes start from (a trial
     * user's Upgrade to Pro is a move up from Free, and a plan bought ends the trial). With [$lock] (the caller holds the
     * workspace's row, and called forget()) as it is now, whatever the transaction has read before.
     */
    public function paidPlan(int $workspaceId, bool $lock = false): Plan
    {
        if (isset($this->paid[$workspaceId])) {
            return $this->paid[$workspaceId];
        }
        $workspace = Workspace::query()->with('plan')->when($lock, fn ($q) => $q->lockForUpdate())->find($workspaceId);
        $this->workspaces[$workspaceId] = $workspace;

        return $this->paid[$workspaceId] = match (true) {
            ! $workspace instanceof Workspace => Plan::personal(),
            $workspace->plan_expires_at !== null && $workspace->plan_expires_at->isPast() => UpgradeRequests::nextPlan($workspace->id) ?? Plan::defaultPlan(),
            default => $workspace->plan ?? Plan::personal(),
        };
    }

    /** Since PR-H06: when the workspace's free trial ends while it is on it (plan() is the trial's plan), else null. */
    public function trialEndsAt(int $workspaceId): ?Carbon
    {
        return $this->plan($workspaceId)->is($this->paidPlan($workspaceId)) ? null : Trials::endsAt($this->workspaces[$workspaceId] ?? null);
    }

    /** Forgets what was read, after a plan or an override changed. */
    public function forget(): void
    {
        $this->plans = [];
        $this->paid = [];
        $this->workspaces = [];
        $this->overrides = [];
        $this->offered = null;
    }

    /**
     * Reads the plans of [$workspaceIds] and the overrides of [$userIds] at once, for a question about many people: every
     * answer after it is the one given without it, in a handful of queries for all of them together. It fills only what was
     * not read yet. A workspace with a plan change waiting is left to plan().
     *
     * @param  list<int>  $workspaceIds
     * @param  list<int>  $userIds
     */
    public function prime(array $workspaceIds, array $userIds): void
    {
        $workspaces = Workspace::query()->with('plan')->findMany(array_values(array_diff($workspaceIds, array_keys($this->plans), array_keys($this->paid))));
        $ended = $workspaces->filter(fn (Workspace $w): bool => $w->plan_expires_at !== null && $w->plan_expires_at->isPast());
        $waiting = $ended->isEmpty() ? [] : UpgradeRequest::query()->waitingToStart()->whereIn('workspace_id', $ended->modelKeys())->pluck('workspace_id')->all();
        $default = $ended->count() > count($waiting) ? Plan::defaultPlan() : null;
        $trial = $workspaces->contains(fn (Workspace $w): bool => Trials::endsAt($w) !== null) ? Trials::plan() : null;
        // By id: a search through a list for each of many workspaces would take the square of their number.
        [$past, $waits] = [array_flip($ended->modelKeys()), array_flip($waiting)];
        foreach ($workspaces as $workspace) {
            $paid = isset($past[$workspace->id]) ? (isset($waits[$workspace->id]) ? null : $default) : $workspace->plan;
            if ($paid instanceof Plan) {
                $this->workspaces[$workspace->id] = $workspace;
                $this->paid[$workspace->id] = $paid;
                $this->plans[$workspace->id] = $trial instanceof Plan && Trials::covers($workspace, $paid) && $trial->ranksAbove($paid) ? $trial : $paid;
            }
        }
        foreach (User::query()->toBase()->whereIn('id', array_diff($userIds, array_keys($this->overrides)))->pluck('entitlement_overrides', 'id') as $id => $raw) {
            $raw = is_string($raw) ? json_decode($raw, true) : null;
            $features = array_filter(is_array($raw['features'] ?? null) ? $raw['features'] : [], fn ($v, $k): bool => is_bool($v) && isset(Features::ALL[$k]), ARRAY_FILTER_USE_BOTH);
            $limits = array_filter(is_array($raw['limits'] ?? null) ? $raw['limits'] : [], fn ($v, $k): bool => isset(Features::LIMITS[$k]) && ($v === null || is_numeric($v)), ARRAY_FILTER_USE_BOTH);
            array_walk($limits, function (mixed &$v, string $k): void {
                $v = $v === null ? null : ($k === 'ai_usd_month' ? (float) $v : (int) $v);
            });
            $this->overrides[(int) $id] = ['features' => $features, 'limits' => $limits];
        }
    }

    /** @return array{features: array<string, bool>, limits: array<string, int|float|null>} the person's own overrides */
    public function overrides(?int $userId): array
    {
        if ($userId !== null && isset($this->overrides[$userId])) {
            return $this->overrides[$userId];
        }
        $raw = $userId === null ? null : User::query()->whereKey($userId)->value('entitlement_overrides');
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;
        $features = is_array($raw['features'] ?? null) ? array_filter($raw['features'], fn ($v, $k): bool => is_bool($v) && isset(Features::ALL[$k]), ARRAY_FILTER_USE_BOTH) : [];
        $limits = [];
        foreach (is_array($raw['limits'] ?? null) ? $raw['limits'] : [] as $key => $value) {
            if (isset(Features::LIMITS[$key]) && ($value === null || is_numeric($value))) {
                $limits[$key] = $value === null ? null : ($key === 'ai_usd_month' ? (float) $value : (int) $value);
            }
        }

        $read = ['features' => $features, 'limits' => $limits];

        return $userId === null || ! $this->forRequest ? $read : $this->overrides[$userId] = $read;
    }

    public function allows(int $workspaceId, ?int $userId, string $feature): bool
    {
        if (Features::isFree($feature)) {
            return true;
        }
        $overrides = $this->overrides($userId)['features'];

        return $overrides[$feature] ?? $this->plan($workspaceId)->allows($feature);
    }

    /** @return array<string, bool> every feature of the registry, on or off */
    public function features(int $workspaceId, ?int $userId): array
    {
        $map = [];
        foreach (Features::keys() as $feature) {
            $map[$feature] = $this->allows($workspaceId, $userId, $feature);
        }

        return $map;
    }

    /**
     * A limit of the registry for this person in this workspace; null = no limit. Retention belongs to the workspace:
     * its owner's override counts, whoever asks.
     */
    public function limit(int $workspaceId, ?int $userId, string $key): int|float|null
    {
        if ($key === 'retention_days') {
            $userId = self::ownerOf($workspaceId);
        }

        return $this->limitOn($this->plan($workspaceId), $userId, $key);
    }

    /**
     * Since 2.0.0-ap: the limit [$key] the person would have on [$plan] (their own overrides still count), for the
     * preview of a plan change. Retention: pass the workspace's owner as limit() does.
     */
    public function limitOn(Plan $plan, ?int $userId, string $key): int|float|null
    {
        $overrides = $this->overrides($userId)['limits'];

        return array_key_exists($key, $overrides) ? $overrides[$key] : $plan->limit($key);
    }

    /** Since 2.0.0-ap: whether the person would have [$feature] on [$plan] (their own overrides still count). */
    public function allowsOn(Plan $plan, ?int $userId, string $feature): bool
    {
        if (Features::isFree($feature)) {
            return true;
        }

        return $this->overrides($userId)['features'][$feature] ?? $plan->allows($feature);
    }

    public static function ownerOf(int $workspaceId): ?int
    {
        $owner = DB::table('workspace_user')->where('workspace_id', $workspaceId)->where('role', 'owner')->orderBy('id')->value('user_id');

        return $owner === null ? null : (int) $owner;
    }

    /** `403 feature_not_in_plan` with `feature` and `lowest_plan` (the plan whose badge the apps show). */
    public function assertFeature(int $workspaceId, ?int $userId, string $feature): void
    {
        if (! $this->allows($workspaceId, $userId, $feature)) {
            throw self::locked($feature);
        }
    }

    public static function locked(string $feature): ApiError
    {
        return new ApiError(403, 'feature_not_in_plan', str_replace(Brand::TOKEN, ':brand', self::LOCKED[$feature] ?? self::LOCKED_OTHER), [
            'feature' => $feature,
            'lowest_plan' => app(self::class)->lowestPlan($feature)?->key,
        ], values: ['brand' => Brand::name()]);
    }

    /**
     * The plans on offer, cheapest first.
     *
     * @return list<Plan>
     */
    public function offered(): array
    {
        if ($this->forRequest && $this->offered !== null) {
            return $this->offered;
        }
        $offered = Plan::query()->where('on_offer', true)->whereNull('archived_at')->orderBy('sort_order')->orderBy('price_usd')->orderBy('id')->get()->all();

        return $this->forRequest ? $this->offered = $offered : $offered;
    }

    /** The cheapest plan on offer that grants [$feature]. */
    public function lowestPlan(string $feature): ?Plan
    {
        foreach ($this->offered() as $plan) {
            if ($plan->allows($feature)) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Since 2.0.0-ch: the cheapest plan on offer with transcription on the server and one of [$engines] on its list (the
     * `lowest_plan` of live captions and dictation).
     *
     * @param  list<string>  $engines
     */
    public function lowestPlanWithEngine(array $engines): ?Plan
    {
        foreach ($this->offered() as $plan) {
            if ($plan->allows('platform_transcription') && array_intersect($engines, $plan->engineList()) !== []) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Trial minutes of transcription on EchoLedger left for a person whose plan leaves it out (the plan's trial minutes,
     * set by the admin, less what the person's recordings ever used on the server's engines); 0 with the feature.
     */
    public function trialMinutesLeft(int $workspaceId, ?int $userId): int
    {
        $trial = $this->plan($workspaceId)->trial_minutes;
        if ($userId === null || $trial <= 0 || $this->allows($workspaceId, $userId, 'platform_transcription')) {
            return 0;
        }
        $used = (int) UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)
            ->where('user_id', $userId)->where('billable', true)->sum('billed_ms') / 60000;

        return max(0, $trial - (int) ceil($used));
    }

    /** Whether the server's own engines may transcribe this person's recording: the feature, or trial minutes left. */
    public function platformTranscription(int $workspaceId, ?int $userId): bool
    {
        return $this->allows($workspaceId, $userId, 'platform_transcription') || $this->trialMinutesLeft($workspaceId, $userId) > 0;
    }

    /**
     * Whether a key of the person's own takes over once the month's minutes are used: on the free plan with
     * transcription on EchoLedger and minutes a month ("120 minutes a month, then your own Groq key"). A paid plan
     * never turns to it, and a plan without a limit never needs it.
     */
    public function takesOwnKeyAfterMinutes(int $workspaceId, ?int $userId): bool
    {
        return $this->plan($workspaceId)->costsNothing() && $this->allows($workspaceId, $userId, 'platform_transcription')
            && $this->limit($workspaceId, $userId, 'monthly_minutes') > 0;
    }

    /** Whether it does for this person now: such a plan, and a key saved. */
    public function goesOnWithOwnKey(int $workspaceId, ?int $userId): bool
    {
        return $this->takesOwnKeyAfterMinutes($workspaceId, $userId) && app(TranscriptionKeys::class)->keyFor($userId) !== null;
    }

    /** @return list<string> the engines this person may use now */
    public function engines(int $workspaceId, ?int $userId): array
    {
        $platform = $this->platformTranscription($workspaceId, $userId);
        $premium = $this->allows($workspaceId, $userId, 'premium_engines');
        // One that may not hear customers is nobody's. Whether an engine has its key is asked by who starts it, not here: a
        // call's live captions ask the database nothing more for it.
        $settings = app(SettingsRepository::class);

        return array_values(array_filter($this->plan($workspaceId)->engineList(), fn (string $engine): bool => in_array($engine, Features::OWN_ENGINES, true)
            || ($platform && (! in_array($engine, Features::PREMIUM_ENGINES, true) || ($premium && $settings->mayHear(SttProviderKey::from($engine)))))));
    }

    /**
     * Whether the server's engine [$provider] may transcribe this person's recording (the speech provider key), in
     * [$language] when known: since GT-01 a premium engine the console opens for that language counts (opensPremiumFor).
     */
    public function allowsEngine(int $workspaceId, ?int $userId, SttProviderKey $provider, ?string $language = null): bool
    {
        if (! UsageLedger::isBillable($provider)) {
            return true; // on-device and self-hosted engines cost nothing
        }

        return in_array($provider->value, $this->engines($workspaceId, $userId), true)
            || $this->opensPremiumFor($workspaceId, $userId, $provider, $language);
    }

    /**
     * Whether the premium engine [$provider] may take this person's recording in [$language] after the call: a plan
     * with premium engines, or the console opened it for that language (opensPremiumFor). LanguageRouter asks this.
     */
    public function allowsPremium(int $workspaceId, ?int $userId, SttProviderKey $provider, ?string $language): bool
    {
        return $this->allows($workspaceId, $userId, 'premium_engines') || $this->opensPremiumFor($workspaceId, $userId, $provider, $language);
    }

    /**
     * Since GT-01 (Gulf plan): ElevenLabs hears Arabic far better than Whisper, so a recording in one of the languages
     * of `routing.open_premium_for` (`["ar"]`; none by default, which turns this off) may use it on
     * every paid plan with transcription on the server, premium engines or not, and on the free trial (plan() is then
     * the trial's plan). A plan that costs nothing (Free, though it has the server's Whisper) stays as it is, so
     * do the other premium engines and every other language.
     */
    public function opensPremiumFor(int $workspaceId, ?int $userId, SttProviderKey $provider, ?string $language): bool
    {
        $language = LanguageChoice::normalize($language);
        if ($language === null || ! in_array($provider->value, self::OPEN_PREMIUM_ENGINES, true)) {
            return false;
        }

        return in_array($language, self::openPremiumFor(), true) && app(LanguageRouter::class)->configured($provider) && ! $this->plan($workspaceId)->costsNothing()
            && $this->allows($workspaceId, $userId, 'platform_transcription');
    }

    /** @return list<string> the languages of `routing.open_premium_for` */
    private static function openPremiumFor(): array
    {
        $open = app(SettingsRepository::class)->get('routing.open_premium_for');

        return is_array($open) ? array_values(array_filter(array_map(fn (mixed $code): ?string => LanguageChoice::normalize($code), $open))) : [];
    }

    /**
     * `GET /api/me/entitlements` (docs/API.md "Entitlements"): the plan, every feature, every limit with its use, the
     * engines, the person's own transcription key, the newest upgrade request and the plans on offer.
     *
     * @return array<string, mixed>
     */
    public function payload(User $user, int $workspaceId): array
    {
        $plan = $this->plan($workspaceId);
        $workspace = Workspace::query()->find($workspaceId);
        $limits = app(PlanLimits::class);
        $features = [];
        // Since 2.0.0-ap the words are in the person's app language (English or Urdu), as the console shows them.
        $language = StorageAlerts::language($user);
        foreach (Features::all() as $key => $feature) {
            $features[$key] = [
                'enabled' => $this->allows($workspaceId, $user->id, $key),
                'name' => Brand::fill(__(Features::ALL[$key]['name'], [], $language)),
                'description' => Brand::fill(__(Features::ALL[$key]['description'], [], $language)),
                'cost' => $feature['cost'],
                'lowest_plan' => $feature['cost'] === Features::FREE ? null : $this->lowestPlan($key)?->key,
            ];
        }
        $limit = fn (string $key): int|float|null => $this->limit($workspaceId, $user->id, $key);
        $meters = $this->meters($user, $workspaceId);

        return [
            'plan' => [
                'key' => $plan->key,
                'name' => $plan->name,
                'badge' => $plan->badgeText(),
                'color' => $plan->colorOrDefault(),
                'expires_at' => $workspace?->plan_expires_at?->toAtomString(),
                'trial_minutes_left' => $this->trialMinutesLeft($workspaceId, $user->id),
                // Since 2.0.0-cw: on the free plan a recording goes on with the person's own key after the month's minutes.
                'own_key_after_minutes' => $this->takesOwnKeyAfterMinutes($workspaceId, $user->id),
                // Since PR-H06: the free trial while it runs (`plan` is then the trial's plan), else null.
                'trial' => ($trialEnd = $this->trialEndsAt($workspaceId)) !== null
                    ? ['ends_at' => $trialEnd->toAtomString(), 'days_left' => Trials::daysLeft($trialEnd), 'after' => $this->paidPlan($workspaceId)->key] : null,
                // Since 2.0.0-ap: the plan approved to start when this one ends, or null.
                'next' => self::nextPayload($workspaceId),
                // Since 2.0.0-bt: where an account whose sign-up went without the trial starts it (StartTrial), else null.
                'trial_offer' => app(Trials::class)->offerFor($user) !== null
                    ? ['url' => StartTrial::getUrl(panel: 'app'), 'days' => Trials::days(), 'plan' => Trials::plan()?->key] : null,
            ],
            'features' => $features,
            'limits' => [
                // The month's minutes, and since v1.7 when they start again (meters()).
                'monthly_minutes' => $meters['monthly_minutes'],
                'devices' => ['limit' => $limit('devices'), 'used' => $limits->devicesUsed($workspaceId, $user->id)],
                'storage_bytes' => ['limit' => $limit('storage_bytes'), 'used' => $limits->storageUsed($workspaceId)],
                'retention_days' => ['limit' => $limit('retention_days')],
                'seats' => ['limit' => $limit('seats'), 'used' => $limits->seatsUsed($workspaceId)],
                'max_file_minutes' => ['limit' => $limit('max_file_minutes')],
                'uploads_per_day' => ['limit' => $limit('uploads_per_day'), 'used' => $limits->uploadsToday($workspaceId, $user->id)],
                'ai_usd_month' => ['limit' => $limit('ai_usd_month'), 'used' => round($limits->aiSpent($workspaceId), 2)],
                // Since 2.0.0-ar (PR-H02): the month's live Live Assist time in seconds, its use and when it starts again.
                'assist_seconds' => $meters['assist_seconds'],
                // Since CA-A10: screen help's looks this month (pictures sent to the Live Assist model), their use and when
                // they start again; `limit: null` for the super admin (no limit).
                'screen_looks' => $meters['screen_looks'],
                // Since 1.9.0-t (Get ready, V23-14): the prep limits, the same as every prep payload's `limits`.
                'prep' => app(PrepLimits::class)->for($workspaceId, $user->id),
                // Since V23-15: the month's Go deeper units (a Best answer counts 2.5) and Get ready builds per person, the
                // trial's own while it runs; `limit: null` for the super admin.
                'go_deeper' => app(AssistPlans::class)->counterMeter($workspaceId, $user->id, 'deeper_units'),
                'get_ready' => app(AssistPlans::class)->counterMeter($workspaceId, $user->id, 'prep_builds'),
            ],
            // Since V23-15: Call Assistant's Go deeper tiers and features on this plan, as the relay token has them;
            // `view_as`: the plan the super admin is testing it as (Settings › Plan), null otherwise.
            'call_assistant' => [
                'tiers' => app(AssistPlans::class)->tiers($workspaceId, $user->id),
                'features' => app(AssistPlans::class)->features($workspaceId, $user->id),
                'trial' => app(AssistPlans::class)->counts($workspaceId, $user->id)['trial'],
                'view_as' => app(AssistPlans::class)->viewAs($user->id),
                // Since 1.10.2 (docs/API_ASSIST.md): what this server's Get ready does beyond 1.9.0-t, whatever the plan;
                // the apps offer a feature only where it is listed.
                'server_features' => AssistPrepWork::SERVER_FEATURES,
            ],
            'engines' => Features::enginesOn($this->engines($workspaceId, $user->id)),
            'transcription_key' => app(TranscriptionKeys::class)->describe($user),
            'upgrade_request' => app(UpgradeRequests::class)->latestPayload($user),
            // Since PR-H06: the student offer and whether this person has it (null while it is off).
            'student_offer' => StudentOffer::payload($user),
            // Since 2.0.0-ap each card says where it is from the plan now: `current`, `higher` or `lower`.
            'plans' => array_map(fn (Plan $p): array => [...self::planCard($p, $language), 'change' => self::change($plan, $p)], $this->offered()),
        ];
    }

    /**
     * The month's meters (PR-H02): the plan's minutes, the live Live Assist time and (since CA-A10) screen help's looks,
     * each with its limit (null = no limit), what is used and when it starts again. GET /api/me/entitlements'
     * `limits.monthly_minutes`, `limits.assist_seconds` and `limits.screen_looks`, and the console's This month under
     * Settings › Plan & billing (UpgradeFlow::meters, its screen help looks from AssistPlans::screenMeter), so both always
     * say the same.
     *
     * @return array{monthly_minutes: array{limit: int|float|null, used: int, resets_at: string}, assist_seconds: array{limit: int|null, used: int, resets_at: string}, screen_looks: array{limit: int|null, used: int, resets_at: string}}
     */
    public function meters(User $user, int $workspaceId): array
    {
        return [
            // Since v1.7: when the month's minutes start again: the end of the month they are counted in (UsagePeriod,
            // the 1st of next month in the console's time zone), the same moment as Live Assist's.
            'monthly_minutes' => ['limit' => $this->limit($workspaceId, $user->id, 'monthly_minutes'), 'used' => (int) round(app(PlanLimits::class)->minutesUsed($workspaceId)),
                'resets_at' => self::minutesResetAt()],
            'assist_seconds' => app(AssistPlans::class)->liveMeter($workspaceId, $user->id),
            'screen_looks' => app(AssistPlans::class)->screenMeter($workspaceId, $user->id),
        ];
    }

    /** The end of the month the minutes are counted in, in the console's time zone (as AssistPlans::resetsAt()). */
    private static function minutesResetAt(): string
    {
        $period = UsagePeriod::current(app(SettingsRepository::class));

        return $period['end']->copy()->setTimezone($period['zone'])->toAtomString();
    }

    /** Since 2.0.0-ap: `higher`, `lower` or `current` for [$plan] against [$current] (Plan::changeBetween()). */
    public static function change(Plan $current, Plan $plan): string
    {
        return Plan::changeBetween($current, $plan);
    }

    /** @return array{key: string, name: string, starts_at: string|null, until: string|null}|null the change waiting to start */
    public static function nextPayload(int $workspaceId): ?array
    {
        $waiting = UpgradeRequests::waitingFor($workspaceId);
        if (! $waiting instanceof UpgradeRequest) {
            return null;
        }

        $key = (string) $waiting->approved_plan;

        return ['key' => $key, 'name' => (string) (Plan::query()->where('key', $key)->value('name') ?? $key),
            'starts_at' => $waiting->starts_at?->toAtomString(), 'until' => $waiting->approved_until?->toAtomString()];
    }

    /** @return array<string, mixed> a plan as the comparison sheet shows it */
    public static function planCard(Plan $plan, string $language = 'en'): array
    {
        $limits = [];
        foreach (array_keys(Features::LIMITS) as $key) {
            $limits[$key] = $plan->limit($key);
        }
        $sentence = Features::sentence($plan->description);

        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'badge' => $plan->badgeText(),
            'color' => $plan->colorOrDefault(),
            'price' => $plan->displayPrice(),
            // Since v1.7: whole rupees by bank transfer (null when free or not set), and as written.
            'price_pkr' => $plan->pricePkr(),
            'price_text' => $plan->priceText(),
            // Since 2.0.0-ap in [$language] when the console has the words (staff's own wording stays as written).
            // The product's name where the description holds Brand::TOKEN (Free's since 2027_01_29).
            'description' => $sentence === null ? null : Brand::fill(__($sentence, [], $language)),
            'features' => array_values(array_filter(Features::paid(), fn (string $f): bool => $plan->allows($f))),
            'limits' => $limits,
        ];
    }
}

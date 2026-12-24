<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Filament\Auth\EditProfile;
use App\Mail\TrialEndedMail;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\Turnstile;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAlerts;
use App\Support\IpNetwork;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The free Pro trial (PR-H06): a new account's own workspace has the trial plan (Pro) for 7 days from sign-up, with
 * no payment details. Once per person: the email address and the Google account a trial was given to are kept as
 * keyed hashes (`trial_claims`), so deleting the account and signing up again starts on Free. Not open to scripts
 * (the pre-launch audit's S0): while the anti-bot check is on, only a sign-up that passed it or came through Google
 * gets the trial, and at most so many trials a day start from one network (Admin › Sign-up, 3 unless set).
 *
 * The workspace keeps its own plan; Entitlements::plan() lays the trial plan over a plan that costs nothing until the
 * trial's end, so the trial stops on the minute. The hourly run (echoledger:end-trials, endDue()) then closes it and
 * tells the person. A plan bought during the trial wins over it at once (it no longer costs nothing).
 */
final class Trials
{
    /** Admin › Sign-up › the trial on or off; when never set, config('echoledger.site.trial.live'). */
    public const SETTING = 'trial.on';

    public const EMAIL = 'email';

    public const GOOGLE = 'google';

    /** Admin › Sign-up › Free trials a day from one network. */
    public const PER_IP_SETTING = 'trial.per_ip_day';

    public const DEFAULT_PER_IP_DAY = 3;

    /** What the trial page's button did (startFromPage). */
    public const PAGE_STARTED = 'started';

    public const PAGE_CHECK_FAILED = 'check_failed';

    public const PAGE_NOT_STARTED = 'not_started';

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditLog $audit, private readonly Turnstile $turnstile) {}

    /** The trials that may start a day from one network (IP address): Admin › Sign-up, 3 unless set. */
    public function perIpDay(): int
    {
        $value = $this->settings->get(self::PER_IP_SETTING, self::DEFAULT_PER_IP_DAY);

        return is_numeric($value) ? max(1, min(1000, (int) $value)) : self::DEFAULT_PER_IP_DAY;
    }

    /** Whether new accounts get the trial now. */
    public function on(): bool
    {
        $set = $this->settings->get(self::SETTING);

        return is_bool($set) ? $set : (bool) config('echoledger.site.trial.live', true);
    }

    public static function days(): int
    {
        return max(1, (int) config('echoledger.site.trial.days', 7));
    }

    /** The plan a trial gives: config's `site.trial.plan` (Pro) while it is on offer, else none. */
    public static function plan(): ?Plan
    {
        $key = (string) config('echoledger.site.trial.plan', 'pro');

        return Plan::query()->where('key', $key)->where('on_offer', true)->whereNull('archived_at')->first();
    }

    /**
     * The address as one person has it: lower case, without its plus part, and for Gmail without its dots (Gmail
     * delivers name.surname+x@gmail.com to namesurname@gmail.com), so one inbox cannot claim many trials.
     */
    public static function normalizeEmail(string $email): string
    {
        $email = Str::lower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = Str::before(substr($email, 0, $at), '+');
        $domain = substr($email, $at + 1);
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    /** The keyed hash kept for [$value] of [$kind]: nobody can read the address back from it. */
    public static function digest(string $kind, string $value): string
    {
        $value = $kind === self::EMAIL ? self::normalizeEmail($value) : trim($value);

        return hash_hmac('sha256', $kind.':'.$value, self::hashKey());
    }

    /**
     * The key of the kept hashes: config `echoledger.hash_key` (ECHOLEDGER_HASH_KEY), apart from the app key so that
     * rotating the app key does not forget who had a trial; the app key only while it is unset.
     */
    public static function hashKey(): string
    {
        $key = config('echoledger.hash_key');

        return is_string($key) && $key !== '' ? $key : (string) config('app.key');
    }

    /** Whether the address or the Google account had a trial before (on any account, deleted ones too). */
    public function claimed(string $email, ?string $googleId = null): bool
    {
        return DB::table('trial_claims')->where(function ($q) use ($email, $googleId): void {
            $q->where(['kind' => self::EMAIL, 'digest' => self::digest(self::EMAIL, $email)]);
            if (filled($googleId)) {
                $q->orWhere(fn ($q) => $q->where(['kind' => self::GOOGLE, 'digest' => self::digest(self::GOOGLE, (string) $googleId)]));
            }
        })->exists();
    }

    /**
     * Starts the trial on [$workspace], the new account's own, when the trial is on, its plan is on offer and neither
     * the address nor the Google account had one. While the anti-bot check is on, only when the sign-up passed it or
     * came through Google ([$checked]); and only while [$ip] has not started today's trials. A sign-up left out keeps
     * its trial unclaimed. Called inside the sign-up's transaction. Returns whether it started.
     */
    public function startFor(User $user, Workspace $workspace, bool $checked = false, ?string $ip = null): bool
    {
        $plan = self::plan();
        if (! $this->on() || ! $plan instanceof Plan || $this->claimed($user->email, $user->google_id)) {
            return false;
        }
        if (! $checked && $this->turnstile->active()) {
            return false;
        }
        // The network's place for today is taken first, in one atomic count, and given back when the trial does not
        // start: two sign-ups at the same moment cannot both pass a check made before either counted.
        $slot = $ip !== null ? self::ipKey($ip) : null;
        if ($slot !== null && RateLimiter::hit($slot, 86400) > $this->perIpDay()) {
            RateLimiter::decrement($slot, 86400);

            return false;
        }
        try {
            // A savepoint: a duplicate (two sign-ups with one address at once) leaves the sign-up's transaction usable.
            DB::transaction(fn () => $this->remember($user));
            $workspace->forceFill(['trial_started_at' => now(), 'trial_ends_at' => now()->addDays(self::days()), 'trial_ended_at' => null])->save();
        } catch (UniqueConstraintViolationException) {
            // Two sign-ups with one address at the same moment: the other one has it.
            self::giveBack($slot);

            return false;
        } catch (Throwable $e) {
            self::giveBack($slot);

            throw $e;
        }
        app(Entitlements::class)->forget();
        $this->audit->record('trial_started', $user->id, $workspace, "{$plan->name} trial for ".self::days().' days');
        app(ActivityFeed::class)->post($user, 'plan_trial', ActivityFeed::line('Your :days-day :plan trial has started', ['days' => self::days(), 'plan' => $plan->name]),
            ActivityFeed::line('Everything in :plan is on until :date. No payment needed.', ['plan' => $plan->name, 'date' => self::day($workspace->trial_ends_at)]), null, 'heroicon-o-sparkles');

        return true;
    }

    /**
     * The person's own workspace when they may still start the trial from the console's trial page (StartTrial), else
     * null: an account made in the last trial-length days whose sign-up went without it (while the anti-bot check is on,
     * the apps cannot show it), whose workspace never had one and pays for nothing, and whose address and Google account
     * never had one. The page runs the check; `plan.trial_offer` in GET /api/me/entitlements sends the apps there.
     */
    public function offerFor(User $user): ?Workspace
    {
        $workspace = $this->ownWorkspace($user);
        if (! $workspace instanceof Workspace || $workspace->trial_started_at !== null || ! $this->on() || ! self::plan() instanceof Plan
            || $user->created_at === null || $user->created_at->lt(now()->subDays(self::days()))
            || ! app(Entitlements::class)->paidPlan($workspace->id)->costsNothing() || $this->claimed($user->email, $user->google_id)) {
            return null;
        }

        return $workspace;
    }

    /** The first workspace the person owns: the one their own trial is for. */
    public function ownWorkspace(User $user): ?Workspace
    {
        $workspaceId = DB::table('workspace_user')->where('user_id', $user->id)->where('role', 'owner')->orderBy('workspace_id')->value('workspace_id');

        return $workspaceId !== null ? Workspace::query()->find($workspaceId) : null;
    }

    /**
     * The trial page's button: the check's [$answer] must pass (while the check is on), then the trial starts as at
     * sign-up, with the network's daily count. One of the PAGE_ constants.
     */
    public function startFromPage(User $user, ?string $answer, ?string $ip): string
    {
        $workspace = $this->offerFor($user);
        if ($workspace === null) {
            return self::PAGE_NOT_STARTED;
        }
        if (! $this->turnstile->verify($answer, $ip)) {
            return self::PAGE_CHECK_FAILED;
        }

        return DB::transaction(fn (): bool => $this->startFor($user, $workspace, checked: true, ip: $ip)) ? self::PAGE_STARTED : self::PAGE_NOT_STARTED;
    }

    /** The day's count of trials started from [$ip]'s network (IpNetwork: an IPv6 address by its /64), under a hash of it. */
    private static function ipKey(string $ip): string
    {
        return 'trials-per-ip:'.hash('sha256', IpNetwork::of($ip));
    }

    /** A place taken for a trial that did not start. */
    private static function giveBack(?string $slot): void
    {
        if ($slot !== null) {
            RateLimiter::decrement($slot, 86400);
        }
    }

    /** Keeps the account's address and Google account as having had a trial (also when a Google account is linked). */
    public function remember(User $user): void
    {
        $rows = [['kind' => self::EMAIL, 'digest' => self::digest(self::EMAIL, $user->email), 'user_id' => $user->id, 'created_at' => now()]];
        if (filled($user->google_id)) {
            $rows[] = ['kind' => self::GOOGLE, 'digest' => self::digest(self::GOOGLE, (string) $user->google_id), 'user_id' => $user->id, 'created_at' => now()];
        }
        DB::table('trial_claims')->insert($rows);
    }

    /** A Google account linked to an account that had a trial counts as having had one too. */
    public function linkGoogle(User $user): void
    {
        if (blank($user->google_id) || ! DB::table('trial_claims')->where('user_id', $user->id)->exists()) {
            return;
        }
        DB::table('trial_claims')->insertOrIgnore(['kind' => self::GOOGLE, 'digest' => self::digest(self::GOOGLE, (string) $user->google_id), 'user_id' => $user->id, 'created_at' => now()]);
    }

    /** When [$workspace]'s trial ends, while it runs; else null. */
    public static function endsAt(?Workspace $workspace): ?Carbon
    {
        if ($workspace === null || $workspace->trial_ends_at === null || $workspace->trial_ended_at !== null) {
            return null;
        }

        return $workspace->trial_ends_at->isFuture() ? $workspace->trial_ends_at : null;
    }

    /** The trial's days left as people count them: 7 right after sign-up, 1 on its last day. */
    public static function daysLeft(Carbon $end): int
    {
        return max(1, (int) ceil(now()->diffInSeconds($end, true) / 86400));
    }

    /**
     * Whether [$workspace] is on its trial now: it runs and the plan the workspace pays for costs nothing (a plan
     * bought during the trial wins).
     */
    public static function covers(?Workspace $workspace, Plan $paid): bool
    {
        return self::endsAt($workspace) !== null && $paid->costsNothing();
    }

    /**
     * The hourly run: every trial past its end is closed and its person told (the activity bell and an email). A
     * workspace whose plan was bought meanwhile is closed without a word.
     */
    public function endDue(): int
    {
        $ended = 0;
        Workspace::query()->whereNotNull('trial_ends_at')->whereNull('trial_ended_at')->where('trial_ends_at', '<=', now())->orderBy('id')
            ->each(function (Workspace $workspace) use (&$ended): void {
                $closed = DB::transaction(function () use ($workspace): bool {
                    $locked = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first();
                    if (! $locked instanceof Workspace || $locked->trial_ended_at !== null || $locked->trial_ends_at === null || $locked->trial_ends_at->isFuture()) {
                        return false;
                    }
                    $locked->forceFill(['trial_ended_at' => now()])->save();

                    return true;
                });
                if (! $closed) {
                    return;
                }
                $ended++;
                app(Entitlements::class)->forget();
                $owner = User::query()->find(Entitlements::ownerOf($workspace->id));
                $plan = app(Entitlements::class)->plan($workspace->id);
                $this->audit->record('trial_ended', $owner?->id, $workspace, "Trial ended: on {$plan->name}");
                if (! $owner instanceof User || ! $plan->costsNothing()) {
                    return;
                }
                $trialPlan = (string) (self::plan()->name ?? 'Pro');
                app(ActivityFeed::class)->post($owner, 'plan_trial', ActivityFeed::line('Your :plan trial has ended', ['plan' => $trialPlan]),
                    self::endedLine($plan, $trialPlan), null, 'heroicon-o-sparkles');
                // A plan email, like an upgrade decided: it always comes (Notifications › Plan & payments).
                Mail::to($owner->email)->queue((new TrialEndedMail($trialPlan, $plan->name, EditProfile::settingsUrl('plan'), self::keptDays($plan)))->locale(StorageAlerts::language($owner)));
            });

        return $ended;
    }

    /**
     * What the person reads when the trial ends: the plan they are on, how long it keeps recordings (as Pricing's
     * questions say it: older ones move to Trash after a warning), and how to get the trial's plan back.
     *
     * @return array{key: string, params: array<string, mixed>}
     */
    public static function endedLine(Plan $plan, string $trialPlan): array
    {
        $days = self::keptDays($plan);

        return $days !== null
            ? ActivityFeed::line('You are on :plan now. Recordings older than :days days move to Trash; we email you 3 days before, and anything you keep forever stays. Upgrade any time to get :trial back.', ['plan' => $plan->name, 'days' => $days, 'trial' => $trialPlan])
            : ActivityFeed::line('You are on :plan now. Your recordings stay. Upgrade any time to get :trial back.', ['plan' => $plan->name, 'trial' => $trialPlan]);
    }

    /** The days [$plan] keeps recordings, or null when it keeps them for good. */
    public static function keptDays(Plan $plan): ?int
    {
        $days = $plan->limit('retention_days');

        return $days === null ? null : (int) $days;
    }

    /** A date as the console writes one ("Dec 24"). */
    public static function day(?Carbon $at): string
    {
        return $at === null ? '' : $at->copy()->setTimezone(app(SettingsRepository::class)->displayTimezone())->translatedFormat('M j');
    }
}

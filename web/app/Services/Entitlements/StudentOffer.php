<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Exceptions\ApiError;
use App\Mail\StudentEmailMail;
use App\Models\Plan;
use App\Models\User;
use App\Services\Accounts\EmailGate;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAlerts;
use App\Support\Api\AccountRules;
use App\Support\ServerNames;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The student offer (PR-H06): 30% off Pro for a person who confirmed a university email address. They add the address
 * in Settings › Plan & billing; we send a link there, and opening it confirms the address. From then on every price of
 * Pro they see (Settings, Upgrade, the request, Pricing) is the student price, and a request for Pro is priced with it
 * (UpgradeRequests::create()), for months() after the confirmation. One university address counts for one account.
 *
 * A university address is one in a known academic zone (.edu, .edu.pk, .ac.uk, .ac.jp …, config
 * `site.student_offer.academic_suffixes`) or at one of the domains staff add on Admin › Sign-up. Addresses are kept
 * in one form (normalize()), and one address belongs to one account at a time (a unique index). The payment provider is not live yet:
 * checkout() is what card checkout will apply (Paddle's discount id from config), while bank transfers already pay the
 * student price.
 */
final class StudentOffer
{
    /** Admin › Sign-up › More university domains. */
    public const DOMAINS_SETTING = 'student.domains';

    /** Hours a link works. */
    public const LINK_HOURS = 24;

    /** Links one person may ask for in an hour. */
    public const SENDS_PER_HOUR = 3;

    /** Links one university address may get in a day, from every account together. */
    public const SENDS_PER_ADDRESS_PER_DAY = 3;

    public const OFFER = 'student';

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditLog $audit) {}

    public static function on(): bool
    {
        return (bool) config('echoledger.site.student_offer.live', true) && self::plan() instanceof Plan;
    }

    public static function percent(): int
    {
        return max(1, min(99, (int) config('echoledger.site.student_offer.percent', 30)));
    }

    public static function months(): int
    {
        return max(1, (int) config('echoledger.site.student_offer.months', 12));
    }

    /** The plan the offer is for (Pro) while it is on offer. */
    public static function plan(): ?Plan
    {
        return Plan::query()->where('key', (string) config('echoledger.site.student_offer.plan', 'pro'))->where('on_offer', true)->whereNull('archived_at')->first();
    }

    /** @return list<string> the university domains staff added (Admin › Sign-up) */
    public function extraDomains(): array
    {
        return EmailGate::cleanDomains((array) ($this->settings->get(self::DOMAINS_SETTING) ?? []));
    }

    /** @return list<string> the academic zones of config `site.student_offer.academic_suffixes` */
    public static function academicSuffixes(): array
    {
        return array_values(array_filter(array_map(fn (mixed $z): string => Str::lower(trim((string) $z, ' .')), (array) config('echoledger.site.student_offer.academic_suffixes', ['edu']))));
    }

    /**
     * The address as one person has it, kept and compared in this form: lower case, without its plus part
     * (Trials::normalizeEmail()), so name+x@uni.edu and Name@UNI.edu are one address.
     */
    public static function normalize(string $email): string
    {
        return Trials::normalizeEmail($email);
    }

    /**
     * Whether [$email] is a university address: a name, then one of the academic zones (.edu, .edu.pk, .ac.uk …),
     * or one of the domains staff added (or below one).
     */
    public function isUniversityEmail(string $email): bool
    {
        $email = self::normalize($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $domain = Str::afterLast($email, '@');
        foreach (self::academicSuffixes() as $zone) {
            if (str_ends_with($domain, '.'.$zone)) {
                return true;
            }
        }
        foreach ($this->extraDomains() as $extra) {
            if ($domain === $extra || str_ends_with($domain, '.'.$extra)) {
                return true;
            }
        }

        return false;
    }

    /** `none`, `pending` (a link waits), `active` or `expired` (confirmed longer ago than months()). */
    public static function status(User $user): string
    {
        return match (true) {
            // A link that still works comes first (a new address asked for while an offer runs); an older one is none.
            filled($user->student_pending_email) && $user->student_sent_at !== null && $user->student_sent_at->gt(now()->subHours(self::LINK_HOURS)) => 'pending',
            self::active($user) => 'active',
            $user->student_verified_at !== null && filled($user->student_email) => 'expired',
            default => 'none',
        };
    }

    /** Whether [$user] has a confirmed university address within its months (also while a new link waits). */
    public static function active(User $user): bool
    {
        return $user->student_verified_at !== null && filled($user->student_email) && self::until($user)?->isFuture() === true;
    }

    /** Until when the confirmed address gives the offer. */
    public static function until(User $user): ?Carbon
    {
        return $user->student_verified_at?->copy()->addMonths(self::months());
    }

    /** The percent off [$plan] for [$user]: the offer's on its plan while confirmed, else 0. */
    public static function percentFor(?User $user, Plan $plan): int
    {
        if (! $user instanceof User || ! self::on() || ! self::active($user)) {
            return 0;
        }

        return $plan->key === self::plan()?->key ? self::percent() : 0;
    }

    /** The student price of an amount, to the cent (Rs 2,999 → 2,099.30, shown as Rs 2,099; $12 → $8.40). */
    public static function discount(float $amount): float
    {
        return round($amount * (100 - self::percent()) / 100, 2);
    }

    /**
     * What card checkout applies for [$user] buying [$plan]: the percent off and the discount Paddle knows it by
     * (config `site.student_offer.paddle_discount_id`), or null without the offer. The Paddle integration passes
     * `paddle_discount_id` as the checkout's discount, and its webhook checks percentFor() again before it applies.
     *
     * @return array{offer: string, percent: int, paddle_discount_id: string|null}|null
     */
    public static function checkout(User $user, Plan $plan): ?array
    {
        $percent = self::percentFor($user, $plan);
        $paddle = config('echoledger.site.student_offer.paddle_discount_id');

        return $percent > 0 ? ['offer' => self::OFFER, 'percent' => $percent, 'paddle_discount_id' => is_string($paddle) && $paddle !== '' ? $paddle : null] : null;
    }

    /**
     * Sends the confirmation link to [$email] for [$user]: `422 not_university_email`, `422 student_email_in_use` when
     * another account confirmed it, `429 rate_limited` past SENDS_PER_HOUR (the person) or SENDS_PER_ADDRESS_PER_DAY
     * (the address). The email names the account that asked (masked); its link works only for that account, signed in. The address waits until its link is opened.
     */
    public function send(User $user, string $email): void
    {
        // The link goes where the person typed; the address is kept and compared in its one form.
        $typed = Str::lower(trim($email));
        $email = self::normalize($email);
        if (! $this->isUniversityEmail($email)) {
            throw new ApiError(422, 'not_university_email', 'Use your university email, for example name@university.edu.pk.');
        }
        // Only a confirmed address is taken: a link waiting on another account holds nothing (whoever opens theirs first
        // gets it, confirm() and the unique index), so nobody can block a student by asking first.
        if (self::takenBy($email, $user)) {
            throw new ApiError(422, 'student_email_in_use', 'This university email is used by another account.');
        }
        // Per person (3 an hour) and per address (3 a day, whichever accounts ask), so nobody floods an inbox.
        $limits = [['student-offer-send:'.$user->id, self::SENDS_PER_HOUR, 3600], ['student-offer-to:'.hash('sha256', $email), self::SENDS_PER_ADDRESS_PER_DAY, 86400]];
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ApiError(429, 'rate_limited', 'Too many tries. Please try again later.');
            }
        }
        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
        $user->forceFill(['student_pending_email' => $email, 'student_sent_at' => now()])->save();
        $language = StorageAlerts::language($user);
        Mail::to($typed)->queue((new StudentEmailMail(self::link($user), self::LINK_HOURS, self::percent(), (string) self::plan()?->name, self::months(), AccountRules::maskEmail($user->email)))->locale($language));
        $this->audit->record('student_email_sent', $user->id, $user, 'Student email link sent to '.AccountRules::maskEmail($email));
    }

    /** The signed link for [$user]'s waiting address: it names the address by a keyed hash, so a later address voids it. */
    public static function link(User $user): string
    {
        return ServerNames::onMain(fn (): string => URL::temporarySignedRoute('student.confirm', now()->addHours(self::LINK_HOURS), [
            'user' => $user->id, 'address' => self::digest((string) $user->student_pending_email), 'lang' => StorageAlerts::language($user),
        ]));
    }

    public static function digest(string $email): string
    {
        return hash_hmac('sha256', 'student:'.self::normalize($email), Trials::hashKey());
    }

    /** Whether the link for [$address] (its digest) still matches [$user]'s waiting address. */
    public static function waitsFor(User $user, string $address): bool
    {
        return filled($user->student_pending_email) && hash_equals(self::digest((string) $user->student_pending_email), $address);
    }

    /**
     * Confirms [$user]'s waiting address from its link: `confirmed`, `gone` (another address was asked for since, or it
     * was confirmed already) or `in_use` (another account confirmed it meanwhile).
     */
    public function confirm(User $user, string $address): string
    {
        $result = DB::transaction(function () use ($user, $address): string {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $locked instanceof User || ! self::waitsFor($locked, $address)) {
                return 'gone';
            }
            $email = self::normalize((string) $locked->student_pending_email);
            if (self::takenBy($email, $locked)) {
                return 'in_use';
            }
            // An account whose offer ended no longer holds the address (one account per address: a unique index).
            User::query()->whereKeyNot($locked->id)->where('student_email', $email)
                ->where(fn ($q) => $q->whereNull('student_verified_at')->orWhere('student_verified_at', '<=', now()->subMonths(self::months())))
                ->update(['student_email' => null, 'student_verified_at' => null]);
            try {
                // A savepoint: another account confirming the address at the same moment wins the index, this one is in use.
                DB::transaction(fn () => $locked->forceFill(['student_email' => $email, 'student_verified_at' => now(), 'student_pending_email' => null, 'student_sent_at' => null])->save());
            } catch (UniqueConstraintViolationException) {
                return 'in_use';
            }

            return 'confirmed';
        });
        if ($result === 'confirmed') {
            $this->audit->record('student_verified', $user->id, $user, 'Student email confirmed: '.self::percent().'% off '.(self::plan()->name ?? 'Pro'));
        }

        return $result;
    }

    /** The person stops the offer (or cancels the waiting link). */
    public function remove(User $user): void
    {
        $user->forceFill(['student_email' => null, 'student_verified_at' => null, 'student_pending_email' => null, 'student_sent_at' => null])->save();
        $this->audit->record('student_removed', $user->id, $user, 'Student offer removed');
    }

    /** Whether an account other than [$user] has [$email] confirmed for the offer now. */
    private static function takenBy(string $email, User $user): bool
    {
        return User::query()->whereKeyNot($user->id)->where('student_email', self::normalize($email))
            ->where('student_verified_at', '>', now()->subMonths(self::months()))->exists();
    }

    /**
     * For `GET /api/me/entitlements`: the offer, whether this person has it, and until when.
     *
     * @return array{status: string, active: bool, percent: int, plan: string|null, email: string|null, until: string|null}|null
     */
    public static function payload(User $user): ?array
    {
        if (! self::on()) {
            return null;
        }
        $status = self::status($user);
        $email = match ($status) {
            'active', 'expired' => $user->student_email,
            'pending' => $user->student_pending_email,
            default => null,
        };

        // `active`: the student price applies now, also while a new link waits (`status` is then `pending`).
        return ['status' => $status, 'active' => self::active($user), 'percent' => self::percent(), 'plan' => self::plan()?->key,
            'email' => $email !== null ? AccountRules::maskEmail($email) : null, 'until' => self::active($user) ? self::until($user)?->toAtomString() : null];
    }
}

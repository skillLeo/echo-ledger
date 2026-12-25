<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Models\User;
use App\Services\Accounts\EmailChange;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use App\Support\EmailAddress;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Accounts that came back with a backup and are not as their owner left them, where the list of deletions cannot say how
 * they were: with an email address that was changed since, which may be someone else's by now, or with a two-step sign-in
 * that was turned on or changed since. Such an account stays closed, as a suspended one is (no sign-in anywhere, for staff
 * too), and no email goes to the old address, until whoever runs the server knows whose it is and says so with
 * `echoledger:confirm-account`. The admin panel's "Restore" does not open it.
 *
 * Which ones these are is kept with the settings, which every request and every queued email has loaded: while there are
 * none, asking costs nothing.
 */
final class RestoredAccounts
{
    public const EMAIL = 'email';

    public const TWO_STEP = 'two_step';

    /** The setting: account number => what was changed and when, and since when and why staff keep it suspended besides. */
    public const SETTING = 'accounts.restored_closed';

    private const CHANGED = [self::EMAIL => 'email address', self::TWO_STEP => 'two-step sign-in'];

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditLog $audit) {}

    /** Called once at boot. */
    public static function listen(): void
    {
        Event::listen(MessageSending::class, static fn (MessageSending $event): ?bool => app(self::class)->isToOldAddress($event->message) ? false : null);
        Event::listen('eloquent.deleted: '.User::class, static fn (User $user) => app(self::class)->forget($user));
    }

    /** @return array<int, array{changed: array<string, int>, staff: array{at: int, reason: string|null}|null}> */
    public function all(): array
    {
        $all = $this->settings->get(self::SETTING);

        return is_array($all) ? $all : [];
    }

    /** Whether [$user] stays closed until it is confirmed; with [$for]: because of that change. */
    public function isClosed(User $user, ?string $for = null): bool
    {
        $one = $user->suspended_at === null ? null : ($this->all()[$user->id] ?? null);

        return $one !== null && ($for === null || isset($one['changed'][$for]));
    }

    /** Closes [$user]: what [$for] names was changed at [$at], and the copy has it as it was before. */
    public function close(User $user, string $for, int $at): void
    {
        $one = $this->isClosed($user) ? $this->all()[$user->id]
            : ['changed' => [], 'staff' => $user->suspended_at === null ? null : ['at' => $user->suspended_at->getTimestamp(), 'reason' => $user->suspended_reason]];
        $one['changed'][$for] = $at;
        $this->keep($user, $one);
    }

    /** Since when staff keep [$user] suspended, whether or not it is closed here too. */
    public function suspendedSince(User $user): ?Carbon
    {
        if (! $this->isClosed($user)) {
            return $user->suspended_at;
        }
        $at = $this->all()[$user->id]['staff']['at'] ?? null;

        return $at === null ? null : Carbon::createFromTimestamp($at);
    }

    /** Staff suspend [$user], or lift that ([$at] null). An account that is closed here stays closed until it is confirmed. */
    public function suspend(User $user, ?Carbon $at, ?string $reason = null): void
    {
        if ($this->isClosed($user)) {
            $this->keep($user, ['changed' => $this->all()[$user->id]['changed'], 'staff' => $at === null ? null : ['at' => $at->getTimestamp(), 'reason' => $reason]]);
        } else {
            $user->forceFill(['suspended_at' => $at, 'suspended_reason' => $at === null ? null : $reason])->save();
        }
    }

    /** What was changed and when, in words: "email address changed 2026-12-25 03:10 UTC". */
    public function why(User $user): string
    {
        $changed = $this->all()[$user->id]['changed'] ?? [];

        return implode(', ', array_map(static fn (string $what, int $at): string => (self::CHANGED[$what] ?? $what).' changed '.gmdate('Y-m-d H:i', $at).' UTC', array_keys($changed), $changed));
    }

    /** What staff are told about it, and who want to open it. */
    public static function notice(User $user): string
    {
        return 'Came back from a backup with an old email address or an old two-step sign-in. It stays closed until it is known whose it is. Then, on the server: php artisan echoledger:confirm-account '.$user->id;
    }

    /** Why [$user] cannot be opened with [$email], the address its owner has now; null when it can. */
    public function cannotConfirm(User $user, ?string $email): ?string
    {
        if (! $this->isClosed($user)) {
            return 'This account does not wait to be confirmed.';
        }
        if (! $this->isClosed($user, self::EMAIL)) {
            return $email === null ? null : 'Its email address was not changed after the backup: leave --email out.';
        }
        if ($email === null) {
            return 'Its email address was changed after the backup, so the one it has here is an old one. Say which one its owner has now, with --email.';
        }
        $email = EmailAddress::normalize($email);
        if (Validator::make(['email' => $email], ['email' => ['required', 'string', 'email', 'max:255']])->fails()) {
            return 'That is not an email address.';
        }
        $other = User::query()->whereKeyNot($user->id)->whereIn('email', EmailAddress::spellings($email))->value('id');
        if ($other !== null) {
            return "Account number {$other} has that address. If the owner made it after the restore, it has to be deleted first; or give another address of the owner's, who can change it later.";
        }

        return EmailChange::isReserved($email, $user->id) ? 'That address is kept for another account, whose owner can still take it back. Give another address of the owner\'s, who can change it later.' : null;
    }

    /**
     * Opens [$user] again, with the address its owner has now when that had changed. Nobody can sign in with what the copy
     * knew: the password ends, and the owner gets a link at that address to choose a new one; a two-step sign-in that was
     * changed since is off, and the owner sets it up again. Returns false when staff keep the account suspended.
     */
    public function confirm(User $user, ?string $email): bool
    {
        $one = $this->all()[$user->id];
        $staff = $one['staff'];
        DB::transaction(function () use ($user, $email, $one, $staff): void {
            $user->forceFill([
                ...($email === null ? [] : ['email' => EmailAddress::normalize($email)]),
                ...(isset($one['changed'][self::TWO_STEP]) ? ['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null] : []),
                'password' => Str::password(64), 'remember_token' => null,
                'suspended_at' => $staff === null ? null : Carbon::createFromTimestamp($staff['at']), 'suspended_reason' => $staff['reason'] ?? null,
            ])->save();
            // The model takes a new password for one the owner knows; this one nobody knows.
            $user->forceFill(['has_password' => false])->saveQuietly();
            $this->forget($user);
            $this->audit->record($staff === null ? 'account_unsuspended' : 'account_suspended', null, $user,
                "Account number {$user->id} confirmed after a restored backup".($staff === null ? '' : '; it stays suspended, as staff had decided'));
        });
        $broker = Password::broker();
        if ($staff === null && $broker instanceof PasswordBroker) {
            $user->sendPasswordResetNotification($broker->createToken($user));
        }

        return $staff === null;
    }

    private function forget(User $user): void
    {
        $all = $this->all();
        if (isset($all[$user->id])) {
            unset($all[$user->id]);
            $this->settings->set(self::SETTING, $all);
        }
    }

    /** @param  array{changed: array<string, int>, staff: array{at: int, reason: string|null}|null}  $one */
    private function keep(User $user, array $one): void
    {
        DB::transaction(function () use ($user, $one): void {
            $this->settings->set(self::SETTING, [$user->id => $one] + $this->all());
            $staff = $one['staff'] === null ? '' : 'Suspended by staff'.(blank($one['staff']['reason']) ? '. ' : ' ('.$one['staff']['reason'].'). ');
            $user->forceFill(['suspended_at' => $user->suspended_at ?? now(), 'suspended_reason' => Str::limit($staff.self::notice($user), 500, '')])->save();
        });
    }

    /** Whether [$message] goes to the old address of an account that is closed for it. */
    private function isToOldAddress(Email $message): bool
    {
        $changed = array_keys(array_filter($this->all(), static fn (array $one): bool => isset($one['changed'][self::EMAIL])));
        if ($changed === []) {
            return false;
        }
        $to = array_map(static fn (Address $address): string => $address->getAddress(), [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()]);

        return User::query()->whereKey($changed)->whereNotNull('suspended_at')->pluck('email')
            ->contains(static fn (string $old): bool => array_filter($to, static fn (string $address): bool => User::sameAddress($old, $address)) !== []);
    }
}

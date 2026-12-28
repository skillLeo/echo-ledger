<?php

declare(strict_types=1);

namespace App\Models;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Services\Accounts\EmailChange;
use App\Services\ActivityFeed;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAlerts;
use App\Support\EmailAddress;
use App\Support\ServerNames;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A console account. Its email is confirmed (`email_verified_at`) once its owner opened the link the console sent to
 * it; people-only share links (v1.5) open only for a confirmed email, and a changed email must be confirmed again.
 * Since v1.5 Claude and ChatGPT read its recordings with Passport tokens (the connector, routes/ai.php); Passport's
 * deprecated `clients()` is this model's projects, as before.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $timezone the IANA zone the person reads times in (their browser's, or chosen in Profile); null: the site's
 * @property Carbon|null $retry_requested_at the person's latest Retry all (since 2.0.0-r, BE-03)
 * @property bool $is_super_admin
 * @property int $views_version moves with every change of the person's saved Library views (contract 2.0.0-p)
 * @property int|null $current_workspace_id
 * @property string|null $google_id the linked Google account (its stable `sub`), since v1.5
 * @property Carbon|null $deletion_requested_at
 * @property Carbon|null $deletes_at when the account is erased (7 days after it asked); null = not being deleted
 * @property Carbon|null $consent_seen_at when the recording-consent notice was shown after sign-up
 * @property bool $notify_transcript_ready an email when a transcript of theirs is ready (off by default)
 * @property array<string, bool>|null $email_preferences Profile → Emails per category (since v1.5, Phase 1C; App\Services\Accounts\EmailPreferences)
 * @property array<string, mixed>|null $assist_settings Live Assist's defaults per meeting type (since v1.9 L8, AssistDefaults)
 * @property array<string, mixed>|null $console_preferences the console's Library group and sort per view (since v1.5, Phase 1C)
 * @property bool $has_password whether its owner chose a password (since v1.6: an account made with a code or Google has none)
 * @property int|null $retention_days Settings › Storage › Keep recordings for (STO-A): 1-3650 days, 0 = Never delete; null = never chose
 * @property string|null $retention_scope Settings › Storage › What to delete (STO-A): audio | all; null = audio
 * @property array<string, mixed>|null $call_settings After each call, When to ask, short calls, the rules' version (since 2.0.0-w)
 * @property string|null $sidebar the person's own sidebar, JSON text read by SidebarLayout (since 2.0.0-cg)
 * @property int $sidebar_version one higher with every change to it (since 2.0.0-cg)
 * @property Carbon|null $sidebar_updated_at
 * @property array{features?: array<string, bool>, limits?: array<string, int|float|null>}|null $entitlement_overrides the super admin's own settings for this person (since v1.6)
 * @property string|null $transcription_key the person's own Groq key, encrypted (since v1.6; never sent back)
 * @property string|null $transcription_key_provider
 * @property string|null $transcription_key_last4
 * @property Carbon|null $transcription_key_checked_at
 * @property Carbon|null $suspended_at since v1.6: the super admin's suspend switch (signs in nowhere, devices refused)
 * @property string|null $suspended_reason
 * @property Carbon|null $terms_accepted_at when the Terms and the Privacy Policy were accepted at sign-up (since v1.6)
 * @property Carbon|null $adult_confirmed_at when "I am 18 or older" was ticked at sign-up; null for an account from before the tick, or from an app too old to ask
 * @property bool $ui_classic the person's "Switch back to classic" (since 2.0.0-a: every ui_v2.* interface flag off)
 * @property string|null $ui_design since 2.0.0-g: classic | v2 | null (never chose); ui_classic is kept equal to "classic"
 * @property int|null $staff_role_id since v1.6 (P2.5): the person's staff role on the admin panel; null = not staff (the super admin needs none)
 * @property string|null $email_restore_address the reserved address of the open window (users.email's collation)
 * @property Carbon|null $email_restore_until until when it is reserved
 * @property Carbon|null $recovery_codes_generated_at since 2.0.0-l: when the two-step recovery codes were last made (any path)
 * @property array<string, mixed>|null $email_restore since 2.0.0-l: the open "Put my address back" window (EmailChange), encrypted
 * @property int|null $avatar_version since 2.0.0-l: the profile picture's version (App\Services\Accounts\Avatars); null = initials
 * @property string|null $spoken_to_as how Arabic and Urdu speak of the person: her or him; null = not said (App\Services\Madad\SpeakTo)
 * @property int|null $avatar_color since 2.0.0-r §6 (BE-06): the initials' colour the person chose, 0 to 7; null = their id's (avatarColor())
 * @property int $used_bytes what the person's recordings, screens, files and Trash take (STO-B, App\Services\Storage\StorageMeter)
 * @property Carbon|null $storage_counted_at when used_bytes was last counted
 * @property string|null $alert_level notice | warning | urgent | full; null below the first storage level (STO-B)
 * @property array<string, mixed>|null $alert_sent_at what was sent about the storage level, per level and channel (App\Services\Storage\StorageAlerts)
 * @property Carbon|null $support_access_until since v1.6 (P2.2): until then the person lets support open their recordings (Profile → Support access)
 * @property string|null $student_email since PR-H06: the university address confirmed for the student offer (App\Services\Entitlements\StudentOffer)
 * @property string|null $student_pending_email the university address whose link we sent and wait for
 * @property Carbon|null $student_sent_at when that link was sent (it works for StudentOffer::LINK_HOURS)
 * @property Carbon|null $student_verified_at when the university address was confirmed (the offer lasts StudentOffer::months() from then)
 * @property Carbon|null $default_labels_at since 2.0.0-ce: when the default labels were settled for the account (given, or left out as it had labels); null = not yet
 * @property Carbon|null $created_at
 * @property-read Workspace|null $currentWorkspace
 * @property-read StaffRole|null $staffRole
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'transcription_key', 'entitlement_overrides', 'email_restore', 'email_restore_address', 'student_email', 'student_pending_email'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasLocalePreference, MustVerifyEmail, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected static function booted(): void
    {
        // What was confirmed is the old address (the profile page changes it at once).
        // Since the security review of 2.0.0-l: an address reserved for another account's restore window is nobody's,
        // however it would be given (sign-up, a member added, staff, the console's change).
        static::saving(function (User $user): void {
            if (($user->isDirty('email') || ! $user->exists) && EmailChange::isReserved((string) $user->email, $user->exists ? $user->id : null)) {
                throw ValidationException::withMessages(['email' => __('That address is not available. Use another one.')]);
            }
        });
        static::updating(function (User $user): void {
            if ($user->isDirty('email') && ! $user->isDirty('email_verified_at')) {
                $user->email_verified_at = null;
            }
            // Since 2.0.0-l: when the recovery codes were last made, whichever path made them (the console's Filament
            // actions, the apps, staff); EmailChange::twoStepIsOld() reads it.
            if ($user->isDirty('app_authentication_recovery_codes') && ! $user->isDirty('recovery_codes_generated_at')) {
                $user->recovery_codes_generated_at = $user->app_authentication_recovery_codes === null ? null : now();
            }
            // Since v1.6: a password set later (the reset link, the profile) is one the owner knows.
            if ($user->isDirty('password') && ! $user->isDirty('has_password')) {
                $user->has_password = true;
            }
        });
        // Since W-INC-1125: the server's problems are for super admins only; a person who is not one any more loses them.
        static::updated(function (User $user): void {
            if ($user->wasChanged('is_super_admin') && ! $user->is_super_admin) {
                ActivityFeed::forgetServerProblemsOfOthers($user);
            }
        });
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // The app (/app): super admins (the server operator) and members of a workspace; content is always that of the
        // current workspace. The admin panel (/admin, since v1.6): platform staff only. `is_super_admin` and
        // `current_workspace_id` are never mass-assignable.
        return match ($panel->getId()) {
            'app' => $this->is_super_admin || $this->workspaces()->exists(),
            'admin' => StaffAccess::isStaff($this),
            default => false,
        };
    }

    /** In the 7-day deletion grace (v1.5): signing in only offers "Keep my account". */
    public function isBeingDeleted(): bool
    {
        return $this->deletes_at !== null;
    }

    /** Suspended by the super admin (since v1.6): no sign-in anywhere, every API call of its devices refused. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function hasTwoFactor(): bool
    {
        return filled($this->app_authentication_secret);
    }

    /**
     * The language of this person's emails: the one they chose for the apps and the console (Urdu or English),
     * English when none is chosen or it is one the server has no words for. Laravel's mailer reads it for a mail sent
     * to the User; the sends to an address pass it themselves.
     */
    public function preferredLocale(): string
    {
        return StorageAlerts::language($this);
    }

    /** The console's confirmation link, as a queued email of our own (Mail::fake() sees it in tests). */
    public function sendEmailVerificationNotification(): void
    {
        Mail::to($this->email)->locale($this->preferredLocale())->queue(new VerifyEmailMail(ServerNames::onMain(fn (): string => Filament::getPanel('app')->getVerifyEmailUrl($this))));
    }

    /**
     * The account whose stored address is exactly [$email] (letters A to Z in either case count as the same; nothing else
     * does), or null. The database's own comparison may take other spellings for an address, so it never decides alone.
     * Every spelling an address may have been saved under is looked up (EmailAddress::spellings()).
     */
    public static function byEmail(string $email): ?self
    {
        return self::query()->whereIn('email', EmailAddress::spellings($email))->get()
            ->first(fn (self $user): bool => self::sameAddress($user->email, $email));
    }

    /**
     * Whether the database matches [$email], in the ASCII spelling an account would be saved under, only to accounts
     * whose stored address is spelled otherwise.
     */
    public static function lookAlikeTaken(string $email): bool
    {
        $found = self::query()->where('email', EmailAddress::normalize($email))->get();

        return $found->isNotEmpty() && ! $found->contains(fn (self $user): bool => self::sameAddress($user->email, $email));
    }

    /**
     * The same address: equal once spaces around them go, the domain is in ASCII and A to Z are lower case (strtolower
     * folds ASCII only).
     */
    public static function sameAddress(string $stored, string $typed): bool
    {
        return strtolower(EmailAddress::asciiDomain(trim($stored))) === strtolower(EmailAddress::asciiDomain(trim($typed)));
    }

    /**
     * Saved with its domain in ASCII (EmailAddress), whoever saves it.
     *
     * @return Attribute<?string, ?string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null ? null : EmailAddress::asciiDomain($value));
    }

    /** @param  string  $token */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        Mail::to($this->email)->locale($this->preferredLocale())->queue(new ResetPasswordMail(ServerNames::onMain(fn (): string => Filament::getPanel('app')->getResetPasswordUrl($token, $this))));
    }

    /** @return BelongsToMany<Workspace, $this> */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')->withPivot('role')->withTimestamps();
    }

    /** @return BelongsTo<Workspace, $this> */
    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /** @return BelongsTo<StaffRole, $this> */
    public function staffRole(): BelongsTo
    {
        return $this->belongsTo(StaffRole::class);
    }

    /** @return HasMany<Device, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** @return HasMany<Client, $this> */
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /** @return HasMany<CaptureSession, $this> */
    public function captureSessions(): HasMany
    {
        return $this->hasMany(CaptureSession::class);
    }

    /** @return array<string, string> */
    /** Avatar colours (contract 2.0.0-r §6, named in 2.0.0-u): 0 to 7, teal, blue, cyan, olive, pink, orange, green, slate. */
    public const AVATAR_COLORS = 8;

    /**
     * The colour of the person's initials' circle (BE-06): the one they chose, else their id's, so it is theirs from
     * sign-up and the same on every device without anything stored.
     */
    public function avatarColor(): int
    {
        return $this->avatar_color ?? ((int) $this->id % self::AVATAR_COLORS);
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            // Since 2.0.0-w: After each call, When to ask, short calls and the rules' version (CallRules).
            'call_settings' => 'array',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'current_workspace_id' => 'integer',
            'deletion_requested_at' => 'datetime',
            'deletes_at' => 'datetime',
            'consent_seen_at' => 'datetime',
            'retry_requested_at' => 'datetime',
            'notify_transcript_ready' => 'boolean',
            'email_preferences' => 'array',
            'console_preferences' => 'array',
            'assist_settings' => 'array',
            'has_password' => 'boolean',
            'avatar_version' => 'integer',
            'avatar_color' => 'integer',
            'retention_days' => 'integer',
            // Since 2.0.0-cg: the person's own sidebar (SidebarLayout); its text is read there, a broken row included.
            'sidebar_version' => 'integer',
            'sidebar_updated_at' => 'datetime',
            'email_restore' => 'encrypted:array',
            'email_restore_until' => 'datetime',
            'recovery_codes_generated_at' => 'datetime',
            'entitlement_overrides' => 'array',
            'transcription_key' => 'encrypted',
            'transcription_key_checked_at' => 'datetime',
            'suspended_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'adult_confirmed_at' => 'datetime',
            'support_access_until' => 'datetime',
            'student_sent_at' => 'datetime',
            'student_verified_at' => 'datetime',
            'default_labels_at' => 'datetime',
            'used_bytes' => 'integer',
            'storage_counted_at' => 'datetime',
            'alert_sent_at' => 'array',
            'staff_role_id' => 'integer',
            'ui_classic' => 'boolean',
        ];
    }
}

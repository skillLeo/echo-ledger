<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Exceptions\ApiError;
use App\Filament\Support\Shell;
use App\Models\Plan;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\AuditLog;
use App\Services\Entitlements\Trials;
use App\Services\Lists\DefaultLabels;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use App\Support\EmailAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Who may make an account on this server (Settings → Privacy & security → "Who can sign up", since v1.5): nobody (the
 * default: accounts are made by the operator or added on the Workspace page), anyone, or only people with an
 * invitation. Every new account gets its own personal workspace, as `echoledger:make-admin` does.
 */
final class SignUp
{
    public const NOBODY = 'nobody';

    public const ANYONE = 'anyone';

    public const INVITED = 'invited';

    /** The container key of this request's invite link (withLink()). */
    private const LINK = 'signup.invite-link';

    /** @var array<string, string> */
    public const MODES = [
        self::NOBODY => 'Nobody (accounts are added by you)',
        self::ANYONE => 'Anyone',
        self::INVITED => 'Only people with an invitation',
    ];

    /** How Settings → Who can sign up names the three choices (since v1.5, Phase 1C): On, Off and invite only. */
    public const SETTING_LABELS = [
        self::ANYONE => 'On: anyone can make a free account (family and friends too)',
        self::NOBODY => 'Off: only people you add on the Workspace page',
        self::INVITED => 'Invite only: people you invite by email',
    ];

    public const SETTING_HELP = 'On: family and friends open the sign-up page (or Create account in the apps) and make their own free account with its own private workspace. Nobody sees anyone else\'s recordings unless they are shared, you included. Off: there is no sign-up page; you add people on the Workspace page and they join your workspace as teammates. Invite only: the Workspace page\'s Invite emails a sign-up link to an address without an account.';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Workspaces $workspaces,
        private readonly Invitations $invitations,
        private readonly AuditLog $audit,
    ) {}

    public function mode(): string
    {
        $mode = $this->settings->get('signup.mode', self::NOBODY);

        return is_string($mode) && isset(self::MODES[$mode]) ? $mode : self::NOBODY;
    }

    /** Whether the sign-up page is offered at all (an invitation is still needed when the mode is "invited"). */
    public function open(): bool
    {
        return $this->mode() !== self::NOBODY;
    }

    /**
     * Whether [$email] may make an account now, with or without [$invitation]. Since v1.8 P6.3 an open invite link the
     * sign-up page was opened with (self::withLink(), for this request) lets anyone in while sign-up is by invitation.
     */
    public function allows(string $email, ?WorkspaceInvitation $invitation = null): bool
    {
        return match ($this->mode()) {
            self::ANYONE => true,
            self::INVITED => $invitation !== null ? $this->invitations->matches($invitation, $email)
                : ($this->invitations->pendingFor($email) !== null || $this->link() !== null),
            default => false,
        };
    }

    /** The open invite link this request's sign-up came with (the sign-up page's `?join=`), for this request only. */
    public static function withLink(?WorkspaceInviteLink $link): void
    {
        if ($link !== null) {
            app()->instance(self::LINK, $link);
        } else {
            app()->forgetInstance(self::LINK);
        }
    }

    /** The link bound for this request as it was then (create() lets join() decide, with its rows locked). */
    private function boundLink(): ?WorkspaceInviteLink
    {
        $link = app()->bound(self::LINK) ? app(self::LINK) : null;

        return $link instanceof WorkspaceInviteLink ? $link : null;
    }

    private function link(): ?WorkspaceInviteLink
    {
        $link = app()->bound(self::LINK) ? app(self::LINK) : null;

        return $link instanceof WorkspaceInviteLink && $link->fresh()?->usable() === true ? $link->fresh() : null;
    }

    /**
     * Makes the account with its personal workspace and joins the workspace it was invited to. An invitation's link or
     * a verified Google address proves the email, so it starts confirmed; otherwise the confirmation email goes out.
     * Without the link, a pending invitation for the address is used only when the address is proven (Google): typing
     * an invited address on the sign-up page proves nothing, so that account neither starts confirmed nor joins.
     *
     * Since v1.6 an account made with an email code or with Google has no password its owner knows (`has_password` false:
     * the sign-in offers a code instead) and records when the Terms were accepted. Since the pre-launch audit the free
     * trial starts only for a sign-up that passed the anti-bot check ([$humanChecked]) or came through Google, while the
     * check is on, and only so many a day from one network ([$ip]; Trials::startFor).
     *
     * [$adult]: the person ticked "I am 18 or older", kept with its time as the Terms are. The website and Google always
     * ask; an app from before the tick sends nothing, and its account is made with the time left empty.
     *
     * @param  array{name: string, email: string, password: string, google_id?: string|null}  $data  `password` already hashed or plain (the cast hashes)
     */
    public function create(array $data, ?WorkspaceInvitation $invitation = null, bool $emailVerified = false, string $via = 'password', bool $acceptedTerms = false,
        bool $humanChecked = false, ?string $ip = null, ?string $language = null, bool $adult = false): User
    {
        $email = EmailAddress::normalize($data['email']);
        if (! EmailAddress::isAscii($email)) {
            throw new ApiError(422, 'email_not_allowed', 'Use an address with only the letters A to Z, numbers and . _ - + before the @.');
        }
        if ($invitation === null && $emailVerified) {
            $invitation = $this->invitations->pendingFor($email);
        }

        $user = DB::transaction(function () use ($data, $email, $invitation, $emailVerified, $via, $acceptedTerms, $humanChecked, $ip, $language, $adult): User {
            $user = new User(['name' => mb_substr(trim($data['name']) ?: Str::before($email, '@'), 0, 255), 'email' => $email, 'password' => $data['password']]);
            $user->forceFill([
                'google_id' => $data['google_id'] ?? null,
                'has_password' => $via === 'password',
                'terms_accepted_at' => $acceptedTerms ? now() : null,
                'adult_confirmed_at' => $adult ? now() : null,
                'email_verified_at' => $emailVerified || ($invitation !== null && $this->invitations->matches($invitation, $email)) ? now() : null,
            ])->save();
            // The console opens in the language the sign-up page was in (English or Urdu).
            if ($language !== null) {
                Shell::remember($user, 'app_language', $language);
            }
            // Since v1.5 a new account's own workspace is on the Free plan; since v1.6 on the default plan (Free).
            $personal = $this->workspaces->createFor($user, 'Personal', Plan::defaultPlan());
            // Since PR-H06: with the free Pro trial, once per person (Trials); Google proves a person as the check does.
            app(Trials::class)->startFor($user, $personal, checked: $humanChecked || $via === 'google', ip: $ip);
            if ($invitation !== null && $this->invitations->matches($invitation, $email)) {
                try {
                    $this->invitations->accept($invitation, $user);
                } catch (ApiError $e) {
                    // By invitation only, it was this account's only way in: no join, no account (the transaction
                    // goes back). Open to anyone, the team filling meanwhile still leaves the account made.
                    if ($this->mode() === self::INVITED) {
                        throw $e;
                    }
                }
            } elseif (($link = $this->boundLink()) !== null) {
                // Since v1.8 P6.3: the invite link the sign-up came with. join() checks it again with its rows locked.
                try {
                    app(InviteLinks::class)->join($link, $user);
                    JoinSession::forget();
                } catch (ApiError $e) {
                    // By invitation only, the link was this account's only way in: no join, no account (the whole
                    // transaction goes back, and the person reads why). Open to anyone, it is made all the same.
                    if ($this->mode() === self::INVITED) {
                        throw $e;
                    }
                }
            }
            $this->audit->record('account_created', $user->id, $user, match ($via) {
                'google' => 'Account made with Google',
                'code' => 'Account made with an email code',
                default => 'Account made',
            }, ['via' => $via]);

            return $user;
        });
        // Since 2.0.0-ce: the default labels once labels_v2 is on for everyone, in the language it signed up in, in each
        // workspace it starts in. They never stop a sign-up: the apps' "Add suggested labels" adds them later.
        try {
            app(DefaultLabels::class)->atSignUp($user);
        } catch (Throwable $e) {
            report($e);
        }
        // An account that starts with a proven address (an email code, Google) and came without an invitation is
        // welcomed now; one made with a password is welcomed when its address is confirmed (SendWelcomeMail).
        app(Welcome::class)->send($user);

        return $user;
    }
}

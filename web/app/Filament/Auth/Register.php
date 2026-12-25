<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Filament\Support\Notice;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\InviteLinks;
use App\Services\Accounts\JoinSession;
use App\Services\Accounts\SignUp;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

/**
 * Sign-up on the console (since v1.5; since v1.6 the sign-in's own flow: email → code → name and Terms). Only when
 * Settings → "Who can sign up" allows it (404 while it is "nobody"); with "only people with an invitation" through an
 * invitation's link, for the address it was sent to (the emailed code proves it), or for an address with an invitation
 * waiting. `/sign-up` leads here.
 */
class Register extends Login
{
    /** The invitation token from the link (`?invite=…`); the browser cannot change it. */
    #[Locked]
    public ?string $invite = null;

    /**
     * Every request of the page (since v1.8 P6.3): the invite link the visitor opened (JoinSession, never in this page's
     * address or state) lets this sign-up through and joins its team (SignUp::withLink).
     */
    public function boot(): void
    {
        SignUp::withLink(app(InviteLinks::class)->find(JoinSession::token()));
    }

    public function mount(): void
    {
        $token = request()->query('invite');
        // Someone who is signed in makes no account here: an open invitation's own page says whose it is, or lets them join.
        $page = is_string($token) && Filament::auth()->check() ? app(Invitations::class)->pageUrl(mb_substr($token, 0, 128)) : null;
        if ($page !== null) {
            $this->redirect($page);

            return;
        }
        abort_unless(app(SignUp::class)->open(), 404);
        $this->invite = is_string($token) ? mb_substr($token, 0, 128) : null;
        // An address with `?join=` (an older page's): kept in the session like the link's own page does.
        $join = request()->query('join');
        if (is_string($join) && $join !== '') {
            JoinSession::put(mb_substr($join, 0, 128));
        }
        SignUp::withLink(app(InviteLinks::class)->find(JoinSession::token()));

        parent::mount();

        $invitation = $this->invitation();
        if ($invitation !== null) {
            $this->form->fill(['email' => $invitation->email]);
        }
    }

    public function content(Schema $schema): Schema
    {
        if (! $this->canSignUp()) {
            return $schema->components([
                Text::make(__('Sign-up is by invitation only. Ask a workspace owner to invite you, then open the link they send you.')),
            ]);
        }

        return parent::content($schema);
    }

    public function getTitle(): string|Htmlable
    {
        return __('Create your account');
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->step === self::STEP_EMAIL ? __('Create your free account') : parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->step === self::STEP_EMAIL ? __('Enter your email: we send you a code to confirm it.') : parent::getSubheading();
    }

    protected function getEmailFormComponent(): Component
    {
        /** @var TextInput $field */
        $field = parent::getEmailFormComponent();

        return $field->readOnly(fn (): bool => $this->step !== self::STEP_EMAIL || $this->invitation() !== null);
    }

    /** Signing up says "tries", not "login attempts". */
    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?Notification
    {
        return Notice::make()->title(__('Too many tries. Try again in :seconds seconds.', ['seconds' => $exception->secondsUntilAvailable]))->danger();
    }

    /** The Cloudflare check shows with the email here, where the code is asked for (since v1.6.2). */
    protected function asksForTurnstileFirst(): bool
    {
        return true;
    }

    protected function invitationForSignUp(): ?WorkspaceInvitation
    {
        return $this->invitation();
    }

    private function canSignUp(): bool
    {
        $signUp = app(SignUp::class);

        return $signUp->mode() === SignUp::ANYONE || ($signUp->open() && ($this->invitation() !== null || app(InviteLinks::class)->find(JoinSession::token()) !== null));
    }

    private function invitation(): ?WorkspaceInvitation
    {
        return app(Invitations::class)->find($this->invite);
    }
}

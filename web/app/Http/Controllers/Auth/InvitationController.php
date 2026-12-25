<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiError;
use App\Filament\Pages\GetTheApps;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\Invitations;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepting an invitation to a workspace (since v1.5). The link in the email is signed and works for 7 days, once,
 * and only for the invited address: signed in with it, the person confirms and joins; signed out, an address with an
 * account signs in first and one without makes its account on the sign-up page with the same invitation.
 */
final class InvitationController extends Controller
{
    public function __construct(private readonly Invitations $invitations) {}

    public function show(Request $request, string $token): Response
    {
        $invitation = $this->invitations->find($token);
        if (! $invitation instanceof WorkspaceInvitation) {
            return $this->message(410, __('This invitation is no longer valid'), __('It was used already, it ended after 7 days, or a newer one replaced it. Ask for a new one.'));
        }
        $user = Auth::guard('web')->user();
        if (! $user instanceof User) {
            if (User::byEmail($invitation->email) instanceof User) {
                return redirect()->guest(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
            }

            return redirect()->to($this->invitations->signUpUrl($token));
        }
        if (! $this->invitations->matches($invitation, $user->email)) {
            return $this->message(403, __('This invitation is for another address'), __('Sign in as :email to accept it.', ['email' => $invitation->email]), url('/app'), __('Open the console'));
        }

        return response()->view('auth.invitation', [
            'workspace' => $invitation->workspace->name, 'role' => $invitation->role->label(), 'email' => $user->email,
            'inviter' => $invitation->invited_by !== null ? User::query()->whereKey($invitation->invited_by)->value('name') : null,
            'action' => $request->fullUrl(),
        ]);
    }

    public function accept(Request $request, string $token): Response
    {
        $invitation = $this->invitations->find($token);
        /** @var User $user */
        $user = $request->user('web');
        if (! $invitation instanceof WorkspaceInvitation || ! $this->invitations->matches($invitation, $user->email)) {
            return $this->message(410, __('This invitation is no longer valid'), __('It was used already, it ended after 7 days, or it is for another address.'));
        }
        try {
            $this->invitations->accept($invitation, $user);
        } catch (ApiError $e) {
            return $e->apiCode() === 'invitation_closed'
                ? $this->message(410, __('This invitation is no longer valid'), $e->said())
                : $this->message(403, __('This workspace is full'), $e->said(), url('/app'), __('Open the console'));
        }

        // Since v1.8 P6.3: then the apps, as after a sign-up.
        return redirect()->to(GetTheApps::getUrl(panel: 'app'));
    }

    private function message(int $status, string $title, string $message, ?string $back = null, ?string $backLabel = null): Response
    {
        return response()->view('auth.message', ['title' => $title, 'message' => $message, 'back' => $back, 'backLabel' => $backLabel], $status);
    }
}

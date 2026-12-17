<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Auth\EditProfile;
use App\Filament\Support\ConsoleV2;
use App\Models\User;
use App\Services\Entitlements\StudentOffer;
use App\Services\Storage\StorageAlerts;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The student offer's link (since PR-H06, StudentOffer::send()): signed for its 24 hours, and it works only signed in
 * to the account that asked (a guest signs in first and comes back; anyone else is refused). The link only shows a
 * page (mail scanners open links); its button confirms the address. The link names the address it was sent to, so it
 * confirms only that one; anything else is "this link no longer works". In the account's own language.
 */
final class StudentEmailController extends Controller
{
    public function show(Request $request, int $user): Response
    {
        $account = User::query()->find($user);
        if (($elsewhere = $this->notTheirs($account)) !== null) {
            return $elsewhere;
        }
        if (! $account instanceof User || ! StudentOffer::waitsFor($account, (string) $request->query('address'))) {
            return $this->gone($account);
        }
        App::setLocale(StorageAlerts::language($account));

        return response()->view('auth.student-email', ['action' => $request->fullUrl(), 'percent' => StudentOffer::percent(), 'plan' => (string) StudentOffer::plan()?->name]);
    }

    public function confirm(Request $request, int $user, StudentOffer $offer): Response
    {
        $account = User::query()->find($user);
        if (($elsewhere = $this->notTheirs($account)) !== null) {
            return $elsewhere;
        }
        if (! $account instanceof User) {
            return $this->gone(null);
        }
        App::setLocale(StorageAlerts::language($account));

        return match ($offer->confirm($account, (string) $request->query('address'))) {
            'confirmed' => $this->message(200, __('You get the student price'), __(':percent% off :plan is on your account until :date. You see the new price wherever you choose a plan.', [
                'percent' => StudentOffer::percent(), 'plan' => (string) StudentOffer::plan()?->name,
                'date' => StudentOffer::until($account->refresh())?->translatedFormat('M j, Y'),
            ])),
            'in_use' => $this->message(409, __('This university email is used by another account'), __('One university email gives the student price to one account. Write to us if this is a mistake.')),
            default => $this->gone($account),
        };
    }

    /**
     * The link binds the address to the account that asked, so it works only signed in as that account: signed out,
     * to the sign-in page (and back here after it); signed in as anyone else, refused, with nothing changed.
     */
    private function notTheirs(?User $account): ?Response
    {
        $viewer = Auth::guard('web')->user();
        if (! $viewer instanceof User) {
            return redirect()->guest(Filament::getPanel('app')->getLoginUrl());
        }
        if ($account instanceof User && $viewer->is($account)) {
            return null;
        }
        App::setLocale(StorageAlerts::language($viewer));

        return $this->message(403, __('This link is for another account'), __('It works only signed in to the account that asked for it. Sign out, then sign in to that account and open the link again.'));
    }

    private function gone(?User $account): Response
    {
        if ($account instanceof User) {
            App::setLocale(StorageAlerts::language($account));
        }

        return $this->message(410, __('This link no longer works'), __('It is more than a day old, it was used already, or you asked for another link since. Add your university email again in Settings › :page.', ['page' => self::planPage()]));
    }

    /** The settings page's one name, as the console shows it (Plan & billing in the new design). */
    private static function planPage(): string
    {
        return ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage');
    }

    private function message(int $status, string $title, string $message): Response
    {
        return response()->view('auth.message', ['title' => $title, 'message' => $message, 'back' => EditProfile::settingsUrl('plan'), 'backLabel' => __('Open :page', ['page' => self::planPage()])], $status);
    }
}

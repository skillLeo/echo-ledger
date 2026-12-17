<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Auth\EditProfile;
use App\Models\User;
use App\Services\Entitlements\StudentOffer;
use App\Services\Storage\StorageAlerts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The student offer's link (since PR-H06, StudentOffer::send()): signed for its 24 hours, no sign-in needed, as it is
 * opened from the university inbox, often on another device. The link only shows a page (mail scanners open links);
 * its button confirms the address. The link names the address it was sent to, so it confirms only that one, for only
 * the account that asked; anything else is "this link no longer works". In the account's own language.
 */
final class StudentEmailController extends Controller
{
    public function show(Request $request, int $user): Response
    {
        $account = User::query()->find($user);
        if (! $account instanceof User || ! StudentOffer::waitsFor($account, (string) $request->query('address'))) {
            return $this->gone($account);
        }
        App::setLocale(StorageAlerts::language($account));

        return response()->view('auth.student-email', ['action' => $request->fullUrl(), 'percent' => StudentOffer::percent(), 'plan' => (string) StudentOffer::plan()?->name]);
    }

    public function confirm(Request $request, int $user, StudentOffer $offer): Response
    {
        $account = User::query()->find($user);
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

    private function gone(?User $account): Response
    {
        if ($account instanceof User) {
            App::setLocale(StorageAlerts::language($account));
        }

        return $this->message(410, __('This link no longer works'), __('It is more than a day old, it was used already, or you asked for another link since. Add your university email again in Settings › Plan & billing.'));
    }

    private function message(int $status, string $title, string $message): Response
    {
        return response()->view('auth.message', ['title' => $title, 'message' => $message, 'back' => EditProfile::settingsUrl('plan'), 'backLabel' => __('Open Plan & billing')], $status);
    }
}

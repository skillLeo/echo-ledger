<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Filament\Support\ConsoleV2;
use App\Filament\Support\Shell;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The account's language (Settings › Profile › Language, the one the apps read too) on a signed-in page outside the
 * console's panel, such as connecting Claude or ChatGPT: ConsoleLanguage answers only inside the panel. Signed out,
 * this does nothing (VisitorLanguage decides).
 */
final class AccountLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        if ($user instanceof User) {
            $language = Shell::preferences($user)['app_language'];
            if (isset(ConsoleV2::LANGUAGES[$language]) && $language !== App::getLocale()) {
                App::setLocale($language);
            }
        }

        return $next($request);
    }
}

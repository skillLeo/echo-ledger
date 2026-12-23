<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/**
 * While a signed-in person has no time zone of their own, each customer console page sends their browser's (Intl) to
 * BrowserTimezoneController, which keeps it only then; their pages show times in it from the next one on. Nothing at
 * all once they have a zone (taken, or chosen in Settings › Profile).
 */
final class BrowserTimezone
{
    /** The script for [$user]'s page, or '' when they have a zone already (or nobody is signed in). */
    public static function script(mixed $user): string
    {
        if (! $user instanceof User || $user->timezone !== null) {
            return '';
        }
        $url = json_encode(route('account.timezone'), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
        $token = json_encode(csrf_token(), JSON_HEX_TAG);

        return '<script data-browser-timezone>(function(){try{var z=Intl.DateTimeFormat().resolvedOptions().timeZone;if(!z){return;}'
            .'fetch('.$url.',{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","Accept":"application/json","X-CSRF-TOKEN":'.$token.'},'
            .'body:JSON.stringify({zone:z})}).catch(function(){});}catch(e){}})();</script>';
    }
}

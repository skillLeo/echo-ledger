<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\ApiError;

/**
 * What the console shows when the server refuses something: the refusal in the page's language (ApiError::said()), as a
 * notification that opens the page that can put it right, when there is one (NoticeTargets). One place, so no refusal
 * is shown in English on an Urdu page.
 */
final class Refusal
{
    /** Not sent yet: a caller may make it ->warning() for something that is only not possible now. */
    public static function notice(ApiError $e): Notice
    {
        return Notice::make()->title($e->said())->url(NoticeTargets::forError($e))->danger();
    }
}

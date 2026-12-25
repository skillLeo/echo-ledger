<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\ApiError;
use Throwable;

/**
 * What the console shows when the server refuses something: the refusal in the page's language (ApiError::said()), as a
 * notification that opens the page that can put it right, when there is one (NoticeTargets). One place, so no refusal
 * is shown in English on an Urdu page.
 */
final class Refusal
{
    /** What it says: an ApiError's own words (said()), or another refusal's sentence, in the page's language when it has it. */
    public static function words(Throwable $e): string
    {
        return $e instanceof ApiError ? $e->said() : __($e->getMessage());
    }

    /** Not sent yet: a caller may make it ->warning() for something that is only not possible now. */
    public static function notice(Throwable $e): Notice
    {
        return Notice::make()->title(self::words($e))->url(NoticeTargets::forError($e))->danger();
    }
}

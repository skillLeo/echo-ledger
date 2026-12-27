<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\Client;
use App\Services\Madad\Agreed\Draft\HeOrShe;

/**
 * How a page speaks to the person of a file where the language needs to know: as to a woman, as to a man, or in words that fit both.
 * Only our user says it. Nobody guesses it from a name or a voice, and the other person never sees that it was asked. It is asked once
 * for a person, stands in their file and goes with it.
 */
final class SpeakTo
{
    /** Asked, and only words that fit both are wanted. */
    public const BOTH = 'both';

    public const ANSWERS = [HeOrShe::HER, HeOrShe::HIM, self::BOTH];

    /** @return HeOrShe::HER|HeOrShe::HIM|null null: only words that fit both */
    public static function of(Client $file): ?string
    {
        return in_array($file->spoken_to_as, [HeOrShe::HER, HeOrShe::HIM], true) ? $file->spoken_to_as : null;
    }

    /** @param  value-of<self::ANSWERS>  $form */
    public static function say(Client $file, string $form): void
    {
        // Only for the pages: the apps have nothing new to fetch.
        Client::withoutTimestamps(static fn (): bool => $file->forceFill(['spoken_to_as' => $form])->saveQuietly());
    }
}

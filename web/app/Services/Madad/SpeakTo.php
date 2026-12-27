<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\Client;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use Illuminate\Support\Facades\DB;

/**
 * How a page speaks to a person where the language needs to know: as to a woman, as to a man, or in words that fit both. Only our user
 * says it. Nobody guesses it from a name or a voice, and the other person never sees that it was asked. It is asked once for each person
 * of a file, stands in that file and goes with it.
 */
final class SpeakTo
{
    /** Asked, and only words that fit both are wanted. */
    public const BOTH = 'both';

    public const ANSWERS = [HeOrShe::HER, HeOrShe::HIM, self::BOTH];

    /** @return HeOrShe::HER|HeOrShe::HIM|null null: only words that fit both */
    public static function of(Client $file, string $person): ?string
    {
        $is = $file->spoken_to_as[self::key($person)] ?? null;

        return in_array($is, [HeOrShe::HER, HeOrShe::HIM], true) ? $is : null;
    }

    public static function isAnswered(Client $file, string $person): bool
    {
        return isset($file->spoken_to_as[self::key($person)]);
    }

    /** @param  value-of<self::ANSWERS>  $form */
    public static function say(Client $file, string $person, string $form): void
    {
        $all = DB::transaction(static function () use ($file, $person, $form): array {
            $now = Client::acrossPeople()->lockForUpdate()->findOrFail($file->id);
            $all = [...$now->spoken_to_as ?? [], self::key($person) => $form];
            // Only for the pages: the apps have nothing new to fetch.
            Client::withoutTimestamps(static fn (): bool => $now->forceFill(['spoken_to_as' => $all])->saveQuietly());

            return $all;
        });
        $file->forceFill(['spoken_to_as' => $all])->syncOriginalAttribute('spoken_to_as');
    }

    /** One person is one name in a file, as "Check" has it. */
    private static function key(string $person): string
    {
        return mb_strtolower(trim($person));
    }
}

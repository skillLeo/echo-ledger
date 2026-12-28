<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use Illuminate\Support\Facades\DB;

/**
 * How a page and the translation of a call speak to a person where the language needs to know: as to a woman, as to a man, or in words
 * that fit both. Only our user says it, also of themselves ("I will do it" is another word for a man and for a woman). Nobody guesses it
 * from a name or a voice, and the other person never sees that it was asked. It stands in the person's file, or in our user's account, and
 * goes with it.
 */
final class SpeakTo
{
    /** Asked, and only words that fit both are wanted. */
    public const BOTH = 'both';

    public const FORMS = [HeOrShe::HER, HeOrShe::HIM];

    public const ANSWERS = [...self::FORMS, self::BOTH];

    /** A company with more people than this is asked about these. */
    private const PEOPLE = 20;

    /** Nobody speaks to a product or a team, but to the people that stand in its file. */
    private const NO_PERSON = ['project', 'team'];

    /** @return HeOrShe::HER|HeOrShe::HIM|null null: only words that fit both */
    public static function of(Client $file, string $person): ?string
    {
        $is = $file->spoken_to_as[self::key($person)] ?? null;

        return in_array($is, self::FORMS, true) ? $is : null;
    }

    /**
     * Who a call with this file can be with: its contacts, or the person that the file itself is.
     *
     * @return list<array{name: string, spoken_to_as: HeOrShe::HER|HeOrShe::HIM|null}> null: not said
     */
    public static function people(Client $file): array
    {
        return array_map(static fn (string $name): array => ['name' => $name, 'spoken_to_as' => self::of($file, self::called($file, $name))], self::names($file));
    }

    /**
     * Our user says it of one of [people], or says that they do not say it.
     *
     * @param  HeOrShe::HER|HeOrShe::HIM|null  $form
     * @return bool false: nobody of that name is there
     */
    public static function sayOf(Client $file, string $name, ?string $form): bool
    {
        $there = array_find(self::names($file), static fn (string $one): bool => self::key($one) === self::key($name));
        if ($there !== null) {
            self::say($file, self::called($file, $there), $form ?? self::BOTH);
        }

        return $there !== null;
    }

    /** @return HeOrShe::HER|HeOrShe::HIM|null how our user is spoken of; null: not said */
    public static function ours(User $user): ?string
    {
        return in_array($user->spoken_to_as, self::FORMS, true) ? $user->spoken_to_as : null;
    }

    /** @param  HeOrShe::HER|HeOrShe::HIM|null  $form */
    public static function sayOurs(User $user, ?string $form): void
    {
        $user->forceFill(['spoken_to_as' => $form])->save();
    }

    /** @return list<string> */
    private static function names(Client $file): array
    {
        $contacts = $file->contacts()->orderBy('id')->limit(self::PEOPLE)->pluck('name')->map(static fn (mixed $name): string => trim((string) $name))->filter()->unique(self::key(...))->values()->all();

        return $contacts !== [] || in_array($file->kind, self::NO_PERSON, true) ? $contacts : [trim($file->name)];
    }

    /**
     * The one person of a file without contacts may be known by the name that a call had for them ("James" for "James · Harbor Foods").
     * When calls had more names than one, theirs is the one that stands in the file's own.
     */
    private static function called(Client $file, string $name): string
    {
        $known = array_map(strval(...), array_keys($file->spoken_to_as ?? []));
        if (in_array(self::key($name), $known, true) || self::key($name) !== self::key($file->name) || $file->contacts()->exists()) {
            return $name;
        }
        $words = static fn (string $of): array => preg_split('/[^\p{L}\p{N}]+/u', self::key($of), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $theirs = array_values(array_filter($known, static fn (string $one): bool => $words($one) !== [] && array_diff($words($one), $words($file->name)) === []));

        return match (true) {
            count($known) === 1 => $known[0],
            count($theirs) === 1 => $theirs[0],
            default => $name,
        };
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

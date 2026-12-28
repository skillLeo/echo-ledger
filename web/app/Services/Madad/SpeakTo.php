<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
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

    /**
     * What an unknown caller or a meeting has where others have a name. No word is here that is the name of a person, a firm or a group by
     * itself ("Daily", "Google", "Team"). The apps have the same words (services/madad-record, keeper/translate.rs).
     */
    private const NO_NAMES = [
        'meeting', 'meetings', 'sync', 'standup', 'kickoff', 'weekly', 'monthly', 'review', 'planning', 'interview', 'incoming',
        'outgoing', 'missed', 'unknown', 'caller', 'number', 'private', 'اجتماع', 'الاجتماع', 'میٹنگ',
    ];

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
        return array_map(static fn (string $name): array => ['name' => $name, 'spoken_to_as' => self::of($file, $name)], self::names($file));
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
            self::say($file, $there, $form ?? self::BOTH);
        }

        return $there !== null;
    }

    /**
     * Whether our user's account has it, for the apps and in the export: the door of the address for the people of a file
     * (routes/madad/MM-05.api.php). The apps show the choice with md_window, the website with md_people.
     */
    public static function isOpen(User $user, ?int $workspaceId = null): bool
    {
        $flags = app(InterfaceFlags::class);

        return config('madad.open') === true
            && ($flags->active(InterfaceFlags::MD_WINDOW, $user, $workspaceId) || $flags->active(InterfaceFlags::MD_PEOPLE, $user, $workspaceId));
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

    public static function isAnswered(Client $file, string $person): bool
    {
        return isset($file->spoken_to_as[self::key($person)]);
    }

    /** @param  value-of<self::ANSWERS>  $form */
    public static function say(Client $file, string $person, string $form): void
    {
        $all = DB::transaction(static function () use ($file, $person, $form): array {
            $now = Client::acrossPeople()->lockForUpdate()->findOrFail($file->id);
            // One by one: spreading an array gives a name that is only digits another key.
            $all = $now->spoken_to_as ?? [];
            $all[self::key($person)] = $form;
            // Only for the pages: the apps have nothing new to fetch.
            Client::withoutTimestamps(static fn (): bool => $now->forceFill(['spoken_to_as' => $all])->saveQuietly());

            return $all;
        });
        $file->forceFill(['spoken_to_as' => $all])->syncOriginalAttribute('spoken_to_as');
    }

    /**
     * Whose form counts in a call that has [$name] for the other side: the person of the file with the very same name. A call that names
     * nobody is with the one person of the file that our user picked for it, when that one has a name: whoever stands there as a number is
     * not another number. With more people nobody can tell, and a file where a rule or a match put the call says nothing of who it was.
     */
    public static function personOf(Client $file, string $name, bool $isPicked): string
    {
        $people = self::names($file);
        $only = $isPicked && count($people) === 1 && self::namesNobody($name) && ! self::namesNobody($people[0]) ? $people[0] : null;

        return array_find($people, static fn (string $one): bool => self::isSameName($one, $name)) ?? $only ?? $name;
    }

    private static function isSameName(string $one, string $other): bool
    {
        return self::key($one) === self::key($other) || (self::numberIn($one) !== null && self::numberIn($one) === self::numberIn($other));
    }

    /**
     * Whether what a call has for the other side is no person's name: nothing, a number, a code of Google Meet or Zoom, or a title made only
     * of [NO_NAMES] and digits. Everything else may name somebody.
     */
    private static function namesNobody(string $name): bool
    {
        $words = self::wordsIn(self::key($name));
        $is_known = static fn (string $word): bool => in_array($word, self::NO_NAMES, true);
        $is_title = array_any($words, $is_known) && array_all($words, static fn (string $word): bool => $is_known($word) || self::isDigits($word));

        return in_array(self::key($name), ['', 'zoom meeting'], true) || $is_title || self::numberIn($name) !== null || preg_match('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/D', trim($name)) === 1;
    }

    /** The digits of a number that somebody calls from, or of a meeting. Fewer than seven can be what somebody is called ("786"). */
    private static function numberIn(string $name): ?string
    {
        $all = implode('', self::wordsIn($name));

        return self::isDigits($all) && mb_strlen($all) > 6 ? $all : null;
    }

    private static function isDigits(string $word): bool
    {
        return preg_match('/^[0-9٠-٩۰-۹]+$/Du', $word) === 1;
    }

    /** @return list<string> */
    private static function wordsIn(string $name): array
    {
        return preg_split('/[\x00-\x2F\x3A-\x40\x5B-\x60\x7B-\x7F\x{A0}\x{B7}\x{200E}\x{200F}\x{2013}\x{2014}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * One person is one name in a file, as "Check" has it, and only the very same name is that person, titles included: another caller is
     * somebody else. The apps compare names alike, and both are held to services/madad-record/tests/same_name.json.
     */
    private static function key(string $person): string
    {
        return mb_strtolower(trim($person));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\User;
use App\Services\Madad\Facts\Line;
use App\Services\SettingsRepository;
use App\Services\Usage\AiOff;
use App\Services\Workspaces\ChangeSwitch;
use App\Services\Workspaces\TestWorkspaces;
use App\Stt\LanguageChoice;

/**
 * Which kinds of talk are open for customers in calls (Admin › AI in calls): each of the five has its own quality number, so each
 * is opened alone. A call in which a side speaks a closed one gets no ticket (CallTicket) and no translated streams (FirstEar),
 * and a running one is named to the relay (CallsThatMustStop). A finished one is not read for its file (Reading\CallReader) and says
 * so (AfterCall). Today's captions and the recording never ask it.
 *
 * Each kind is one setting with the values of ChangeSwitch, and only "everyone" opens it: missing, broken or anything else is
 * closed. The owner and our test accounts are never asked: they have every language.
 */
final class LanguageSwitch
{
    /** The kinds of talk, by the end of their setting's name. */
    public const KINDS = ['en' => 'English', 'ar' => 'Arabic', 'ur' => 'Urdu', 'ar-en' => 'Arabic with English', 'ur-en' => 'Urdu with English'];

    /** `reason` beside `403 turned_off` for `madad`: not for everybody, but for the language of this call. */
    public const REASON = 'language';

    /** The `reason` while nobody knows the language of a side: it can still turn out to be one that is open. */
    public const UNKNOWN = 'language_unknown';

    /** What people read then; its Urdu is in lang/ur.json. No recording in it: a call that is only read has none. */
    public const NOT_READY = 'The translation and the checks aren’t ready for the language of this call yet, but everything else in your call goes on.';

    /** The same for [UNKNOWN]. It says nothing of a language: nobody knows whether that one is ready. */
    public const NOT_YET = 'There is no translation and there are no checks in this call yet, but everything else in your call goes on.';

    /** What can be heard in a call that is set to a language. English words come into Arabic and Urdu at any time, and nobody knows it before. */
    private const CAN_BE = ['en' => ['en'], 'ar' => ['ar', 'ar-en'], 'ur' => ['ur', 'ur-en']];

    /** A language counts in a finished call from so many lines of a side on, and this part of them: an engine takes a name or a cough for any. */
    private const LINES = 3;

    private const PART = 0.1;

    /** A line with fewer words ("okay, yes") says nothing about the language. */
    private const WORDS = 3;

    /** Any language that is none of ours. */
    private const OTHER = 'other';

    private const SAVED = 'madad.open.';

    public function __construct(private readonly SettingsRepository $settings) {}

    /** Whether the kind [$kind] is open for customers. */
    public function isOpen(string $kind): bool
    {
        return isset(self::KINDS[$kind]) && ChangeSwitch::choice($this->settings->get(self::SAVED.$kind)) === ChangeSwitch::EVERYONE;
    }

    /** Opens or closes the kind [$kind] for customers. */
    public function set(string $kind, bool $isOpen): void
    {
        $this->settings->set(self::SAVED.$kind, $isOpen ? ChangeSwitch::EVERYONE : ChangeSwitch::TEST);
    }

    /**
     * Whether a customer's call may have Madad in which the sides speak [$spoken].
     *
     * @param  array<array-key, mixed>  $spoken
     */
    public function isOpenFor(array $spoken): bool
    {
        return $this->whyClosed($spoken) === null;
    }

    /**
     * Why a customer's call has no Madad in which the sides speak [$spoken]; null: it may have it. A side that nobody has said
     * (null, or 'auto') can speak any of the five; another language than these was never counted and is never open.
     *
     * @param  array<array-key, mixed>  $spoken
     * @return self::REASON|self::UNKNOWN|null
     */
    private function whyClosed(array $spoken): ?string
    {
        $known = array_filter($spoken, static fn (mixed $language): bool => ! self::isUnknown($language));
        foreach ($known as $language) {
            if (! $this->areOpen(self::CAN_BE[LanguageChoice::normalize($language) ?? ''] ?? [])) {
                return self::REASON;
            }
        }
        if ($spoken !== [] && ($known === $spoken || $this->areOpen(array_keys(self::KINDS)))) {
            return null;
        }

        // With no language open there is nothing it could turn out to be.
        return array_filter(self::CAN_BE, $this->areOpen(...)) === [] ? self::REASON : self::UNKNOWN;
    }

    /** Whether [$language] says that nobody knows it. */
    public static function isUnknown(mixed $language): bool
    {
        return in_array($language, [null, '', 'auto'], true);
    }

    /** @param  list<string>  $kinds */
    private function areOpen(array $kinds): bool
    {
        return $kinds !== [] && array_all($kinds, fn (string $kind): bool => $this->isOpen($kind));
    }

    /**
     * Refuses something new for a call of [$user] in which the sides speak [$spoken], while that is closed for them.
     *
     * @param  array<array-key, mixed>  $spoken
     */
    public function check(User $user, int $workspaceId, array $spoken): void
    {
        $why = self::hasEvery($user, $workspaceId) ? null : $this->whyClosed($spoken);
        if ($why !== null) {
            throw self::refusal($why);
        }
    }

    /**
     * Whether a finished call of [$user] may be read for its file: by the languages its [$lines] are in, not by those of its
     * tickets, because a call that went on in a closed language keeps the open ones of the ticket before.
     *
     * @param  list<Line>  $lines
     */
    public function mayRead(User $user, int $workspaceId, array $lines): bool
    {
        return self::hasEvery($user, $workspaceId) || $this->isOpenFor(self::spokenIn($lines));
    }

    /**
     * What each voice speaks in the [$lines] of a finished call: as in a call that runs, English among somebody's Arabic or Urdu
     * is no language of its own.
     *
     * @param  list<Line>  $lines
     * @return list<string|null>
     */
    private static function spokenIn(array $lines): array
    {
        $says = static fn (Line $line): int => (int) preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $line->text);
        $voices = [];
        foreach (array_filter($lines, static fn (Line $line): bool => $says($line) >= self::WORDS) ?: $lines as $line) {
            $voices[$line->speaker ?? ''][] = $line;
        }
        $spoken = [];
        foreach ($voices as $of) {
            $many = array_count_values(array_map(self::languageOf(...), $of));
            $enough = array_filter($many, static fn (int $lines): bool => $lines >= self::LINES && $lines >= self::PART * count($of));
            $languages = array_keys($enough ?: array_filter($many, static fn (int $lines): bool => $lines === max($many)));
            $spoken = [...$spoken, ...(self::isOther($of) ? [self::OTHER] : (array_diff($languages, ['en']) ?: $languages))];
        }

        return $spoken === [] ? [null] : array_values(array_unique($spoken));
    }

    /** The letters decide: engines mix up Arabic, Urdu and Hindi, and Urdu can stand there in Latin letters. */
    private static function languageOf(Line $line): string
    {
        $isOurs = preg_match('/[\p{Arabic}\p{Latin}]/u', $line->text) === 1 || preg_match('/\p{L}/u', $line->text) !== 1;

        return $isOurs ? LanguageChoice::normalize($line->lang()) ?? self::OTHER : self::OTHER;
    }

    /**
     * Whether the engine named another language than ours for most of these [$lines]: the letters do not tell French or Persian.
     * It is wrong about single lines, so those count for nothing.
     *
     * @param  non-empty-list<Line>  $lines
     */
    private static function isOther(array $lines): bool
    {
        $others = array_filter($lines, static fn (Line $line): bool => ! in_array(strtolower(trim((string) $line->language)), ['', 'auto'], true)
            && ! isset(self::CAN_BE[LanguageChoice::normalize($line->language) ?? '']));

        return 2 * count($others) > count($lines);
    }

    /** The owner and our test accounts have every language. */
    private static function hasEvery(User $user, int $workspaceId): bool
    {
        return $user->is_super_admin || TestWorkspaces::has($workspaceId);
    }

    /**
     * The code of the switch for everybody (CallSwitch): at that one the apps hand the captions of a running call over at once.
     *
     * @param  self::REASON|self::UNKNOWN  $reason
     */
    public static function refusal(string $reason = self::REASON): ApiError
    {
        return new ApiError(403, AiOff::CODE, $reason === self::UNKNOWN ? self::NOT_YET : self::NOT_READY, ['feature' => CallSwitch::FEATURE, 'reason' => $reason]);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Services\Usage\AiOff;
use App\Services\Workspaces\ChangeSwitch;
use App\Services\Workspaces\TestWorkspaces;
use App\Stt\LanguageChoice;

/**
 * Which kinds of talk are open for customers in calls (Admin › AI in calls): each of the five has its own quality number, so each
 * is opened alone. A call in which a side speaks a closed one gets no ticket (CallTicket) and no translated streams (FirstEar),
 * and a running one is named to the relay (CallsThatMustStop). Today's captions and the recording never ask it.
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

    /** What people read then; its Urdu is in lang/ur.json. No recording in it: a call that is only read has none. */
    public const NOT_READY = 'The translation and the checks aren’t ready for the language of this call yet, but everything else in your call goes on.';

    /** What can be heard in a call that is set to a language. English words come into Arabic and Urdu at any time, and nobody knows it before. */
    private const CAN_BE = ['en' => ['en'], 'ar' => ['ar', 'ar-en'], 'ur' => ['ur', 'ur-en']];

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
     * Whether a customer's call may have Madad in which the sides speak [$spoken]. A side that nobody has said (null) can speak any
     * of the five; another language than these was never counted and is never open.
     *
     * @param  array<array-key, mixed>  $spoken
     */
    public function isOpenFor(array $spoken): bool
    {
        foreach ($spoken as $language) {
            $isUnknown = $language === null || $language === '' || $language === 'auto';
            $kinds = $isUnknown ? array_keys(self::KINDS) : (self::CAN_BE[LanguageChoice::normalize($language) ?? ''] ?? []);
            if ($kinds === [] || array_filter($kinds, fn (string $kind): bool => ! $this->isOpen($kind)) !== []) {
                return false;
            }
        }

        return $spoken !== [];
    }

    /**
     * Refuses something new for a call of [$user] in which the sides speak [$spoken], while that is closed for them.
     *
     * @param  array<array-key, mixed>  $spoken
     */
    public function check(User $user, int $workspaceId, array $spoken): void
    {
        if (! $this->isOpenFor($spoken) && ! $user->is_super_admin && ! TestWorkspaces::has($workspaceId)) {
            throw self::refusal();
        }
    }

    /** The code of the switch for everybody (CallSwitch): at that one the apps hand the captions of a running call over at once. */
    public static function refusal(): ApiError
    {
        return new ApiError(403, AiOff::CODE, self::NOT_READY, ['feature' => CallSwitch::FEATURE, 'reason' => self::REASON]);
    }
}

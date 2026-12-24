<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Accounts\TwoStepGuesses;
use App\Support\Brand;
use App\Support\WebAddresses;

/**
 * A way to sign in changed from an app (since 2.0.0-l): two-step sign-in turned on or off, new recovery codes, a
 * passkey added or removed, the password changed or Google unlinked. The account holder hears of it, so a stolen device cannot change one quietly. Names the change and
 * the device, never a secret or a code. Since QA-H03 also from the website ([$web]: the browser instead of the device),
 * and after "Forgot password?", which removes every passkey of the account and names them here.
 */
final class SecurityChangeMail extends AccountMail
{
    public const TWO_FACTOR_ON = 'two_factor_on';

    public const PASSKEY_ADDED = 'passkey_added';

    public const RECOVERY_CODES = 'recovery_codes';

    public const TWO_FACTOR_OFF = 'two_factor_off';

    public const PASSWORD_CHANGED = 'password_changed';

    public const GOOGLE_UNLINKED = 'google_unlinked';

    public const PASSKEY_REMOVED = 'passkey_removed';

    public const PASSWORD_RESET = 'password_reset';

    public const GOOGLE_LINKED = 'google_linked';

    public const APP_CONNECTED = 'app_connected';

    /** Not a change: someone got the first step of signing in right, then typed wrong authenticator codes (TwoStepGuesses). */
    public const TWO_STEP_GUESSED = 'two_step_guessed';

    // The English lines; subjectLine() and data() pass them through the translator (lang/ur.json).
    private const SUBJECTS = [
        self::TWO_FACTOR_ON => 'Two-step sign-in is on for your :app account',
        self::PASSKEY_ADDED => 'A passkey was added to your :app account',
        self::RECOVERY_CODES => 'New recovery codes were made for your :app account',
        self::TWO_FACTOR_OFF => 'Two-step sign-in was turned off for your :app account',
        self::PASSWORD_CHANGED => 'The password of your :app account was changed',
        self::GOOGLE_UNLINKED => 'Google was unlinked from your :app account',
        self::PASSKEY_REMOVED => 'A passkey was removed from your :app account',
        self::PASSWORD_RESET => 'The password of your :app account was reset',
        self::GOOGLE_LINKED => 'A Google account was linked to your :app account',
        self::APP_CONNECTED => 'An app was connected to your :app account',
        self::TWO_STEP_GUESSED => 'Wrong two-step codes were typed for your :app account',
    ];

    private const HEADINGS = [
        self::TWO_FACTOR_ON => 'Two-step sign-in is on',
        self::PASSKEY_ADDED => 'A passkey was added',
        self::RECOVERY_CODES => 'New recovery codes were made',
        self::TWO_FACTOR_OFF => 'Two-step sign-in is off',
        self::PASSWORD_CHANGED => 'Your password was changed',
        self::GOOGLE_UNLINKED => 'Google was unlinked',
        self::PASSKEY_REMOVED => 'A passkey was removed',
        self::PASSWORD_RESET => 'Your password was reset',
        self::GOOGLE_LINKED => 'Google was linked',
        self::APP_CONNECTED => 'An app can read your recordings',
        self::TWO_STEP_GUESSED => 'Wrong two-step codes',
    ];

    public function __construct(
        public readonly string $change,
        public readonly string $device,
        public readonly string $securityUrl,
        public readonly ?string $passkey = null,
        public readonly bool $web = false,
        /** @var list<string> the passkeys a password reset removed */
        public readonly array $removedPasskeys = [],
        /** Whether a password reset unlinked Google too */
        public readonly bool $googleUnlinked = false,
        /** Whether support made the change (two-step sign-in reset for someone who lost their authenticator) */
        public readonly bool $bySupport = false,
    ) {}

    protected function subjectLine(): string
    {
        return __(self::SUBJECTS[$this->change] ?? self::SUBJECTS[self::PASSKEY_ADDED], ['app' => Brand::name()]);
    }

    protected function template(): string
    {
        return 'mail.security-change';
    }

    protected function data(): array
    {
        return [
            'heading' => __(self::HEADINGS[$this->change] ?? self::HEADINGS[self::PASSKEY_ADDED]),
            'change' => $this->change,
            // Names the person or an app chose: plain text, never Markdown or HTML (the template prints them with {!! !!}).
            // Other keys than the public properties, which the view would otherwise get as they are.
            'deviceText' => self::plain($this->device),
            'passkeyText' => $this->passkey !== null ? self::plain($this->passkey) : null,
            // Where the change was made: the app on a device, or since QA-H03 the website in a browser.
            'whereText' => match (true) {
                $this->bySupport => __('by **:app support**, at the request of someone who said they were you', ['app' => self::plain(Brand::name())]),
                $this->web => __('on the :app website in **:device**', ['app' => self::plain(Brand::name()), 'device' => self::plain($this->device)]),
                default => __('from the :app app on **:device**', ['app' => self::plain(Brand::name()), 'device' => self::plain($this->device)]),
            },
            'googleUnlinked' => $this->googleUnlinked,
            'removedText' => array_map(fn (string $name): string => '“'.self::plain($name).'”', $this->removedPasskeys),
            'securityUrl' => $this->securityUrl,
            'guesses' => TwoStepGuesses::EMAIL_AT,
            'dailyMax' => TwoStepGuesses::DAILY_MAX,
        ];
    }

    /**
     * [$value] as plain text inside a Markdown email: control and format characters (bidi overrides and isolates among
     * them) and line breaks go, it is cut to 80 characters, and every character but letters, marks, numbers and spaces
     * becomes a character reference, so HTML, Markdown and links cannot be built from it: a name like
     * "[click](https://evil.example)" shows as it is written and is never a link, an image, emphasis or a heading. A web
     * address in it comes out unlinkable (SW-34), once the characters that go are gone, so none of them can hide one:
     * mail apps link a bare address in the text they show.
     */
    public static function plain(string $value): string
    {
        $value = (string) preg_replace('/\p{Cf}+/u', '', (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $value));
        // Cut before an address is made unlinkable, so the cut cannot make one ("evil.com1" to "evil.com"); unlinking
        // keeps the length.
        $value = WebAddresses::unlinked(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 80));

        // Letters, marks, numbers and spaces stay; anything else (HTML, Markdown, link and URL characters) is a reference.
        return (string) preg_replace_callback('/[^\p{L}\p{M}\p{N} ]/u', fn (array $m): string => '&#'.mb_ord($m[0]).';', $value);
    }
}

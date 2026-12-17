<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The Downloads page's words (since v2.1, QA-M13), shared by the classic site and the new design so both read the
 * same in English and Urdu: the three steps to start, how to install on each system, and what works where. Each line
 * is HTML: the bold lead word is the page's own markup, everything else is escaped.
 */
final class DownloadsPage
{
    /** @return list<string> the three steps to get started */
    public static function steps(): array
    {
        $bold = fn (string $words): string => '<strong>'.e(__($words)).'</strong>';

        return [
            self::line(':action the app for your phone or computer below.', ['action' => $bold('Download and install')]),
            self::line(':action with your email and password or with Google. No account yet? Choose Create account when this server offers it, or ask whoever runs it to invite you.', ['action' => $bold('Sign in')]),
            self::line(':action the app opens with, fix anything it shows with one tap, then record a call or a voice note. Your recordings are private to you until you share them.', ['action' => $bold('Run the Ready check')]),
        ];
    }

    /**
     * How to install on each system. On a Mac that is not notarized yet, macOS 15 and later no longer open it with
     * Control-click › Open: Privacy & Security's Open Anyway does (QA-M20, as docs/USER_GUIDE.md says).
     *
     * @return list<string>
     */
    public static function installing(): array
    {
        return [
            self::labelled('Android:', 'open the APK and allow your browser to install apps when Android asks. Play Protect may warn about an unknown developer: choose More details → Install anyway. The app then updates itself from this page.'),
            self::labelled('Windows:', 'run the installer. Until the app is code-signed, SmartScreen may say Windows protected your PC: choose More info → Run anyway.'),
            self::labelled('Mac:', 'open the disk image and drag :name to Applications. Until the app is notarized, macOS stops it the first time: close the message, open System Settings → Privacy & Security, click Open Anyway next to :name and confirm with your password or Touch ID.', ['name' => Brand::name()]),
        ];
    }

    /** @return list<string> what each system and phone can record */
    public static function works(): array
    {
        return [
            self::labelled('Mac', '(Apple Silicon or Intel), macOS 14.4 or newer: voice notes, imports and both sides of calls. The app does not open on older versions.'),
            self::labelled('Windows 11:', 'both sides of calls, hearing only the call\'s app.'),
            self::labelled('Windows 10:', 'both sides of calls, but it records all sound playing on the computer.'),
            self::labelled('Android 14 or newer', 'with the capture helper: both sides of app calls.'),
            self::labelled('Android 12 and 13', 'with the capture helper: only your voice in app calls.'),
            self::labelled('Android 10 and 11, or no helper:', 'voice notes and imports, no calls: during a call Android gives other apps no sound.'),
            self::labelled('Google Play version:', 'voice notes and imports, no calls.'),
        ];
    }

    /** The phone a build was published for, in the page's language ("Android phone", "Mac (Intel)"). */
    public static function platform(string $label): string
    {
        return __($label);
    }

    /**
     * "<strong>Android:</strong> open the APK …", both parts in the page's language.
     *
     * @param  array<string, string>  $replace
     */
    private static function labelled(string $label, string $text, array $replace = []): string
    {
        return '<strong>'.e(__($label)).'</strong> '.e(__($text, $replace));
    }

    /**
     * A sentence whose [$html] replacements are the page's own markup; the sentence itself is escaped around them.
     *
     * @param  array<string, string>  $html
     */
    private static function line(string $key, array $html): string
    {
        $marks = [];
        foreach ($html as $name => $value) {
            $marks[$name] = "\u{E000}{$name}\u{E001}";
        }
        $text = e(__($key, $marks));
        foreach ($html as $name => $value) {
            $text = str_replace("\u{E000}{$name}\u{E001}", $value, $text);
        }

        return $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\NumberChecks;
use App\Services\Workspaces\ChangeSwitch;
use App\Services\Workspaces\CurrentWorkspace;
use App\Stt\KeytermPolicy;

/**
 * The quiet line under a name that carries a number: the engines get the name without it, so the person knows what is
 * listened for. It asks the rule itself (KeytermPolicy::toSend), so the line and what is sent never say two things: no line
 * while the server sends names as they are written. Where riyals are switched on (ChangeSwitch), a word that is only a
 * currency has one too: no engine gets it. A day, a month or a price without a number has none, though no engine gets it.
 * The apps have the same line (desktop hintWords.ts, phone HintWords.kt).
 */
final class HintLine
{
    /** Whether a typed name can have a line at all here: then the page asks while somebody types. */
    public static function isLive(): bool
    {
        return NumberChecks::on() || self::noCurrencies();
    }

    private static function noCurrencies(): bool
    {
        return ChangeSwitch::on(ChangeSwitch::RIYALS, CurrentWorkspace::id());
    }

    /**
     * Null for a name of which nothing is taken out.
     *
     * @param  bool  $isPerson  the name of a contact: it is always listened for, and Dinar is a name too
     */
    public static function for(?string $typed, bool $isPerson = false): ?string
    {
        $noCurrencies = ! $isPerson && self::noCurrencies();
        if ($noCurrencies && KeytermPolicy::isCurrency((string) $typed)) {
            return __('Currencies are never suggested to the engine. This is saved, but not used for listening.');
        }
        $written = KeytermPolicy::sanitize([$typed]);
        $sent = KeytermPolicy::toSend([$typed], $noCurrencies);
        if ($sent === $written || ! KeytermPolicy::carriesNumber((string) $typed)) {
            return null;
        }
        if ($sent === []) {
            return __('Numbers are never suggested to the engine. This is saved, but not used for listening.');
        }

        // Still too long for every engine: it is not listened for either, but not because of its number.
        return KeytermPolicy::validate($sent[0]) === null
            ? __('We listen for “:name”. Numbers are never suggested to the engine.', ['name' => $sent[0]]) : null;
    }

    /**
     * The same, once for a list of names just added; null when nothing is taken out of them.
     *
     * @param  list<string>  $terms
     */
    public static function forMany(array $terms): ?string
    {
        $noCurrencies = self::noCurrencies();
        $terms = array_filter($terms, fn (string $term): bool => KeytermPolicy::carriesNumber($term) || ($noCurrencies && KeytermPolicy::isCurrency($term)));
        $sent = array_map(fn (string $term): array => [$term, KeytermPolicy::toSend([$term], $noCurrencies)], $terms);
        $none = count(array_filter($sent, fn (array $one): bool => $one[1] === []));
        $part = count(array_filter($sent, fn (array $one): bool => $one[1] !== [] && $one[1] !== [$one[0]]));
        $lines = [
            $part > 0 ? __('In :count of them only the name is used, not the number.', ['count' => $part]) : null,
            $none > 0 ? __('Saved, but not used for listening: :count.', ['count' => $none]) : null,
        ];

        return implode(' ', array_filter($lines)) ?: null;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Stt\KeytermPolicy;

/**
 * The quiet line under a name that carries a number: the engines get the name without it, so the person knows what is
 * listened for. A word that is only a currency has one too: no engine gets it. It asks the rule itself (KeytermPolicy::toSend), so the line and what is sent never say two things: no line
 * while the server sends names as they are written.
 * The apps have the same line (desktop hintWords.ts, phone HintWords.kt).
 */
final class HintLine
{
    /** Null for a name without a number that is no currency: nothing is taken out of it. */
    public static function for(?string $typed): ?string
    {
        if (KeytermPolicy::isCurrency((string) $typed)) {
            return __('Currencies are never suggested to the engine. This is saved, but not used for listening.');
        }
        $written = KeytermPolicy::sanitize([$typed]);
        $sent = KeytermPolicy::toSend([$typed]);
        if ($sent === $written) {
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
     * The same, once for a list of names just added; null when none of them carries a number or is a currency.
     *
     * @param  list<string>  $terms
     */
    public static function forMany(array $terms): ?string
    {
        $sent = array_map(fn (string $term): array => [$term, KeytermPolicy::toSend([$term])], $terms);
        $none = count(array_filter($sent, fn (array $one): bool => $one[1] === []));
        $part = count(array_filter($sent, fn (array $one): bool => $one[1] !== [] && $one[1] !== [$one[0]]));
        $lines = [
            $part > 0 ? __('In :count of them only the name is used, not the number.', ['count' => $part]) : null,
            $none > 0 ? __('Saved, but not used for listening: :count.', ['count' => $none]) : null,
        ];

        return implode(' ', array_filter($lines)) ?: null;
    }
}

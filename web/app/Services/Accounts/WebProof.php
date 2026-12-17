<?php

declare(strict_types=1);

namespace App\Services\Accounts;

/**
 * "Confirm it's you" on the website (QA-H03): once the person gave the proof AccountProof asks for (the password, a
 * two-step code, or a code by email), this browser may add a passkey, link a Google account, choose a first password
 * or set up two-step sign-in for the next 10 minutes. Kept in the session with the account it was given for: a
 * session that signs in as someone else (its data survives regenerate()) holds no proof for them.
 */
final class WebProof
{
    public const SESSION = 'account_proof';

    public const MINUTES = 10;

    public static function remember(): void
    {
        session()->put(self::SESSION, ['user' => auth()->id(), 'at' => now()->getTimestamp()]);
    }

    public static function fresh(): bool
    {
        $proof = session()->get(self::SESSION);
        $user = auth()->id();

        return is_array($proof) && $user !== null && ($proof['user'] ?? null) === $user
            && is_int($proof['at'] ?? null) && now()->getTimestamp() - $proof['at'] <= self::MINUTES * 60;
    }
}

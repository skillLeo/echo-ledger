<?php

declare(strict_types=1);

namespace App\Services\Accounts;

/**
 * "Confirm it's you" on the website (QA-H03): once the person gave the proof AccountProof asks for (the password, a
 * two-step code, or a code by email), this browser may add a passkey or link a Google account for the next 10 minutes.
 * Kept in the session, so it never outlives the sign-in.
 */
final class WebProof
{
    public const SESSION = 'account_proof_at';

    public const MINUTES = 10;

    public static function remember(): void
    {
        session()->put(self::SESSION, now()->getTimestamp());
    }

    public static function fresh(): bool
    {
        $at = session()->get(self::SESSION);

        return is_int($at) && now()->getTimestamp() - $at <= self::MINUTES * 60;
    }
}

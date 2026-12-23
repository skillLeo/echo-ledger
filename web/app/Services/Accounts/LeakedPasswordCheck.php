<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\NotPwnedVerifier;
use Throwable;

/**
 * Password::defaults()' leaked-password check (Have I Been Pwned's range search: only the first 5 characters of the
 * password's SHA-1 hash are sent). Laravel's own reports a failed request as an exception, whose trace may hold the
 * password among the calls' arguments; this one writes one fixed line with the error's class only, and lets the
 * password through, as Laravel's does.
 */
final class LeakedPasswordCheck extends NotPwnedVerifier
{
    /**
     * @param  string  $hashPrefix
     * @return Collection<int, non-falsy-string> the "suffix:count" lines
     */
    protected function search($hashPrefix)
    {
        try {
            $response = $this->factory->withHeaders(['Add-Padding' => 'true'])->timeout($this->timeout)
                ->get('https://api.pwnedpasswords.com/range/'.$hashPrefix);
        } catch (Throwable $e) {
            Log::warning('Leaked-password check unavailable', ['error' => $e::class]);

            return new Collection;
        }
        if (! $response->successful()) {
            Log::warning('Leaked-password check unavailable', ['status' => $response->status()]);

            return new Collection;
        }

        return (new Collection(explode("\n", trim($response->body()))))->filter(fn (string $line): bool => str_contains($line, ':'))->values();
    }
}

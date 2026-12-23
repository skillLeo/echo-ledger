<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Exceptions\ApiError;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * One answer for one question (since 2.0.0-bg): an Ask sent again, by a double tap or an app's network retry, gets the
 * first answer instead of paying for a second one.
 *
 * - With an `Idempotency-Key` header: the same key and question, from the same person about the same thing, for
 *   KEYED_SECONDS.
 * - Without one: the same question (case and spacing aside), for UNKEYED_SECONDS.
 *
 * While the first is still being answered the second is `409 ask_in_progress`. A request that failed is not kept, so
 * asking again asks again. A kept answer is encrypted, like the other cached call content: the cache may be a database.
 */
final class AskOnce
{
    public const KEYED_SECONDS = 60;

    public const UNKEYED_SECONDS = 10;

    /** The longest an answer may take (a project AI request times out at 300 s): a request left hanging stops counting then. */
    private const RUNNING_SECONDS = 330;

    public const IN_PROGRESS = 'This question is still being answered. Its answer comes in a moment.';

    /**
     * The answer of [$ask] for [$question], or the one already given to it. [$about] names who asks and about what (the
     * person, their workspace, the kind of Ask and its item, the answer's language).
     *
     * @template T of array<string, mixed>
     *
     * @param  list<int|string|null>  $about
     * @param  Closure(): T  $ask
     * @return T
     */
    public static function answer(array $about, string $question, ?string $key, Closure $ask): array
    {
        $id = self::id($about, $question, $key);
        $given = self::given($id);
        if ($given !== null) {
            return $given;
        }
        if (! Cache::add($id.':running', true, self::RUNNING_SECONDS)) {
            throw new ApiError(409, 'ask_in_progress', __(self::IN_PROGRESS));
        }
        try {
            // Answered between the look and the claim: that answer, not a second request.
            $given = self::given($id);
            if ($given !== null) {
                return $given;
            }
            $answer = $ask();
            Cache::put($id.':answer', Crypt::encryptString((string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
                $key !== null ? self::KEYED_SECONDS : self::UNKEYED_SECONDS);

            return $answer;
        } finally {
            Cache::forget($id.':running');
        }
    }

    /**
     * The answer kept for [$id], or null: none kept, or one that cannot be read (a changed app key) counts as none.
     *
     * @return array<string, mixed>|null
     */
    private static function given(string $id): ?array
    {
        $stored = Cache::get($id.':answer');
        if (! is_string($stored)) {
            return null;
        }
        try {
            $answer = json_decode(Crypt::decryptString($stored), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($answer) ? $answer : null;
    }

    /**
     * The cache key of one question: who asks about what, the question (case and spacing aside) and the request's key.
     *
     * @param  list<int|string|null>  $about
     */
    public static function id(array $about, string $question, ?string $key): string
    {
        $words = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $question)));

        return 'ask-once:'.hash('sha256', (string) json_encode([$about, $words, $key], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The request's `Idempotency-Key`, or null without one. */
    public static function key(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return $key === '' ? null : $key;
    }
}

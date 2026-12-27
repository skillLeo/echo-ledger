<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\CredentialVault;
use App\Services\EngineWait;
use Closure;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * How much of a company calls may use. The customers' transcripts run in the same accounts and come first: calls stay under
 * half of every limit the company has for us, all relays together; the live streams of translated calls are counted by
 * FirstEar, up to the same half. And as soon as the company tells the server itself "too many" (429), calls leave it alone
 * until its wait is over.
 */
final class CompanyRoom
{
    /** Calls wait at least this long after a 429 of the server's own. */
    public const MIN_WAIT = 60;

    /** The longest a company's own wait is believed. */
    public const MAX_WAIT = 86_400;

    /** The limits a company can have (config madad.MA-14a.limits). */
    private const LIMITS = ['at_once', 'streams', 'a_minute', 'a_day'];

    /** What the company's addresses end with. Google has many others that are no engine, so there it is the whole one. */
    private const HOSTS = [
        'soniox' => '.soniox.com', 'groq' => '.groq.com', 'elevenlabs' => '.elevenlabs.io', 'assemblyai' => '.assemblyai.com',
        'gemini' => '.generativelanguage.googleapis.com', 'azure_mai' => ['.api.cognitive.microsoft.com', '.cognitiveservices.azure.com'], 'openai' => '.openai.com',
        'echonova' => '.echonova.ai', 'munsit' => '.munsit.com', 'anthropic' => '.anthropic.com',
    ];

    /** How many relays share the accounts. */
    public static function relays(): int
    {
        return max(1, (int) config('madad.MA-14a.relays'));
    }

    /**
     * The room of one relay at [$company]: a number for each limit, null where the company names none, and the seconds in
     * which nothing may be sent there.
     *
     * @return array{at_once: int|null, streams: int|null, a_minute: int|null, a_day: int|null, wait_seconds: int}
     */
    public function of(string $company): array
    {
        $limits = (array) config("madad.MA-14a.limits.{$company}");
        $share = static fn (string $limit): ?int => is_int($limits[$limit] ?? null) ? intdiv(max(0, $limits[$limit] - 1), 2 * self::relays()) : null;

        return [...array_combine(self::LIMITS, array_map($share, self::LIMITS)), 'wait_seconds' => $this->waits($company)];
    }

    /**
     * Listens to every answer the server itself gets, through Laravel's HTTP client or through listener(). It must never be in
     * the way of one: what fails here is reported and forgotten.
     */
    public function heard(ResponseReceived $event): void
    {
        if ($event->response->status() !== 429 || config('madad.open') !== true) {
            return;
        }
        rescue(function () use ($event): void {
            $company = self::companyOf((string) parse_url($event->request->url(), PHP_URL_HOST));
            if ($company === null || self::isACustomersOwn($company, $event->request->header('Authorization'))) {
                return;
            }
            $this->busy($company, EngineWait::retryAfter($event->response));
        });
    }

    /**
     * The same ear for Claude: the server asks it through the company's own SDK, which Laravel's HTTP client never sees.
     * Every client of that SDK takes this as its middleware. The answer goes on as it came, its body unread.
     *
     * @return Closure(RequestInterface, Closure): ResponseInterface
     */
    public static function listener(): Closure
    {
        return static function (RequestInterface $request, Closure $next): ResponseInterface {
            $answer = $next($request);
            app(self::class)->heard(new ResponseReceived(new Request($request), new Response($answer)));

            return $answer;
        };
    }

    /** [$company] said "too many" to the server and asks for a wait of [$seconds]: until then calls send nothing there. */
    public function busy(string $company, ?int $seconds): void
    {
        $wait = min(self::MAX_WAIT, max(self::MIN_WAIT, $seconds ?? 0));
        // A shorter wait never ends a longer one.
        if ($wait > $this->waits($company)) {
            Cache::put(self::key($company), now()->getTimestamp() + $wait, $wait);
        }
    }

    private function waits(string $company): int
    {
        $until = Cache::get(self::key($company));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    private static function companyOf(string $host): ?string
    {
        foreach (self::HOSTS as $company => $ends) {
            foreach ((array) $ends as $end) {
                if (str_ends_with('.'.strtolower($host), $end)) {
                    return $company;
                }
            }
        }

        return null;
    }

    /**
     * On the Free plan people bring a key of their own to Groq. Its limit says nothing about our account, and nobody may
     * stop the calls of others by using up his own.
     *
     * @param  array<int, string>  $authorization
     */
    private static function isACustomersOwn(string $company, array $authorization): bool
    {
        if ($company !== 'groq') {
            return false;
        }
        $sent = trim((string) preg_replace('/^Bearer\s+/i', '', $authorization[0] ?? ''));
        $ours = [app(CredentialVault::class)->get('groq', 'api_key'), app(EngineKeys::class)->key('groq')];

        return ! in_array($sent, array_map(static fn (?string $key): string => trim((string) $key), $ours), true);
    }

    private static function key(string $company): string
    {
        return 'madad:room:'.$company;
    }
}

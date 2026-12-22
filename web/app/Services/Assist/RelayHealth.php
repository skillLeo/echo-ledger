<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\SettingsRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Whether the Live Assist relay answers its health check (`GET https://<relay host>/healthz` →
 * `{"status": "ok", "version": "…"}`), remembered for a minute per relay host so a session start never waits on it
 * more than once a minute (docs/API_ASSIST.md 1.9.0-q, "Transport"). Since 1.10.5 also what the relay says it knows:
 * its contract revision (`contract`, "1.10.5") and its features (`features`, ["companion"]), when it says so.
 */
class RelayHealth
{
    /** A check this recent decides without asking again. */
    public const FRESH_SECONDS = 60;

    /**
     * The first contract whose relay takes a phone's token (V23-33): its own audience, `assist-relay-companion`, came in
     * 1.10.5, and a relay before it (1.10.4 included) refuses that audience at auth.
     */
    public const COMPANION_CONTRACT = '1.10.5';

    public const COMPANION_FEATURE = 'companion';

    /** At most this many features are kept from a report, each at most 32 characters. */
    private const MAX_FEATURES = 16;

    public const TIMEOUT_SECONDS = 3;

    /** The check's lock lasts at most this long: the probe's name lookup and its request, with room to spare. */
    private const LOCK_SECONDS = 10;

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * The last check of the relay set now, if it is under a minute old.
     *
     * @return array{ok: bool, host: string, version: ?string, contract: ?string, features: list<string>, ms: int, error: ?string, at: int}|null
     */
    public function recent(): ?array
    {
        $host = $this->host();
        $last = $host !== null ? self::last($host) : null;

        return $last !== null && (now()->getTimestamp() - $last['at']) < self::FRESH_SECONDS ? $last : null;
    }

    /**
     * The last check of [$host], however old (kept an hour), if any.
     *
     * @return array{ok: bool, host: string, version: ?string, contract: ?string, features: list<string>, ms: int, error: ?string, at: int}|null
     */
    private static function last(string $host): ?array
    {
        $last = Cache::get(self::key($host));
        if (! is_array($last)) {
            return null;
        }

        // A report kept before 1.10.5 names no contract and no features: read as none.
        return ['ok' => (bool) ($last['ok'] ?? false), 'host' => (string) ($last['host'] ?? $host), 'version' => is_string($last['version'] ?? null) ? $last['version'] : null,
            'contract' => self::contract($last['contract'] ?? null), 'features' => self::features($last['features'] ?? null), 'ms' => (int) ($last['ms'] ?? 0),
            'error' => is_string($last['error'] ?? null) ? $last['error'] : null, 'at' => (int) ($last['at'] ?? 0)];
    }

    /** True when the relay is set and answered its health check within the last minute (asking it now if needed). */
    public function healthy(): bool
    {
        if ($this->host() === null) {
            return false;
        }

        return ($this->recent() ?? $this->check())['ok'];
    }

    /**
     * True when the relay set now takes a phone's token (V23-33, docs/API_ASSIST.md 1.10.5): its last report, under a
     * minute old (asking it now if needed), is a passed check that lists the `companion` feature and, when it names a
     * contract, names 1.10.5 or newer (a 1.10.4 relay knows the phone's view yet refuses the phone's audience). Anything
     * else would refuse the phone's token, or not answer it: the phone hears so from the server instead.
     */
    public function offersCompanion(): bool
    {
        if ($this->host() === null) {
            return false;
        }
        $report = $this->recent() ?? $this->check();

        return $report['ok'] && in_array(self::COMPANION_FEATURE, $report['features'], true)
            && ($report['contract'] === null || version_compare($report['contract'], self::COMPANION_CONTRACT, '>='));
    }

    /**
     * Asks the relay now and remembers the answer. With no relay set: not ok, nothing asked. One request at a time asks
     * (a lock per relay host): on shared hosting every worker would otherwise ask once the minute runs out. A request
     * that finds another one asking reads the last report, however old, or with none, answers not ok (so a phone's token
     * is refused and a start says the relay is unavailable) without asking.
     *
     * @return array{ok: bool, host: string, version: ?string, contract: ?string, features: list<string>, ms: int, error: ?string, at: int}
     */
    public function check(): array
    {
        $host = $this->host();
        if ($host === null) {
            return ['ok' => false, 'host' => '', 'version' => null, 'contract' => null, 'features' => [], 'ms' => 0, 'error' => 'No relay address is set.', 'at' => now()->getTimestamp()];
        }
        if (! Cache::getStore() instanceof LockProvider) {
            return $this->record(['host' => $host, ...self::probe($host)]);
        }
        $lock = Cache::lock(self::lockKey($host), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return self::last($host) ?? ['ok' => false, 'host' => $host, 'version' => null, 'contract' => null, 'features' => [], 'ms' => 0,
                'error' => 'The relay is being checked.', 'at' => now()->getTimestamp()];
        }
        try {
            return $this->record(['host' => $host, ...self::probe($host)]);
        } finally {
            $lock->release();
        }
    }

    /** The lock one request holds while it asks [$host] (check()). */
    public static function lockKey(string $host): string
    {
        return 'assist.relay_health.checking.'.sha1($host);
    }

    /**
     * One health check of [$host], guarded against reaching anything inside the server's own network: the host is
     * resolved here, refused when any of its addresses is private, loopback, link-local or reserved, and the request
     * goes to the checked address only (pinned, no redirects).
     *
     * @return array{ok: bool, version: ?string, contract?: ?string, features?: list<string>, ms: int, error: ?string, at: int}
     */
    public static function probe(string $host): array
    {
        $started = microtime(true);
        $done = fn (bool $ok, ?string $version, ?string $error, array $knows = []): array => [
            'ok' => $ok, 'version' => $version, ...$knows, 'ms' => (int) round((microtime(true) - $started) * 1000), 'error' => $error, 'at' => now()->getTimestamp(),
        ];
        $addresses = self::resolve($host);
        if ($addresses === []) {
            return $done(false, null, 'The relay\'s address could not be found.');
        }
        foreach ($addresses as $ip) {
            if (! self::isPublic($ip)) {
                return $done(false, null, 'The relay\'s address points inside a private network; it must be a public server.');
            }
        }
        $ip = $addresses[0];
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::TIMEOUT_SECONDS)->acceptJson()
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:443:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)]]])
                ->get("https://{$host}/healthz");
            $ok = $response->status() === 200 && $response->json('status') === 'ok';
            $version = is_string($response->json('version')) ? mb_substr((string) $response->json('version'), 0, 40) : null;

            return $done($ok, $version, $ok ? null : "The relay answered HTTP {$response->status()}.",
                ['contract' => self::contract($response->json('contract')), 'features' => self::features($response->json('features'))]);
        } catch (Throwable) {
            return $done(false, null, 'The relay did not answer.');
        }
    }

    /** Resolves [$host] to its IPv4 and IPv6 addresses (tests replace this with $resolveUsing). */
    public static ?\Closure $resolveUsing = null;

    /** @return list<string> */
    public static function resolve(string $host): array
    {
        if (self::$resolveUsing !== null) {
            return array_values((self::$resolveUsing)($host));
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }

    /** True for a public unicast address: not private, loopback, link-local, unspecified or otherwise reserved. */
    public static function isPublic(string $ip): bool
    {
        // An IPv4 address carried in IPv6 is judged as that IPv4 address: mapped (::ffff:10.0.0.1), NAT64
        // (64:ff9b::/96, 64:ff9b::a00:1 or 64:ff9b::10.0.0.1) and 6to4 (2002::/16, the next 32 bits: 2002:0a00:0001::).
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m) === 1) {
            $ip = $m[1];
        } elseif (($embedded = self::embeddedIpv4($ip)) !== null) {
            $ip = $embedded;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && preg_match('/^(0\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|f[cd][0-9a-f]{2}:|fe[89ab][0-9a-f]:)/i', $ip) !== 1;
    }

    /**
     * The IPv4 address an IPv6 address carries, else null: mapped (::ffff:0:0/96, in any spelling, the hex form
     * ::ffff:a00:1 too), NAT64 (64:ff9b::/96 and the local-use 64:ff9b:1::/48, its last 32 bits), 6to4 (2002::/16, the
     * next 32 bits) and Teredo (2001::/32: the client's address is the last 32 bits, inverted).
     */
    private static function embeddedIpv4(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        $bytes = inet_pton($ip);
        if ($bytes === false || strlen($bytes) !== 16) {
            return null;
        }
        $v4 = fn (string $four): string => (string) inet_ntop($four);

        return match (true) {
            substr($bytes, 0, 12) === str_repeat("\x00", 10)."\xff\xff" => $v4(substr($bytes, 12, 4)),
            substr($bytes, 0, 12) === "\x00\x64\xff\x9b".str_repeat("\x00", 8) => $v4(substr($bytes, 12, 4)),
            substr($bytes, 0, 6) === "\x00\x64\xff\x9b\x00\x01" => $v4(substr($bytes, 12, 4)),
            substr($bytes, 0, 2) === "\x20\x02" => $v4(substr($bytes, 2, 4)),
            substr($bytes, 0, 4) === "\x20\x01\x00\x00" => $v4(substr($bytes, 12, 4) ^ "\xff\xff\xff\xff"),
            default => null,
        };
    }

    /** A contract revision as the relay names it ("1.10.5"), else null: anything else is read as none. */
    private static function contract(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $value) === 1 ? $value : null;
    }

    /**
     * The feature names a relay lists (["companion"]), short lowercase words only; anything else is read as none.
     *
     * @return list<string>
     */
    private static function features(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        $names = array_filter($value, fn (mixed $name): bool => is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) === 1);

        return array_slice(array_unique($names), 0, self::MAX_FEATURES);
    }

    /**
     * Remembers [$result] as the relay's latest check (also how tests say the relay is up or down).
     *
     * @param  array{ok: bool, host?: string, version?: ?string, contract?: mixed, features?: mixed, ms?: int, error?: ?string, at?: int}  $result
     * @return array{ok: bool, host: string, version: ?string, contract: ?string, features: list<string>, ms: int, error: ?string, at: int}
     */
    public function record(array $result): array
    {
        $host = $this->host() ?? '';
        $result = ['ok' => $result['ok'], 'host' => $host, 'version' => $result['version'] ?? null,
            'contract' => self::contract($result['contract'] ?? null), 'features' => self::features($result['features'] ?? null),
            'ms' => $result['ms'] ?? 0, 'error' => $result['error'] ?? null, 'at' => $result['at'] ?? now()->getTimestamp()];
        if ($host !== '') {
            Cache::put(self::key($host), $result, 3600);
        }

        return $result;
    }

    /** The relay host from the settings, or null when none (or not a host) is set. */
    public function host(): ?string
    {
        $url = RelayToken::url($this->settings->get('relay.url'));

        return $url === null ? null : (string) parse_url($url, PHP_URL_HOST);
    }

    private static function key(string $host): string
    {
        return 'assist.relay_health.'.sha1($host);
    }
}

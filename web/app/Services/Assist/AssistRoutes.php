<?php

declare(strict_types=1);

namespace App\Services\Assist;

/**
 * The route catalog (config `assist.routes`, V23-07): which model each kind of request runs on per Go deeper tier, as
 * the relay's routes do (services/assist-relay/config/relay.toml [routes] and [screen_help]). The server owns it: the
 * providers endpoint serves the relay its part (forRelay), the relay token allows the models of the plan's tiers
 * (models), and HTTP mode runs the same routes (lane).
 */
final class AssistRoutes
{
    /** The Go deeper tiers, lightest first. */
    public const TIERS = ['light', 'standard', 'best'];

    public const ROUTES = ['answer', 'rewrite', 'deeper', 'screen', 'screen_deeper'];

    /** The fields of one relay route (config.rs `Route`, which refuses any other). */
    private const RELAY_ROUTE = ['model', 'fallback', 'options', 'max_output_tokens', 'first_token_timeout_ms', 'stream', 'thinking_tokens'];

    /**
     * The Go deeper tiers a plan's [$modes] give, when the token names none (the relay's rule before V23-21's `tiers`
     * claim): Light always, Standard with `balanced`, Best with `deep`.
     *
     * @param  list<string>  $modes
     * @return list<string>
     */
    public static function tiers(array $modes): array
    {
        return array_values(array_filter([
            'light',
            in_array('balanced', $modes, true) ? 'standard' : null,
            in_array('deep', $modes, true) ? 'best' : null,
        ]));
    }

    /** The tier a mode stands for in the budget ladder: `deep` and `max` Best, `balanced` Standard, `fast` Light. */
    public static function modeTier(string $mode): string
    {
        return match ($mode) {
            'deep', 'max' => 'best',
            'balanced' => 'standard',
            default => 'light',
        };
    }

    /** @return array<string, mixed> */
    public static function route(string $route): array
    {
        return (array) config("assist.routes.{$route}", []);
    }

    /** [$route]'s model on [$tier] (its lighter tier's when this one names none). */
    public static function model(string $route, string $tier): string
    {
        $models = (array) (self::route($route)['models'] ?? []);
        $index = array_search($tier, self::TIERS, true);
        for ($i = $index === false ? 0 : (int) $index; $i >= 0; $i--) {
            if (is_string($models[self::TIERS[$i]] ?? null)) {
                return $models[self::TIERS[$i]];
            }
        }

        return (string) config('assist.modes.fast.primary', 'claude-haiku-5-5');
    }

    public static function fallback(string $route): ?string
    {
        $fallback = self::route($route)['fallback'] ?? null;

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    /** Whether [$route] shows a held model's words as they come (`hold_until_complete` false on the route). */
    public static function streams(string $route): bool
    {
        return (self::route($route)['hold_until_complete'] ?? null) === false;
    }

    /**
     * Every model the routes may use on [$tiers], with their fallbacks: what the relay token's `models` must allow.
     *
     * @param  list<string>  $tiers
     * @return list<string>
     */
    public static function models(array $tiers): array
    {
        $models = [];
        foreach (self::ROUTES as $route) {
            foreach ($tiers as $tier) {
                if (is_string(self::route($route)['models'][$tier] ?? null)) {
                    $models[] = self::model($route, $tier);
                }
            }
            if (self::fallback($route) !== null) {
                $models[] = self::fallback($route);
            }
        }

        return array_values(array_unique($models));
    }

    /**
     * The relay's `[routes]` (config.rs `RoutesConfig`), from the catalog: the answer route, Go deeper on Standard and
     * on Best, and the timing. `stream` is the route's `hold_until_complete: false`; `options` always an object, never
     * a list or a null (the relay reads it as a TOML table), and only the fields the relay knows.
     *
     * @return array<string, mixed>
     */
    public static function forRelay(): array
    {
        $timing = (array) config('assist.route_timing', []);

        return [
            'answer' => self::relayRoute('answer', 'light'),
            'deeper_standard' => self::relayRoute('deeper', 'standard'),
            'deeper_best' => self::relayRoute('deeper', 'best'),
            // Since launch: worked out from the answers' measured first words, or the admin's value (HedgeTiming).
            'hedge_after_ms' => app(HedgeTiming::class)->current()['ms'],
            'deeper_gap_ms' => (int) ($timing['deeper_gap_ms'] ?? 5000),
            'idle_refresh_secs' => (int) ($timing['idle_refresh_secs'] ?? 270),
            'deeper_refresh_secs' => (int) ($timing['deeper_refresh_secs'] ?? 3000),
        ];
    }

    /** @return array<string, mixed> */
    private static function relayRoute(string $route, string $tier): array
    {
        $spec = self::route($route);
        $options = array_filter((array) ($spec['options'] ?? []), fn (mixed $v): bool => is_scalar($v));
        $relay = [
            'model' => self::model($route, $tier),
            'fallback' => $route === 'deeper' ? null : self::fallback($route),
            'options' => (object) $options,
            'max_output_tokens' => (int) ($spec['max_output_tokens'] ?? 300),
            'first_token_timeout_ms' => isset($spec['first_token_timeout_ms']) ? (int) $spec['first_token_timeout_ms'] : null,
            'stream' => self::streams($route),
            'thinking_tokens' => (int) ($spec['thinking_tokens'] ?? 0),
        ];

        return array_intersect_key($relay, array_flip(self::RELAY_ROUTE));
    }

    /**
     * Whether a request with [$options] asks the provider to keep its cache for an hour (`cache_ttl`), not five minutes.
     *
     * @param  array<string, mixed>  $options
     */
    public static function cachesAnHour(array $options): bool
    {
        return ($options['cache_ttl'] ?? null) === '1h';
    }

    /**
     * How HTTP mode runs [$model] on [$route] (session.rs `lane`): the route's options on top of the model's own, its
     * first-token timeout, whether it streams a held model, and its room for thinking. The answer route keeps the
     * model's own options (a per-route effort would also go to the Groq fallback).
     *
     * @return array{options: array<string, mixed>, first_token_ms: int|null, stream: bool, thinking_tokens: int, beta: string|null, max_output_tokens: int}
     */
    public static function lane(string $route, string $model): array
    {
        $spec = self::route($route);
        $own = (array) (AssistModels::spec($model)['options'] ?? []);
        $heavier = $route === 'deeper' && $model !== self::model('answer', 'light');
        $options = $heavier ? [...$own, ...array_filter((array) ($spec['options'] ?? []), fn (mixed $v): bool => is_scalar($v))] : $own;

        return [
            'options' => $options,
            'first_token_ms' => $heavier && isset($spec['first_token_timeout_ms']) ? (int) $spec['first_token_timeout_ms'] : null,
            'stream' => self::streams($route),
            'thinking_tokens' => $heavier ? (int) ($spec['thinking_tokens'] ?? 0) : 0,
            'beta' => $heavier && is_string($spec['beta'] ?? null) && ($options['fallbacks'] ?? 'none') !== 'none' ? $spec['beta'] : null,
            'max_output_tokens' => (int) ($spec['max_output_tokens'] ?? 300),
        ];
    }
}

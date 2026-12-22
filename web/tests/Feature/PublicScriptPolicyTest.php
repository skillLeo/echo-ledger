<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Testing\TestResponse;

/*
| Pages outside the console (the website, shared and request links, error pages, the apps' sign-in approval, the
| connector's pages) allow scripts from this site, or inline ones carrying the answer's nonce: no other inline script,
| no eval. So nothing on them may need either: no inline script without the nonce, no onclick= handlers, no Alpine.
| The console keeps Filament's inline scripts and eval (its nonce comes after launch).
*/

/** The script-src of [$response]'s policy. */
function scriptSrcOf(TestResponse $response): string
{
    preg_match('/(?:^|;)\s*script-src([^;]*)/', (string) $response->headers->get('Content-Security-Policy'), $directive);

    return trim($directive[1] ?? '');
}

/** What on [$response]'s page the strict policy would block. */
function blockedOnPage(TestResponse $response): array
{
    $html = (string) $response->getContent();
    $nonce = preg_match("/'nonce-([A-Za-z0-9+\/=_-]+)'/", scriptSrcOf($response), $n) === 1 ? $n[1] : null;
    $blocked = [];
    preg_match_all('/<script\b[^>]*>/i', $html, $tags);
    foreach ($tags[0] as $tag) {
        if (! str_contains($tag, ' src=') && ($nonce === null || ! str_contains($tag, 'nonce="'.$nonce.'"'))) {
            $blocked[] = 'inline script: '.mb_substr($tag, 0, 60);
        }
    }
    if (preg_match_all('/<[a-z][^>]*\son[a-z]+\s*=/i', $html, $handlers) > 0) {
        $blocked[] = 'event handler: '.mb_substr($handlers[0][0], 0, 60);
    }
    if (preg_match('/\sx-(data|init|on:)|\s@click=|\swire:/', $html) === 1) {
        $blocked[] = 'Alpine or Livewire';
    }

    return $blocked;
}

it('runs every website page under the nonce-only policy, with nothing on it that the policy blocks', function (string $path) {
    $response = $this->get($path);

    expect($response->status())->toBeIn([200, 404])
        ->and(scriptSrcOf($response))->toMatch("/^'self' 'nonce-[A-Za-z0-9+\\/=_-]{16,}'$/")
        ->and(blockedOnPage($response))->toBe([]);
})->with(['/', '/about', '/contact', '/pricing', '/downloads', '/security', '/privacy', '/terms', '/refund', '/interview-coach', '/no-such-page']);

it('gives Pricing\'s currency switch the nonce, and each answer its own', function () {
    $first = $this->get('/pricing');
    $second = $this->get('/pricing');
    preg_match("/'nonce-([^']+)'/", scriptSrcOf($first), $nonce);

    expect((string) $first->getContent())->toContain('<script nonce="'.$nonce[1].'">')
        ->and(scriptSrcOf($second))->not->toBe(scriptSrcOf($first));
});

it('leaves the console its policy: Filament needs inline scripts and eval', function () {
    expect(scriptSrcOf($this->get('/app/login')))->toBe("'self' 'unsafe-inline' 'unsafe-eval'")
        ->and(SecurityHeaders::CONSOLE_CSP)->toContain("script-src 'self' 'unsafe-inline' 'unsafe-eval'");
});

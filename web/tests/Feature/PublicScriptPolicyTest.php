<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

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

/** What on [$response]'s page ([$html] when it is a file) the strict policy would block. */
function blockedOnPage(TestResponse $response, ?string $html = null): array
{
    $html ??= (string) $response->getContent();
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

it('prints the console\'s print pages under it: the button and the print dialog run with the nonce, no onclick=', function () {
    $admin = $this->signInAsAdmin();
    $this->isolatedStorage();
    $session = $this->sessionWithTranscript($admin, [
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2_000, 'text' => 'Hello there.'],
    ], ['title' => 'Kickoff', 'status' => SessionStatus::Completed]);

    $print = $this->get('/admin-export/transcripts/'.$session->finalTranscript->id.'/html?print=1')->assertOk();
    $pack = $this->get(route('admin.sessions.pack', ['session' => $session->id, 'format' => 'html']))->assertOk();
    $packHtml = (string) file_get_contents($pack->baseResponse->getFile()->getPathname());

    foreach ([[$print, null, (string) $print->getContent()], [$pack, $packHtml, $packHtml]] as [$response, $file, $html]) {
        expect(scriptSrcOf($response))->toMatch("/^'self' 'nonce-[A-Za-z0-9+\\/=_-]{16,}'$/")
            ->and(blockedOnPage($response, $file))->toBe([])
            ->and($html)->toContain('data-print-button')->toContain('window.print()');
    }
    // The print page opens the print dialog by itself; the pack only on its button.
    expect((string) $print->getContent())->toContain('addEventListener("load"')
        ->and($packHtml)->not->toContain('addEventListener("load"');
});

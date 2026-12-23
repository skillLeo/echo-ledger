<?php

declare(strict_types=1);

use App\Providers\ConnectorServiceProvider;

/*
 * The "Allow … to read your recordings?" page in the console's language (BW-16, the page's words; the route's
 * language is set where the page is served). Its names, address and hosts stay as they are, each kept in its own
 * direction; the way to disconnect names Settings as it is today.
 */

/** The consent page for Claude, as it is drawn in [$language], without the direction marks around values. */
function consentPage(string $language): string
{
    app()->setLocale($language);
    $html = view('auth.connector-consent', [
        'name' => 'Claude', 'email' => 'ayesha@example.test', 'workspace' => 'Qureshi Textiles',
        'scopes' => [ConnectorServiceProvider::SCOPE_DESCRIPTION], 'hosts' => ['claude.ai'], 'authToken' => 'token',
    ])->render();
    app()->setLocale('en');

    // Without the invisible direction marks Urdu puts around names and numbers.
    return (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', html_entity_decode($html, ENT_QUOTES));
}

it('words the Allow page in Urdu, keeping the app, the address and the host as they are', function () {
    $html = consentPage('ur');

    expect($html)->toContain('<h1>Claude کو آپ کی EchoLedger ریکارڈنگز پڑھنے کی اجازت دیں؟</h1>')
        ->toContain('<bdi>ayesha@example.test</bdi>')->toContain('<bdi>claude.ai</bdi>')
        ->toContain('>اجازت دیں</button>')->toContain('>منسوخ کریں</button>')
        ->toContain('یہ صرف پڑھ سکتی ہے')
        ->not->toContain('Allow Claude')->not->toContain('will read as')->not->toContain('Nothing of other people')
        ->not->toContain('After you choose')->not->toContain('Allow only if')->not->toContain('Not you?')
        ->not->toContain('It can only read');
});

it('keeps the English words, and names Settings as it is today for disconnecting', function () {
    $html = consentPage('en');

    expect($html)->toContain('<h1>Allow Claude to read your EchoLedger recordings?</h1>')
        ->toContain('<strong>Claude</strong> will read as <strong><bdi>ayesha@example.test</bdi></strong> in <strong>Qureshi Textiles</strong>:')
        ->toContain('Nothing of other people, unless they sent it to you.')
        ->toContain('It can only read: it cannot record, change, share or delete anything.')
        ->toContain('Settings › Devices › Ask an AI assistant')->not->toContain('Account → Devices → Connected apps')
        ->toContain('>Allow</button>')->toContain('Not you? Use another account');
});

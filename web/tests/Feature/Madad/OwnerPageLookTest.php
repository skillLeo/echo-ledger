<?php

declare(strict_types=1);

require_once __DIR__.'/Support/sign_world.php';

/*
| How the owner's pages of an agreement look: the steps at the top and the form to sign. The places are measured in a browser;
| here stand the rules that make them. Invented people and words only, and no email goes out.
*/

beforeEach(fn () => signOpen());

it('keeps the number of a step round, however long the words beside it are', function (string $language): void {
    $w = signWorld();
    ['agreement' => $id] = signSent($w);
    // Waiting for the signature, and waiting for the answer: two pages with a style of their own each.
    foreach (["/madad/pages/{$id}/sign", "/madad/pages/{$w['page']}/answer"] as $at) {
        $html = (string) test()->actingAs($w['user'])->followingRedirects()->get("{$at}?lang={$language}")->assertOk()->getContent();
        expect($html)->toContain('class="steps"')->toMatch('/\.steps i \{ flex: none; display: grid; place-content: center; width: 28px; height: 28px;/');
    }
    expect((string) file_get_contents(resource_path('views/madad/send/look.blade.php')))->toContain('.steps i { flex: none; ');
})->with(['en', 'ar', 'ur']);

it('lets the company and the city start at the same height', function (): void {
    $html = (string) signGet(signWorld())->assertOk()->getContent();
    // Only the first question of the card stands closer to its title, never the first one of a pair inside it.
    expect($html)->toContain('.who2 > .ask:first-of-type {')->not->toContain('.who2 .ask:first-of-type')->toContain('<div class="pair">');
});

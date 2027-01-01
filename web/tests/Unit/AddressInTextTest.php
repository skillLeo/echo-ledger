<?php

declare(strict_types=1);

use App\Support\EmailAddress;
use App\Support\WebAddresses;

// What is taken out of a text, or deleted, because it names an address: that address only, and wherever it stands.

it('finds an address only where the whole of it stands', function (string $text, bool $there) {
    expect(preg_match(EmailAddress::whole('ali@example.test'), $text))->toBe($there ? 1 : 0);
})->with([
    'alone' => ['ali@example.test', true],
    'at the end of a sentence' => ['Write to ali@example.test.', true],
    'in other letters' => ['<Ali@Example.Test>: no such user', true],
    'as the queue writes it' => ['s:7:"address";s:16:"ali@example.test";', true],
    'as the queue writes it in a payload' => ['s:16:\"ali@example.test\"', true],
    'the end of a longer name' => ['kali@example.test', false],
    'after a dot' => ['h.ali@example.test', false],
    'after a plus' => ['h+ali@example.test', false],
    'after a letter that is not English' => ['éali@example.test', false],
    'the start of a longer domain' => ['ali@example.test.pk', false],
    'the start of a longer ending' => ['ali@example.testing', false],
    'a longer part of the domain' => ['ali@example.test-home.pk', false],
    'an ending that goes on in other letters' => ['ali@example.testé', false],
]);

it('takes a sign of the address for itself, not for any letter', function () {
    expect(preg_match(EmailAddress::whole('a.b+c@example.test'), 'aXb+c@example.test'))->toBe(0)
        ->and(preg_match(EmailAddress::whole('a.b+c@example.test'), 'to a.b+c@example.test'))->toBe(1);
});

it('reads an address again that a mail wrote so that no app links it', function (string $text) {
    $written = WebAddresses::unlinked($text);

    expect($written)->not->toBe($text)->and(WebAddresses::asTyped($written))->toBe($text);
})->with(['Ali (ali@example.test) cancelled their request.', 'See https://echoledger.test/app and www.example.test/x.', 'ali@uni.edu.pk']);

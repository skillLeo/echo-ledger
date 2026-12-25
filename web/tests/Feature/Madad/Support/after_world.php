<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientFact;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/pack_world.php';

/*
| The story of pack_world.php with one call more, on 25 December at ten in Riyadh: a yes to a price that waits, a promise
| of ours, one of theirs, a number and a name. For the page after a call and the answers to what is on it.
*/

/** @return array<string, mixed> the story, with `after` (the call) and its facts in `heard` */
function afterStory(): array
{
    $story = packStory();
    packDoor();
    ['file' => $file, 'topics' => $topics] = $story;
    $call = packCall($file, '2026-12-25 10:00:00');
    $heard = [
        'pages' => packSaid($call, packTopic($file, 'pages', 'quantity', ['en' => 'Pages']), 60_000, 'Twelve pages in all.', ['value' => ['kind' => 'number', 'value' => 12]]),
        'website' => packWaits($call, $topics['website'], 120_000, 'Then the website for six thousand.', 6000),
        'contact' => packSaid($call, packTopic($file, 'contact', 'person', ['en' => 'Contact']), 180_000, 'Sara signs for us.'),
        'contract' => packSaid($call, packTopic($file, 'contract', 'promise', ['en' => 'Contract']), 240_000, 'I will send the contract on Monday.', ['said_by' => 'me', 'speaker' => 'Me', 'value' => ['kind' => 'day', 'value' => 'monday', 'due' => '2026-12-28']]),
        'photos' => packSaid($call, packTopic($file, 'photos', 'promise', ['en' => 'Photos']), 300_000, 'The photos, soon.'),
    ];

    return [...$story, 'after' => $call, 'heard' => $heard];
}

/**
 * A price they said yes to in [$call] after we named it; nobody read it back.
 *
 * @param  array<string, mixed>  $fact
 */
function packWaits(CaptureSession $call, mixed $topic, int $ms, string $quote, int|float $amount, array $fact = []): ClientFact
{
    return packDeal($call, $topic, $ms, $quote, $amount, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null, 'said_by' => 'me', 'speaker' => 'Me',
        'value' => ['kind' => 'amount', 'value' => $amount, 'unit' => 'SAR'], 'answer' => ['segment_index' => 1, 'said_by' => 'them', 'quote' => 'Yes, fine.', 'start_ms' => $ms + 4000, 'end_ms' => $ms + 5500], ...$fact]);
}

/** What the person's own app gets for the page after [$call]. */
function afterAsk(array $story, ?string $call = null): TestResponse
{
    return test()->api(Fx::token(Fx::device($story['user'])))->getJson('/api/madad/calls/'.($call ?? $story['after']->id).'/after');
}

/** @param  array<string, mixed>  $body */
function factAnswer(array $story, string $fact, array $body): TestResponse
{
    return test()->api(Fx::token(Fx::device($story['user'])))->postJson("/api/madad/facts/{$fact}/answer", $body);
}

/** @param  array<string, mixed>  $body */
function topicAnswer(array $story, string $topic, array $body): TestResponse
{
    return test()->api(Fx::token(Fx::device($story['user'])))->postJson("/api/madad/topics/{$topic}/answer", $body);
}

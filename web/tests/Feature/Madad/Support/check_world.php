<?php

declare(strict_types=1);

use App\Models\ClientAgreement;
use App\Models\ClientPageDraft;
use App\Services\Madad\Checking\OwnerWork;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/draft_world.php';
require_once __DIR__.'/page_world.php';

/*
| For the tests of "What now?" and "Check" (App\Services\Madad\Checking): a call whose page is prepared, with lines as PageLines
| makes them. The words that must never leave stand in capitals, so a test can look for them. Invented people and prices only.
*/

/** What only the owner may see. */
const CHECK_SECRETS = ['SECRETQUOTE', 'SECRETLEFTOUT', 'SECRETPRIVATE', '754321', '755999', 'ask they said', 'ask only one', 'stop '];

/** @return array<string, mixed> one line of a prepared page */
function checkLine(string $id, array $with = []): array
{
    return [...['id' => $id, 'group' => 'price_dates', 'who' => null, 'topic' => null, 'label' => ['en' => 'Website'], 'text' => [], 'value' => ['money' => 500000, 'unit' => 'SAR'], 'note' => [], 'asks' => [],
        'options' => [], 'proof' => [['s0', 'SECRETQUOTE the website is five thousand']], 'start_ms' => 754321, 'end_ms' => 755999, 'fact' => null], ...$with];
}

/** @return array<string, mixed> a task of [$who] */
function checkTask(string $id, array $with = []): array
{
    return checkLine($id, ['group' => 'tasks', 'who' => 'me', 'label' => [], 'text' => ['en' => 'Sends the photos'], 'value' => [], ...$with]);
}

/**
 * A call with a page in preparation.
 *
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $body
 * @param  array<string, mixed>  $row
 */
function checkWorld(array $lines, array $body = [], array $row = [], array $call = ['caller_name' => 'James Miller', 'caller_source' => 'phone']): array
{
    $w = draftCall(call: $call);
    $w['draft'] = ClientPageDraft::query()->forceCreate(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id,
        'state' => 'ready', 'languages' => 'en', 'wanted_at' => now(),
        'body' => ['lines' => $lines, 'left_out' => [], 'not_said' => [], 'now' => ['confirm', 'price or date'], 'changed' => [], ...$body], ...$row]);
    $w['at'] = '/madad/calls/'.$w['session']->id.'/page';

    return $w;
}

/** "Check" as its owner opens it. */
function checkOpen(array $w, string $rest = ''): TestResponse
{
    return test()->actingAs($w['user'])->get($w['at'].'/check'.$rest);
}

/** One press on "Check". */
function checkPress(array $w, string $do, string $id = '', array $with = []): TestResponse
{
    return test()->actingAs($w['user'])->post($w['at'].'/change', ['do' => $do, 'id' => $id, ...$with]);
}

/** "Next: send", with what the opened page says it shows. */
function checkNext(array $w, ?string $seen = null): TestResponse
{
    $seen ??= Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) checkOpen($w)->getContent());

    return test()->actingAs($w['user'])->post($w['at'].'/next', ['seen' => $seen]);
}

/** @return array<string, mixed> what the owner did with it, as it is saved */
function checkDid(array $w): array
{
    return OwnerWork::of($w['draft']->id);
}

/** @return array<string, mixed>|null the page that was made of it */
function checkMade(array $w): ?array
{
    $id = checkDid($w)['page']['id'] ?? null;

    return $id === null ? null : ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->page($id)?->body();
}

function checkPages(): int
{
    return ClientAgreement::query()->withoutGlobalScopes()->count();
}

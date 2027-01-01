<?php

declare(strict_types=1);

/*
 * The AI company's side of a request, for `php -S` (Tests\Support\PretendAi\PretendAi starts it): it answers every
 * POST /v1/messages by the word in the file `says` of its folder (PRETEND_AI_DIR), and writes one line per request to
 * `asked`: the model, and `stream` or `whole`. Nothing here is a real account, a key is never looked at.
 */

$dir = (string) getenv('PRETEND_AI_DIR');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    echo 'ready';

    return;
}
/** @var array<string, mixed> $asked */
$asked = (array) json_decode((string) file_get_contents('php://input'), true);
$stream = ($asked['stream'] ?? false) === true;
file_put_contents($dir.'/asked', ($asked['model'] ?? '?').' '.($stream ? 'stream' : 'whole')."\n", FILE_APPEND | LOCK_EX);

$says = trim((string) file_get_contents($dir.'/says'));
// A company that hangs. Not for ever, so that a limit that does not hold is a red test and not one that never ends.
$silence = 8;
if ($says === 'hangs') { // It takes the question and says nothing, not even that it heard it.
    sleep($silence);

    return;
}
$stops = static function () use ($silence): void { // It is silent in the middle of its answer.
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
    sleep($silence);
};

// Each way the company says that the account gets no more answers, as its documentation words them (January 2027).
[$status, $error] = match ($says) {
    'no_credit' => [400, ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.']],
    'billing' => [402, ['type' => 'billing_error', 'message' => 'There is an issue with your billing or payment information.']],
    'own_limit' => [400, ['type' => 'invalid_request_error', 'message' => 'You have reached your specified API usage limits. You will regain access on 2027-02-01 at 00:00 UTC.']],
    'tier_limit' => [429, ['type' => 'rate_limit_error', 'message' => 'You have reached your API usage limits: your organization has crossed its monthly API usage threshold.', 'details' => ['error_code' => 'enforced_spend_limit_reached']]],
    // A mistake in the request itself: it must not look like an empty account.
    'bad_request' => [400, ['type' => 'invalid_request_error', 'message' => 'messages.0.content: Input should be a valid list']],
    'broken' => [500, ['type' => 'api_error', 'message' => 'Internal server error']],
    default => [200, null],
};
header('Content-Type: application/json');
if ($error !== null) {
    http_response_code($status);
    echo json_encode(['type' => 'error', 'error' => $error, 'request_id' => 'req_pretend']);

    return;
}

/** The smallest value that fits [$schema]. */
$fit = function (array $schema) use (&$fit): mixed {
    return match (true) {
        isset($schema['enum']) => $schema['enum'][0],
        ($schema['type'] ?? '') === 'object' => array_map($fit, (array) ($schema['properties'] ?? [])),
        ($schema['type'] ?? '') === 'array' => [],
        ($schema['type'] ?? '') === 'integer', ($schema['type'] ?? '') === 'number' => 0,
        ($schema['type'] ?? '') === 'boolean' => false,
        default => 'Pretend words',
    };
};
$schema = $asked['output_config']['format']['schema'] ?? null;
$text = is_array($schema) ? (string) json_encode($fit($schema)) : 'Say that the invoice comes tomorrow.';
$usage = ['input_tokens' => 100, 'output_tokens' => 10, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0];
$message = ['id' => 'msg_pretend', 'type' => 'message', 'role' => 'assistant', 'model' => $asked['model'] ?? 'claude-haiku-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
    'content' => [['type' => 'text', 'text' => $text]], 'usage' => $usage];
if (! $stream) {
    $whole = (string) json_encode($message);
    echo $says === 'stops' ? substr($whole, 0, intdiv(strlen($whole), 2)) : $whole;
    $says === 'stops' && $stops();

    return;
}
header('Content-Type: text/event-stream');
foreach ([
    ['type' => 'message_start', 'message' => [...$message, 'content' => [], 'stop_reason' => null]],
    ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
    ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
    ['type' => 'content_block_stop', 'index' => 0],
    ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => $usage],
    ['type' => 'message_stop'],
] as $event) {
    echo 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n";
    if ($says === 'stops' && $event['type'] === 'content_block_delta') {
        $stops();

        return;
    }
}

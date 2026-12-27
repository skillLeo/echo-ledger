<?php

declare(strict_types=1);

/*
| A pretend company for RealAnswersTest, started with `php -S`: it answers every question with no facts, and writes down what came: the
| header with the key and the size of the room for the answer.
*/

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/claude_says.php';

$question = json_decode((string) file_get_contents('php://input'), true);
file_put_contents((string) getenv('PRETEND_SEEN'), json_encode([$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '', $question['max_tokens'], $question['model']])."\n", FILE_APPEND);
header('Content-Type: text/event-stream');
echo claudeAnswer(claudeFacts([], []))->getBody();

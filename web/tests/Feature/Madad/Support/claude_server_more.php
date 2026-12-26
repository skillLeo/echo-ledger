<?php

declare(strict_types=1);

/*
| A pretend company for RealAnswersMoreTest, started with `php -S`. It writes down what came, and answers each kind of question of
| tools/madad-facts/more.php in the way it is asked: sentences for the page before a call and the numbers of a page all at once, the
| facts of a paper word by word. All of it is made up.
*/

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/claude_says.php';

$question = json_decode((string) file_get_contents('php://input'), true);
file_put_contents((string) getenv('PRETEND_SEEN'), json_encode([$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '', $question['model'], strlen((string) json_encode($question))])."\n", FILE_APPEND);
$form = array_key_first($question['output_config']['format']['schema']['properties'] ?? []);
if (($question['stream'] ?? false) === true) {
    header('Content-Type: text/event-stream');
    echo claudeAnswer(claudeFacts([['P1:L2', '5,000 riyals per month', 'price', 'N1']], ['N1' => 'website']))->getBody();

    return;
}
$says = $form === 'pages' ? ['pages' => [['page' => 1, 'numbers' => ['5,000'], 'orders' => false]]] : ['sentences' => [
    ['n' => 0, 'en' => 'We agreed on 5,000 riyals plus tax for the website, is that still right?', 'ar' => 'اتفقنا على 5,000 ريال زائد الضريبة للموقع، هل ما زال هذا صحيحًا؟', 'ur' => 'ہم نے ویب سائٹ کے لیے 5,000 ریال پلس ٹیکس طے کیے تھے، کیا یہ اب بھی ٹھیک ہے؟'],
    // Another day than the point has: the check lets it fall.
    ['n' => 1, 'en' => 'Will the logo payment come by 29 December?', 'ar' => 'هل ستصل دفعة الشعار قبل 29 ديسمبر؟', 'ur' => 'کیا لوگو کی ادائیگی 29 دسمبر تک آ جائے گی؟'],
]];
header('Content-Type: application/json');
echo json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $question['model'], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
    'content' => [['type' => 'text', 'text' => json_encode($says, JSON_UNESCAPED_UNICODE)]],
    'usage' => ['input_tokens' => 1000, 'output_tokens' => 500, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]], JSON_UNESCAPED_UNICODE);

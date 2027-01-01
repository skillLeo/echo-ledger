<?php

declare(strict_types=1);

/*
 * The AI company where `php -S` is too polite (router.php): it sends what no web server would. One question after the other, as
 * they come, each on its own connection. What it does stands in the file `says` of its folder (PRETEND_AI_DIR):
 *
 *   pieces      the head of its answer comes line by line, and never to its end
 *   fades       its answer is alive for not quite two seconds, and then silent
 *   breaks_off  it hangs up in the middle of its answer, behind a whole word
 *   elsewhere   it sends each question on to itself, after half a second
 *   slow_no     it says after half a second that it has no room
 *
 * Nothing goes on for ever: a limit that does not hold is a red test and not one that never ends.
 */

$dir = (string) getenv('PRETEND_AI_DIR');
$server = stream_socket_server("tcp://127.0.0.1:{$argv[1]}") ?: exit(1);
$parent = posix_getppid();

while (posix_getppid() === $parent) { // ends with the test that started it
    $app = @stream_socket_accept($server, 1);
    if ($app === false) {
        continue;
    }
    $got = '';
    while (! str_contains($got, "\r\n\r\n") && ! feof($app)) {
        $got .= fread($app, 65536);
    }
    [$head, $body] = [...explode("\r\n\r\n", $got, 2), ''];
    if (! str_starts_with($head, 'POST')) {
        fwrite($app, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nready");
        fclose($app);

        continue;
    }
    for ($length = preg_match('/^Content-Length: (\d+)/mi', $head, $m) === 1 ? (int) $m[1] : 0; strlen($body) < $length && ! feof($app);) {
        $body .= fread($app, 65536);
    }
    $asked = (array) json_decode($body, true);
    file_put_contents($dir.'/asked', ($asked['model'] ?? '?').' '.(($asked['stream'] ?? false) === true ? 'stream' : 'whole')."\n", FILE_APPEND | LOCK_EX);

    stream_set_blocking($app, false);
    /** Sends [$bytes] again and again for [$seconds], while somebody is there. */
    $drips = static function (string $bytes, float $seconds, int $everyMs = 200) use ($app): void {
        for ($until = microtime(true) + $seconds; microtime(true) < $until && ! feof($app); usleep($everyMs * 1000)) {
            $bytes === '' || @fwrite($app, $bytes);
            fread($app, 1024);
        }
    };
    switch (trim((string) file_get_contents($dir.'/says'))) {
        case 'pieces':
            fwrite($app, "HTTP/1.1 200 OK\r\n");
            $drips("X-Wait: yes\r\n", 8);
            break;
        case 'fades':
            fwrite($app, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
            $drips("event: ping\ndata: {\"type\": \"ping\"}\n\n", 1.8);
            $drips('', 8);
            break;
        case 'breaks_off':
            $events = '';
            foreach ([
                ['type' => 'message_start', 'message' => ['id' => 'msg_pretend', 'type' => 'message', 'role' => 'assistant', 'model' => $asked['model'] ?? '?', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'It costs']],
            ] as $event) {
                $events .= 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n";
            }
            fwrite($app, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nContent-Length: 5000\r\nConnection: close\r\n\r\n");
            usleep(200_000);
            fwrite($app, $events);
            break;
        case 'elsewhere':
            usleep(500_000);
            fwrite($app, "HTTP/1.1 307 Temporary Redirect\r\nLocation: http://127.0.0.1:{$argv[1]}/v1/messages?again\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            break;
        case 'slow_no':
            usleep(500_000);
            $says = '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}';
            fwrite($app, "HTTP/1.1 529 Overloaded\r\nContent-Type: application/json\r\nContent-Length: ".strlen($says)."\r\nConnection: close\r\n\r\n".$says);
            break;
    }
    fclose($app);
}

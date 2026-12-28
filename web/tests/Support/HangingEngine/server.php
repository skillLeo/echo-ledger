<?php

declare(strict_types=1);

/*
 * A speech company that takes the sound and then goes wrong, on this computer only (HangingEngine.php starts it).
 * What it does stands in the file `does`, one word for each request, the last one for all that follow:
 *
 *   never      takes everything and never answers
 *   drip       answers with one byte every [drip] seconds
 *   dies       breaks off in the middle of its answer
 *   answers    a whole answer
 *   late:N     a whole answer after N seconds
 *   deaf       does not read what it is sent
 *
 * One request after the other, as the app sends them. `asked` gets one line for each request.
 */

[, $dir, $drip] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $why) ?: exit(1);
file_put_contents($dir.'/port.new', substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename($dir.'/port.new', $dir.'/port');
$parent = posix_getppid();
$asked = 0;

/** Waits until the app has hung up. */
$untilGone = function ($app): void {
    stream_set_blocking($app, false);
    while (! feof($app)) {
        fread($app, 65536);
        usleep(20_000);
    }
};

while (posix_getppid() === $parent) { // ends with the test that started it
    $app = @stream_socket_accept($server, 1);
    if ($app === false) {
        continue;
    }
    $plan = explode(' ', trim((string) file_get_contents($dir.'/does')));
    $does = $plan[min($asked, count($plan) - 1)];
    $asked++;
    file_put_contents($dir.'/asked', microtime(true).' '.$does."\n", FILE_APPEND);
    if ($does === 'deaf') {
        while (posix_getppid() === $parent && ! is_file($dir.'/hung-up')) {
            usleep(20_000);
        }
        fclose($app);

        continue;
    }

    $got = '';
    while (! str_contains($got, "\r\n\r\n") && ! feof($app)) {
        $got .= fread($app, 65536);
    }
    [$head, $body] = [...explode("\r\n\r\n", $got, 2), ''];
    if (stripos($head, 'Expect: 100-continue') !== false) {
        fwrite($app, "HTTP/1.1 100 Continue\r\n\r\n");
    }
    $length = preg_match('/^Content-Length: (\d+)/mi', $head, $m) === 1 ? (int) $m[1] : null;
    $chunked = $length === null && stripos($head, 'Transfer-Encoding: chunked') !== false;
    while (! feof($app) && ($length !== null ? strlen($body) < $length : $chunked && ! str_ends_with($body, "0\r\n\r\n"))) {
        $body .= fread($app, 65536);
    }

    $answer = (string) file_get_contents($dir.'/answer');
    $start = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n";
    if ($does === 'never') {
        $untilGone($app);
    } elseif ($does === 'drip') {
        fwrite($app, $start);
        stream_set_blocking($app, false);
        for ($i = 0; $i < strlen($answer) && ! feof($app); $i++) {
            if (@fwrite($app, $answer[$i]) === false) {
                break;
            }
            for ($until = microtime(true) + (float) $drip; microtime(true) < $until && ! feof($app);) {
                fread($app, 1024);
                usleep(20_000);
            }
        }
    } elseif ($does === 'dies') {
        fwrite($app, $start.substr($answer, 0, intdiv(strlen($answer), 2)));
    } else {
        usleep((int) (1_000_000 * (float) (explode(':', $does)[1] ?? 0)));
        @fwrite($app, $start.$answer);
    }
    fclose($app);
}

<?php

declare(strict_types=1);

/*
 * A relay on this computer only (PretendRelay.php starts it), which all connections meet at the same time, as the real one.
 * What it does stands in the file `does`, one word for each connection, the last one for all that follow:
 *
 *   silent     takes the connection and never says a word, as when packets get lost
 *   hears      takes the question too, and never answers
 *   answers    the answer of a relay that is up
 *   starting   answers that it is not ready
 *   strange    answers ok, with a contract and features that are none
 *   502, 302   answers with that error, or leads elsewhere
 *   words      answers in no language the app knows
 *   half       breaks off in the middle of its answer
 *   another    answers as one that is up, but with the certificate of another host
 *   hangs-up   ends the connection without a word
 *
 * "answers@1.7" does it 1.7 seconds after the connection came, and is silent until then. `came` gets one line for each
 * connection: its word and the port the app asked from.
 */

[, $dir] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $why) ?: exit(1);
file_put_contents($dir.'/port.new', substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename($dir.'/port.new', $dir.'/port');
$parent = posix_getppid();

$ok = '{"status":"ok","version":"1.0.3","contract":"1.11.0","features":["companion"]}';
$answer = fn (string $status, string $body, ?int $length = null): string => "HTTP/1.1 {$status}\r\nContent-Type: application/json\r\n"
    .'Content-Length: '.($length ?? strlen($body))."\r\nConnection: close\r\n\r\n".$body;
$answers = [
    'answers' => $answer('200 OK', $ok),
    'another' => $answer('200 OK', $ok),
    'starting' => $answer('200 OK', '{"status":"starting","version":"1.0.3"}'),
    'strange' => $answer('200 OK', '{"status":"ok","version":"1.0.3","contract":"the newest","features":"all"}'),
    '502' => $answer('502 Bad Gateway', '<html>Bad gateway</html>'),
    '302' => $answer("302 Found\r\nLocation: https://relay.example.com/elsewhere", ''),
    'words' => "Good morning.\r\n\r\n",
    'half' => $answer('200 OK', substr($ok, 0, 30), strlen($ok)),
];

/** One connection to its end. It goes on at each `yield` when its turn comes again, so none waits for another. */
$talk = function ($app, string $word) use ($dir, $answers): Generator {
    [$does, $after] = [...explode('@', $word), '0'];
    for ($until = microtime(true) + (float) $after; microtime(true) < $until;) {
        yield;
    }
    // feof() would wait for the app's next word, and hold up all other connections.
    $gone = fn (): bool => stream_get_meta_data($app)['eof'];
    if ($does !== 'silent' && $does !== 'hangs-up') {
        stream_context_set_option($app, 'ssl', 'local_cert', $dir.($does === 'another' ? '/another.pem' : '/relay.pem'));
        while (($secured = @stream_socket_enable_crypto($app, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) === 0) {
            yield;
        }
        $asked = '';
        while ($secured && ! str_contains($asked, "\r\n\r\n") && ! $gone()) {
            $asked .= @fread($app, 65536);
            yield;
        }
        @fwrite($app, $answers[$does] ?? '');
    }
    while (($does === 'silent' || $does === 'hears') && ! $gone()) {
        @fread($app, 65536);
        yield;
    }
    fclose($app);
};

$talks = [];
$came = 0;
while (posix_getppid() === $parent) { // ends with the test that started it
    while (($app = @stream_socket_accept($server, 0)) !== false) {
        stream_set_blocking($app, false);
        $plan = explode(' ', trim((string) file_get_contents($dir.'/does')));
        $word = $plan[min($came++, count($plan) - 1)];
        file_put_contents($dir.'/came', $word.' '.substr(strrchr((string) stream_socket_get_name($app, true), ':'), 1)."\n", FILE_APPEND);
        $talks[] = $talk($app, $word);
    }
    foreach ($talks as $i => $one) {
        $one->valid() ? $one->next() : null;
        if (! $one->valid()) {
            unset($talks[$i]);
        }
    }
    usleep(5_000);
}

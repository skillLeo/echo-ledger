<?php

declare(strict_types=1);

/*
 * A mail server on this computer only (PretendMailServer.php starts it). It keeps no mail and passes none on. What it does
 * stands in the file `does`, read anew at each word it is told:
 *
 *   takes          lets everybody in and takes every mail
 *   refuses        does not let anybody in: 535
 *   drops          hangs up as soon as it was told the password (it asks for the name and the password one by one)
 *   silent         takes the call and never says a word
 *   slow           takes every mail, with nine tenths of a second before each answer
 *   busy           hangs up at once, also on who is connected already: 421
 *   plain          has no encryption to offer
 *   sender         lets you in, and does not take the sender's address: 550
 *   sender-late    the same, said only when it hears the recipient: 553
 *   locked         lets you in, and wants a sign-in for the mail all the same: 530
 *   tls-first      lets you in, and wants encryption before the mail: 530
 *   nobody:N       does not know the recipient: N is the number that it says
 *   limit          lets you in, and takes no mail to anybody: too many for today, 550
 *   words          does not like what the mail says: 554
 *
 * `asked` gets one word for each thing it was asked, never what came with it. Every answer that is a no has SAYS in it.
 */

[, $dir, $says] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $why) ?: exit(1);
file_put_contents($dir.'/port.new', substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename($dir.'/port.new', $dir.'/port');
$parent = posix_getppid();

$does = static fn (): string => trim((string) file_get_contents($dir.'/does'));
$note = static function (string $word) use ($dir): void {
    file_put_contents($dir.'/asked', $word."\n", FILE_APPEND);
};

/** @var array<int, array{app: resource, got: string, mail: bool, login: int}> $apps who is connected, and where each one is */
$apps = [];

while (posix_getppid() === $parent) { // ends with the test that started it
    $read = [$server, ...array_column($apps, 'app')];
    $write = $except = null;
    if (! @stream_select($read, $write, $except, 0, 50_000)) {
        continue;
    }
    foreach ($read as $one) {
        if ($one === $server) {
            $app = stream_socket_accept($server, 0);
            if ($app !== false) {
                $note('CONNECT');
                $apps[(int) $app] = ['app' => $app, 'got' => '', 'mail' => false, 'login' => 0];
                $does() === 'slow' && usleep(900_000);
                match ($does()) {
                    'silent' => null,
                    'busy' => fwrite($app, "421 {$says}\r\n"),
                    default => fwrite($app, "220 pretend ready\r\n"),
                };
            }

            continue;
        }
        $id = (int) $one;
        $got = fread($one, 65536);
        if ($got === false || $got === '') {
            fclose($one);
            unset($apps[$id]);

            continue;
        }
        $apps[$id]['got'] .= $got;
        while (isset($apps[$id]) && ($end = strpos($apps[$id]['got'], "\r\n")) !== false) {
            $line = substr($apps[$id]['got'], 0, $end);
            $apps[$id]['got'] = substr($apps[$id]['got'], $end + 2);
            $now = $does();
            if ($now === 'silent') {
                continue;
            }
            if ($now === 'busy') {
                fwrite($one, "421 {$says}\r\n");
                fclose($one);
                unset($apps[$id]);

                continue;
            }
            if ($now === 'slow' && (! $apps[$id]['mail'] || $line === '.')) {
                usleep(900_000);
            }
            if ($apps[$id]['mail']) {
                if ($line === '.') {
                    $apps[$id]['mail'] = false;
                    $note($now === 'words' ? 'REFUSED' : 'TAKEN');
                    fwrite($one, $now === 'words' ? "554 5.7.1 {$says}\r\n" : "250 2.0.0 Ok: queued as 4F2A\r\n");
                }

                continue;
            }
            if ($apps[$id]['login'] > 0) { // the name and the password of AUTH LOGIN
                $apps[$id]['login']--;
                if ($now === 'drops' && $apps[$id]['login'] === 0) {
                    fclose($one);
                    unset($apps[$id]);

                    continue;
                }
                fwrite($one, $apps[$id]['login'] > 0 ? "334 UGFzc3dvcmQ6\r\n" : ($now === 'refuses' ? "535 5.7.8 {$says}\r\n" : "235 2.7.0 In\r\n"));

                continue;
            }
            $word = strtoupper((string) strtok($line, " :\r\n"));
            $note($word);
            if ($word === 'AUTH' && stripos($line, 'AUTH LOGIN') === 0) {
                $apps[$id]['login'] = 2;
            }
            $apps[$id]['mail'] = $word === 'DATA';
            fwrite($one, match ($word) {
                'EHLO', 'HELO' => "250-pretend\r\n".match ($now) {
                    'plain' => "250 8BITMIME\r\n",
                    'drops' => "250 AUTH LOGIN\r\n",
                    default => "250-8BITMIME\r\n250 AUTH PLAIN LOGIN\r\n",
                },
                'AUTH' => match (true) {
                    $apps[$id]['login'] === 2 => "334 VXNlcm5hbWU6\r\n",
                    $now === 'refuses' => "535 5.7.8 {$says}\r\n",
                    default => "235 2.7.0 In\r\n",
                },
                'MAIL' => match ($now) {
                    'sender' => "550 5.7.1 {$says}\r\n",
                    'locked' => "530 5.7.0 {$says}\r\n",
                    'tls-first' => "530 5.7.0 Must issue a STARTTLS command first {$says}\r\n",
                    default => "250 2.1.0 Ok\r\n",
                },
                'RCPT' => match (true) {
                    $now === 'sender-late' => "553 5.7.1 <codes@pretend.internal>: Sender address rejected: not owned by user {$says}\r\n",
                    $now === 'limit' => "550 5.4.5 Daily user sending quota exceeded {$says}\r\n",
                    str_starts_with($now, 'nobody:') => substr($now, 7)." 5.1.1 <sender@mailbox.internal>: Recipient address rejected: {$says}\r\n",
                    default => "250 2.1.5 Ok\r\n",
                },
                'DATA' => "354 Go on\r\n",
                'QUIT' => "221 2.0.0 Bye\r\n",
                default => "250 2.0.0 Ok\r\n",
            });
            if ($word === 'QUIT') {
                fclose($one);
                unset($apps[$id]);
            }
        }
    }
}

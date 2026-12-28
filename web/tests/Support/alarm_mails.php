<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;

/** @return list<array{to: string, subject: string, lines: list<string>}> every plain mail that went, oldest first */
function alarmMails(): array
{
    return array_map(static function ($sent): array {
        $mail = $sent->getOriginalMessage();

        return ['to' => $mail->getTo()[0]->getAddress(), 'subject' => (string) $mail->getSubject(), 'lines' => explode("\n", trim((string) $mail->getTextBody()))];
    }, iterator_to_array(Mail::mailer('array')->getSymfonyTransport()->messages(), false));
}

/** Exactly three lines with their three names, and nothing in them that names a person, an address or a key. */
function expectThreeLines(array $mail): void
{
    expect($mail['lines'])->toHaveCount(3)
        ->and($mail['lines'][0])->toStartWith('What is broken: ')
        ->and($mail['lines'][1])->toStartWith('What the customer sees: ')
        ->and($mail['lines'][2])->toStartWith('What we do: ');
    foreach ([$mail['subject'], ...$mail['lines']] as $text) {
        expect($text)->not->toMatch('/@|https?:|\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}|[{}]|\\\\|\.php/');
    }
}

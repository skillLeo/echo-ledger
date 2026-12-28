<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Mail\LoginAlertMail;
use App\Models\User;
use App\Support\ReservedAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

uses(RefreshDatabase::class);

/*
 * Some names can never have a mailbox (RFC 2606 and 6761: example.com, .test, .invalid …). Our own test accounts have such
 * addresses, and a mail server refuses them each time. A mail to one is not sent and is no error, whoever sends it.
 */

beforeEach(function () {
    // A mail server that refuses reserved names, as the real one does, and keeps what it took.
    $this->took = [];
    $keep = function (array $to): void {
        foreach ($to as $address) {
            if (preg_match('/@(.+\.)?(example\.(com|org|net)|test|example|invalid|localhost)$/i', $address) === 1) {
                throw new TransportException("550 {$address}: no such domain");
            }
        }
        $this->took[] = $to;
    };
    Mail::extend('pretend', fn (): AbstractTransport => new class($keep) extends AbstractTransport
    {
        public function __construct(private readonly Closure $keep)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            ($this->keep)(array_map(static fn ($address): string => $address->getAddress(), $message->getEnvelope()->getRecipients()));
        }

        public function __toString(): string
        {
            return 'pretend';
        }
    });
    config(['mail.default' => 'pretend', 'mail.mailers.pretend' => ['transport' => 'pretend'], 'mail.from.address' => 'sender@real-looking.io']);
    Mail::purge('pretend');
});

/** Addresses that somebody can have, however much they look like the reserved ones. */
const NORMAL_ADDRESSES = ['person@example.co', 'person@myexample.com', 'person@example.com.pk', 'person@example.de', 'test@invalid.com', 'user@test.com.pk', 'person@test.com',
    'person@latest', 'person@contest.org', 'person@localhost.dev', 'test@gmail.com', 'a.test@gmail.com', 'example.com@gmail.com', 'person@test.example.co', 'person@bücher.de',
    'person@مثال.پاکستان', 'شخص@example.pk'];

it('knows the names that can have no mailbox', function (string $address) {
    expect(ReservedAddress::is($address))->toBeTrue();
})->with(['person@example.com', 'person@example.org', 'person@example.net', 'person@mail.example.com', 'person@a.b.example.org', 'PERSON@EXAMPLE.COM', 'person@example.com.',
    'person@shop.test', 'person@shop.example', 'person@shop.invalid', 'person@shop.localhost', 'person@localhost', 'person@test', 'person@bücher.test']);

it('sends every mail to a normal address, also when it looks a little like a reserved one', function () {
    foreach (NORMAL_ADDRESSES as $address) {
        Mail::to($address)->send(new EmailCodeMail('123456', 'sign_in', 10));
    }

    expect($this->took)->toBe(array_map(static fn (string $address): array => [$address], NORMAL_ADDRESSES));
});

it('never takes what is no address for a reserved one', function (string $text) {
    expect(ReservedAddress::is($text))->toBeFalse();
})->with(['', 'example.com', 'test', '@']);

it('does not send a mail to such an address, and it is no error', function () {
    Log::spy();
    foreach (['person@shop.test', 'person@real-looking.io'] as $address) {
        Mail::to($address)->queue(new LoginAlertMail('Chrome on Windows', '28 December, 09:00', '203.0.113.7', null, 'https://shop.example/devices'));
        Mail::to($address)->queue(new EmailCodeMail('123456', 'sign_in', 10));
    }

    expect($this->took)->toBe([['person@real-looking.io'], ['person@real-looking.io']]);
    // One line for each, never the address.
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'can have no mailbox')
        && ! str_contains($message.json_encode($context), 'person') && ! str_contains($message.json_encode($context), 'shop'))->twice();
});

it('does the same for a notification, as the mail about a new sign-in is one', function () {
    $notice = new class extends Notification
    {
        public function via(): array
        {
            return ['mail'];
        }

        public function toMail(): MailMessage
        {
            return (new MailMessage)->subject('A new sign-in')->line('Hello');
        }
    };
    User::factory()->create(['email' => 'person@shop.example'])->notify($notice);
    User::factory()->create(['email' => 'person@real-looking.io'])->notify($notice);

    expect($this->took)->toBe([['person@real-looking.io']]);
});

it('leaves only such addresses out when a mail goes to several people', function () {
    Mail::raw('Hello', fn (Message $mail) => $mail->to(['one@real-looking.io', 'two@shop.test'])->cc('three@example.com')->bcc(['four@shop.invalid', 'five@real-looking.io'])->subject('To all'));
    Mail::raw('Hello', fn (Message $mail) => $mail->to('two@shop.test')->bcc('five@real-looking.io')->subject('To one, and a copy'));
    Mail::raw('Hello', fn (Message $mail) => $mail->to('two@shop.test')->cc('three@example.com')->subject('To nobody'));

    expect($this->took)->toBe([['one@real-looking.io', 'five@real-looking.io'], ['five@real-looking.io']]);
});

it('leaves a mailer alone that sends nothing to anybody', function () {
    $written = 0;
    Event::listen(MessageSent::class, function () use (&$written): void {
        $written++;
    });
    foreach (['array', 'log'] as $quiet) {
        Mail::mailer($quiet)->raw('Hello', fn (Message $mail) => $mail->to('person@shop.test')->subject('For the log'));
    }

    expect($written)->toBe(2);
});

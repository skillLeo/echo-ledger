<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\Transcript;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/pack_world.php';

/*
| From the pick of a file to its call pack: at most three seconds, for ten calls, five documents, 200 topics and 2,000
| facts, on a server that holds the calls of many others too. A number from SQLite says nothing about the real database,
| so it runs only when somebody asks for it, on MariaDB:
|
|   PACK_SPEED=1 DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=… DB_DATABASE=… DB_USERNAME=… DB_PASSWORD=… \
|     vendor/bin/pest tests/Feature/Madad/PackSpeedTest.php
*/

const PACK_SPEED_SECONDS = 3.0;

/** Ten calls of a full hour, five long documents, 200 topics and 2,000 facts about them: said, offered, agreed, promised and written. */
function packSpeedFile(): Client
{
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $user->id, 'name' => 'James · Harbor Foods', 'kind' => 'client']);
    $line = ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 3000, 'text' => Str::repeat('We spoke about the website and the price. ', 3)];
    $calls = array_map(function (int $day) use ($file, $line): CaptureSession {
        $call = packCall($file, sprintf('2026-12-%02d 10:00:00', $day));
        $call->finalTranscript->update(['segments' => array_map(fn (int $n): array => [...$line, 'start_ms' => $n * 5000, 'end_ms' => $n * 5000 + 3000], range(0, 719))]);

        return $call;
    }, range(1, 10));
    $papers = array_map(function (int $n) use ($file): ClientFile {
        $paper = ClientFile::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id, 'name' => "Quotation-v{$n}.pdf",
            'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 40, 'path' => "x{$n}", 'text' => Str::repeat('Website 5,500 SAR. ', 10_000)]);
        ClientFactSource::query()->create(['client_id' => $file->id, 'source_type' => 'document', 'client_file_id' => $paper->id, 'state' => 'read']);

        return $paper;
    }, range(1, 5));
    foreach (range(0, 199) as $t) {
        $topic = packTopic($file, "part-{$t}", $t % 4 === 0 ? 'promise' : 'price', ['en' => 'The part', 'ar' => 'الجزء', 'ur' => 'حصہ'], ['en' => ['part', 'the part'], 'ar' => ['الجزء'], 'ur' => ['حصہ']]);
        $money = fn (int $n): array => ['value' => ['kind' => 'amount', 'value' => 5000 + 10 * $n, 'unit' => 'SAR']];
        foreach (range(0, 1) as $n) {
            packWritten($papers[($t + $n) % 5], $topic, 1 + $t % 40, 'The part: 5,500 SAR, without tax.', $money($n));
        }
        foreach (range(0, 6) as $n) {
            packSaid($calls[($t + $n) % 10], $topic, 4000 * $t + 100 * $n, 'For this part we said about five thousand riyals, and that it is ready before the summer.', [
                'status' => $n % 2 === 0 ? 'said' : 'offered', 'said_by' => $n % 3 === 0 ? 'me' : 'them',
                ...($t % 4 === 0 && $n < 3 ? ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27']] : $money($n)),
            ]);
        }
        packDeal($calls[$t % 10], $topic, 4000 * $t + 900, 'Five thousand for this part is fine.', 5000 + $t);
    }

    return $file;
}

/** 20,000 calls of twenty other people's files, each with its words, a fact and a document, written past the models: they only stand in the way. */
function packSpeedOthers(): void
{
    $files = Client::factory()->count(20)->create()->all();
    $call = packCall($files[0], '2026-11-02 10:00:00');
    $topic = packTopic($files[0], 'website', 'price', ['en' => 'Website']);
    $rows = [CaptureSession::class => $call->refresh()->getAttributes(), Transcript::class => $call->finalTranscript->refresh()->getAttributes(),
        ClientFact::class => packDeal($call, $topic, 0, 'Five thousand is fine.', 5000)->refresh()->getAttributes(),
        ClientFile::class => ClientFile::query()->create(['workspace_id' => $files[0]->workspace_id, 'user_id' => $files[0]->user_id, 'client_id' => $files[0]->id, 'name' => 'Offer.pdf',
            'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'path' => 'x', 'text' => 'x'])->refresh()->getAttributes()];
    foreach (range(1, 40) as $ignored) {
        $new = array_fill_keys(array_keys($rows), []);
        foreach (range(0, 499) as $n) {
            $of = $files[$n % 20];
            $keys = ['client_id' => $of->id, 'workspace_id' => $of->workspace_id, 'user_id' => $of->user_id];
            [$callId, $wordsId] = [(string) Str::ulid(), (string) Str::ulid()];
            $new[CaptureSession::class][] = [...$rows[CaptureSession::class], ...$keys, 'id' => $callId, 'client_ref' => (string) Str::uuid()];
            $new[Transcript::class][] = [...$rows[Transcript::class], 'id' => $wordsId, 'capture_session_id' => $callId];
            $new[ClientFact::class][] = [...$rows[ClientFact::class], ...$keys, 'id' => (string) Str::ulid(), 'topic_id' => null, 'capture_session_id' => $callId, 'transcript_id' => $wordsId];
            $new[ClientFile::class][] = [...$rows[ClientFile::class], ...$keys, 'id' => (string) Str::ulid()];
        }
        foreach ($new as $model => $of) {
            foreach (array_chunk($of, 250) as $some) {
                DB::table((new $model)->getTable())->insert($some);
            }
        }
    }
}

/** How long this process has worked by now, without the time it only waited. */
function packSpeedOwnSeconds(): float
{
    $used = getrusage();

    return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
}

it('is ready within three seconds of the pick, for a big file on a busy server', function () {
    assistRelaySetUp();
    test()->travelTo(packTime('2026-12-25 11:00:00'));
    packSpeedOthers();
    $file = packSpeedFile();
    $now = CaptureSession::factory()->open()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id]);
    packDoor();
    test()->travelBack();
    expect(ClientFact::query()->withoutGlobalScopes()->where('client_id', $file->id)->count())->toBe(2000);

    // On a machine with other work the clock counts the waiting too: what PHP itself needed and the database's part say how much.
    $took = $own = $base = $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked[] = $query->time / 1000;
    });
    foreach (range(1, 5) as $ignored) {
        [$began, $ran, $asked] = [hrtime(true), packSpeedOwnSeconds(), []];
        $answer = packAsk($now->id, $file->id)->assertOk();
        $took[] = (hrtime(true) - $began) / 1e9;
        $own[] = packSpeedOwnSeconds() - $ran;
        $base[] = array_sum($asked);
    }
    $pack = $answer->json();
    $show = fn (array $seconds): string => implode(' · ', array_map(fn (float $s): string => number_format($s, 2), $seconds));
    fwrite(STDERR, sprintf("\n  From pick to pack: %s s (PHP itself %s s, the database %s s, %d questions; %d topics, %d KiB)\n",
        $show($took), $show($own), $show($base), count($asked), count($pack['topics']), strlen((string) $answer->getContent()) / 1024));

    expect($pack['read'])->toBe(['done' => 15, 'of' => 15])->and(count($pack['topics']))->toBeGreaterThan(100)
        ->and(max($took))->toBeLessThan(PACK_SPEED_SECONDS);
})->skip(fn (): bool => getenv('PACK_SPEED') !== '1' || DB::getDriverName() !== 'mariadb', 'A measure, only by hand: PACK_SPEED=1 on MariaDB');

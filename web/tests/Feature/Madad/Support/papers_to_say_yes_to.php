<?php

declare(strict_types=1);

use App\Jobs\ReadForFactsJob;
use App\Models\ClientFile;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\ReadForFacts;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/paper_world.php';

/*
| A project with pasted papers that wait for a yes to their price, for the tests of the addresses and of the page of the
| website. The model is a stand-in, `test()->model`. All names and prices are invented.
*/

/** @return array<string, mixed> a project and its person, without a paper yet, while Madad is open */
function yesWorld(): array
{
    config(['madad.open' => false]);
    $w = factsWorld();
    $w['file']->deleteQuietly();
    $w['session']->forceDelete();
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, test()->model = new PaperModel);
    Queue::fake();
    test()->freezeSecond();

    return $w;
}

/** Words that count as [$pages] pages; [$days]: they came so long ago, while Madad was shut. */
function yesPaper(array $w, string $name, int $pages, int $days = 0): ClientFile
{
    // Not the same words twice: a copy is left out.
    $words = "This is $name.\n".str_repeat(str_repeat('Nothing of money. ', 5)."\n", intdiv(($pages - 1) * 3000, 89) + 1).'The website is 5,000 riyals.';
    config(['madad.open' => $days === 0]);
    $paper = app(ClientWorkspace::class)->addInstructions($w['client']->refresh(), $words, $name, $w['user']->id);
    config(['madad.open' => true]);
    if ($days > 0) {
        $paper->forceFill(['created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)])->saveQuietly();
    }

    return $paper;
}

/** Runs the jobs that are due within a minute or two, one after the other and whatever they start, as the queue's worker does. */
function yesRun(): void
{
    static $ran = new WeakMap;
    while (($job = Queue::pushed(ReadForFactsJob::class)->first(fn (ReadForFactsJob $job): bool => ! isset($ran[$job]) && ($job->delay === null || $job->delay <= now()->addMinutes(2)))) !== null) {
        $ran[$job] = true;
        (new UniqueLock(app(Repository::class)))->release($job);
        $job->handle(app(ReadForFacts::class));
    }
}

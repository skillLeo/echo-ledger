<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\ReadForFactsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\ClientTopic;
use App\Models\RequestSubmission;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\PageWords;
use App\Services\Madad\Reading\PaperPrice;
use App\Services\Madad\Reading\PaperReader;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Reading\ReadPapers;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSubmissionFiling;
use App\Services\Usage\AiRest;
use App\Services\Workspaces\Workspaces;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Support/paper_world.php';
require_once __DIR__.'/Support/photos.php';

/*
| When a paper of a project is read for facts, what the person sees the price of first, and what stays of a paper that is
| moved or deleted (MM-03d, App\Services\Madad\Reading\ReadPapers). The jobs run as the queue runs them; the model is a
| stand-in, and it is counted how often it is asked. All firms and prices are invented.
*/

const PAPER_SAYS = 'The website is 5,000 riyals.';

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, $this->model = new PaperModel);
    Queue::fake();
    openLanguages();
    $this->freezeSecond();
    $this->w = papersShut(fn (): array => factsWorld());
    $this->w['file']->deleteQuietly();
    $this->w['session']->forceDelete();
    $this->papers = app(ReadPapers::class);
});

/** What [$do] makes was there before Madad opened. */
function papersShut(Closure $do): mixed
{
    config(['madad.open' => false]);
    $made = $do();
    config(['madad.open' => true]);

    return $made;
}

/** Runs the jobs that are due within a minute or two, one after the other and whatever they start, as the queue's worker does. */
function papersRun(): void
{
    static $ran = new WeakMap;
    while (($job = Queue::pushed(ReadForFactsJob::class)->first(fn (ReadForFactsJob $job): bool => ! isset($ran[$job]) && ($job->delay === null || $job->delay <= now()->addMinutes(2)))) !== null) {
        $ran[$job] = true;
        (new UniqueLock(app(Repository::class)))->release($job);
        $job->handle(app(ReadForFacts::class));
    }
}

/** Somebody has looked at every fact that waits. No screen offers that yet, so it is done here by hand: a price of a paper always waits since 29 December. */
function papersLookedAt(): void
{
    ClientFact::query()->withoutGlobalScopes()->where('proof_state', 'waiting')->update(['proof_state' => 'ok']);
}

/** Words the person pasted into the project. */
function papersPaste(array $w, string $text = PAPER_SAYS): ClientFile
{
    return app(ClientWorkspace::class)->addInstructions($w['client']->refresh(), $text, 'Offer', $w['user']->id);
}

/** Words that count as this many pages, in lines as long as those of a letter, with one price at the end. */
function papersOfPages(int $pages, string $end = PAPER_SAYS): string
{
    return str_repeat(str_repeat('Nothing of money. ', 5)."\n", intdiv(($pages - 1) * 3000, 89) + 1).$end;
}

/** One that came [$days] days ago, before anybody could read it. */
function papersOld(array $w, string $text = PAPER_SAYS, int $days = 8): ClientFile
{
    $paper = papersShut(fn (): ClientFile => papersPaste($w, $text));
    $paper->forceFill(['created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)])->saveQuietly();

    return $paper;
}

/** What somebody without an account wrote to the project through a request link, filed as the app files it. */
function papersFromStranger(array $w, string $text = PAPER_SAYS): ClientFile
{
    Storage::fake('recordings');
    $link = app(RequestLinks::class)->create((int) $w['client']->workspace_id, $w['user']->id, $w['client']->refresh(), 'Send me the offer', null, 20, 100)['link'];
    $sent = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $link->user_id, 'client_id' => $w['client']->id,
        'sender_name' => 'A stranger', 'message_text' => $text, 'message_html' => '<p>x</p>', 'message_chars' => mb_strlen($text), 'voice_notes' => 0, 'screenshots' => 0, 'recordings' => 0, 'files' => 0]);
    app(RequestSubmissionFiling::class)->file($sent);
    foreach (Queue::pushedJobs() as $class => $jobs) {
        foreach ($class === ReadForFactsJob::class ? [] : $jobs as $job) {
            app()->call([$job['job'], 'handle']);
        }
    }

    return ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $sent->id)->sole();
}

/** A photo as it stood when no photo was read: a row that says so, with the [$pages] of that time. */
function papersLeftOut(array $w, ?int $pages): ClientFile
{
    $photo = papersShut(fn (): ClientFile => paperOf($w, phonePhoto(), 'image/jpeg'));
    ProjectFacts::of($w['client']->id, $w['client']->workspace_id, $w['user']->id)->waits([...PaperReader::source($photo), 'pages' => $pages], skip: 'kind');

    return $photo;
}

/** @return list<string> the names of things the project knows */
function papersTopics(array $w): array
{
    return ClientTopic::query()->withoutGlobalScopes()->where('client_id', $w['client']->id)->orderBy('slug')->pluck('slug')->all();
}

describe('a new paper', function (): void {
    it('is read by itself once it can be read, a pasted text at once', function () {
        $sent = papersShut(fn (): ClientFile => paperOf($this->w, PAPER_SAYS, 'text/plain'));
        $sent->forceFill(['status' => 'extracting'])->saveQuietly();
        ClientFile::query()->findOrFail($sent->id)->forceFill(['text' => 'x'])->save();
        papersRun();
        expect(paperState($sent))->toBeNull()->and($this->model->asked)->toBe([]);

        ClientFile::query()->findOrFail($sent->id)->forceFill(['status' => 'ready'])->save();
        $pasted = papersPaste($this->w, 'The app is 3,000 riyals.');
        papersRun();

        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect(paperFacts($sent))->toBe(['L1 website-price 5000 waiting'])->and(paperFacts($pasted))->toBe(['L1 app-price 3000 waiting'])
            ->and($this->model->asked)->toHaveCount(2)
            ->and(ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id)->reading())->toBe(['done' => 1, 'of' => 1, 'unread' => null]);
    });

    it('waits for a yes to its price when it is long, and is read for exactly that', function () {
        $paper = papersPaste($this->w, papersOfPages(11));
        papersRun();
        $door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);
        expect(paperState($paper, 'pages'))->toBe(['state' => 'waiting', 'reason' => 'long', 'pages' => 11])->and($door->sourceStates()['files'])->toBe([])
            ->and($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 1, 'pages' => 11, 'usd' => 1.0, 'counting' => 0]);
        $this->papers->nightly();
        $this->travel(2)->days();
        papersRun();
        expect($this->model->asked)->toBe([])->and(ProjectFacts::whereSourcesWait(10))->toBe([]);

        expect($this->papers->readOld($this->w['client'], $this->w['user'], 0.32))->toBeNull();
        papersRun();
        expect($this->model->asked)->toBe([])->and($this->papers->readOld($this->w['client'], $this->w['user'], 1.0))->toBe(1)->and($door->sourceStates()['files'])->toBe([$paper->id => 'waiting']);
        papersRun();

        // `look` since 29 December: its only number is a price, and that always waits.
        expect(paperState($paper))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($paper))->toHaveCount(1)
            ->and($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 0, 'pages' => 0, 'usd' => 0.0, 'counting' => 0]);
    });

    it('goes on with the yes it had when the provider was busy', function () {
        $paper = papersPaste($this->w, papersOfPages(11));
        papersRun();
        $this->papers->readOld($this->w['client'], $this->w['user'], 1.0);
        $this->model->during = static fn (int $asked) => $asked === 1 ? throw new NotRead('busy', later: true) : null;
        papersRun();
        expect(paperState($paper))->toBe(['state' => 'waiting', 'reason' => 'busy']);

        $this->travel(ReadForFacts::BUSY_MINUTES)->minutes();
        papersRun();
        expect(paperState($paper)['state'])->toBe('read');
    });

    it('is not read, and nothing is counted, where nobody may ask', function (Closure $change) {
        $change($this->w);
        $paper = papersPaste($this->w);
        papersRun();

        expect(paperState($paper))->toBeNull()->and($this->model->asked)->toBe([])
            ->and($this->papers->priceOf($this->w['client']->refresh(), $this->w['user'])['usd'])->toBe(0.0)->and($this->papers->readOld($this->w['client'], $this->w['user'], 99.0))->toBe(0);
        papersRun();
        expect(paperState($paper))->toBeNull();
    })->with([
        'Madad is shut' => [fn () => config(['madad.open' => false])],
        'the page is off' => [fn () => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off')],
        'the project has no AI notes' => [fn (array $w) => $w['client']->update(['ai_notes' => false])],
        'they were suspended' => [fn (array $w) => $w['user']->forceFill(['suspended_at' => now()])->save()],
    ]);

    it('is nothing that another person may ask the price of', function () {
        papersOld($this->w);
        $other = User::factory()->create();

        expect($this->papers->readOld($this->w['client'], $other, 99.0))->toBe(0);
        $this->papers->priceOf($this->w['client'], $other);
        expect(ClientFactSource::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('is nothing that somebody else of the same team may ask the price of, or say yes to', function () {
        $paper = papersPaste($this->w, papersOfPages(11));
        papersRun();
        $mate = User::factory()->create();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->w['client']->workspace_id), $mate, WorkspaceRole::Admin);

        expect($this->papers->priceOf($this->w['client'], $mate))->toBe(['papers' => 0, 'pages' => 0, 'usd' => 0.0, 'counting' => 0])->and($this->papers->readOld($this->w['client'], $mate, 99.0))->toBe(0);
        papersRun();
        expect(paperState($paper))->toBe(['state' => 'waiting', 'reason' => 'long'])->and($this->model->asked)->toBe([]);
    });

    it('is not read, and has no price, for a person who does not have the page while others have it', function () {
        app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [User::factory()->create()->id]);
        expect(ReadForFacts::isOpen())->toBeTrue();
        $paper = papersPaste($this->w);
        papersRun();

        expect(paperState($paper))->toBeNull()->and($this->model->asked)->toBe([])
            ->and($this->papers->priceOf($this->w['client'], $this->w['user'])['counting'])->toBe(0)->and(ClientFactSource::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('is not next while it waits for a yes, however long that takes and whatever else is read', function () {
        $long = papersPaste($this->w, papersOfPages(11));
        papersRun();
        $this->travel(1)->hours();
        $door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);
        expect($door->nextToRead())->toBeNull();

        $new = papersPaste($this->w, 'The app is 3,000 riyals.');
        expect($door->nextToRead())->toBe(['paper_id' => $new->id, 'edited' => false]);
        papersRun();
        expect(paperState($new)['state'])->toBe('read')->and(paperState($long))->toBe(['state' => 'waiting', 'reason' => 'long'])->and($this->model->asked)->toHaveCount(1);
    });

    it('is left for its own job by one that only looks at corrected words', function () {
        $paper = papersPaste($this->w);
        $file = $this->w['client'];
        app(ReadForFacts::class)->next($file->id, (int) $file->workspace_id, (int) $file->user_id, look: true);
        expect($this->model->asked)->toBe([])->and(paperState($paper))->toBe(['state' => 'waiting', 'reason' => null]);

        papersRun();
        expect($this->model->asked)->toHaveCount(1)->and(paperState($paper)['state'])->toBe('read');
    });

    it('is read by itself when it is a photo, as one page, and its number waits for the person', function () {
        app()->instance(PageWords::class, wordReader([[wordsOfPage(1, PAPER_SAYS)]]));
        $photo = paperOf($this->w, phonePhoto(), 'image/jpeg');
        papersRun();

        expect(paperState($photo))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($photo))->toBe(['P1:L1 website-price 5000 waiting'])
            ->and(ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id)->reading())->toBe(['done' => 1, 'of' => 1, 'unread' => null]);
    });

    it('waits as for a key when it is a photo and the account has no credit, however often somebody looks, and is read afterwards', function () {
        app()->instance(PageWords::class, $reader = wordReader([402, 402, 402, 402, [wordsOfPage(1, PAPER_SAYS)], [wordsOfPage(1, PAPER_SAYS), wordsOfPage(2, PAPER_SAYS)]]));
        $photo = paperOf($this->w, phonePhoto(), 'image/jpeg');
        papersRun();
        foreach (range(1, 4) as $refused) {
            expect(paperState($photo, 'tries'))->toBe(['state' => 'waiting', 'reason' => 'key', 'tries' => 0])->and(paperPaid())->toBe([])->and($reader->sent)->toHaveCount($refused);
            $this->travel(1)->days();
            app(ReadForFacts::class)->nightly();
            papersRun();
        }

        expect(paperState($photo))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($photo))->toBe(['P1:L1 website-price 5000 waiting'])->and(AiRest::open())->toBeNull();
        // While the account rested, one look was one question. The page that was read then has its second reading, from its two halves, as every photo has.
        $pictures = static fn (array $question): int => count(array_filter($question['messages'][0]['content'], static fn (array $part): bool => $part['type'] === 'image'));
        expect(array_map($pictures, $reader->sent))->toBe([1, 1, 1, 1, 1, 2]);
    });

    it('waits for a yes when it is a photo that was left out before anybody could read one, or that a stranger sent', function (Closure $photo) {
        app()->instance(PageWords::class, wordReader([[wordsOfPage(1, PAPER_SAYS)]]));
        $this->w['client']->refresh(); // with what the database gives a new project
        $photo = $photo($this->w);
        $this->papers->nightly();
        papersRun();
        expect($this->papers->priceOf($this->w['client'], $this->w['user'])['usd'])->toBeIn([0.0, 0.2]);
        papersRun();
        expect($this->model->asked)->toBe([])->and(paperPaid())->toBe([])->and($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 1, 'pages' => 1, 'usd' => 0.2, 'counting' => 0]);

        expect($this->papers->readOld($this->w['client'], $this->w['user'], 0.2))->toBe(1);
        papersRun();
        expect(paperFacts($photo))->toBe(['P1:L1 website-price 5000 waiting']);
    })->with([
        'left out' => [fn (array $w): ClientFile => papersLeftOut($w, null)],
        'left out, from a stranger' => [fn (array $w): ClientFile => papersLeftOut($w, 0)],
        'just sent by a stranger' => [function (array $w): ClientFile {
            $sent = papersFromStranger($w);
            $photo = papersShut(fn (): ClientFile => paperOf($w, phonePhoto(), 'image/jpeg'));
            $photo->forceFill(['request_submission_id' => $sent->request_submission_id, 'status' => 'extracting'])->saveQuietly();
            ClientFile::query()->findOrFail($sent->id)->delete();
            ClientFile::query()->findOrFail($photo->id)->forceFill(['status' => 'ready'])->save();

            return $photo;
        }],
    ]);

    it('waits for a yes when a stranger sent it through the link of a project, whatever kind of file it is', function (Closure $bytes, string $name) {
        app()->instance(PageWords::class, wordReader([[wordsOfPage(1, PAPER_SAYS)]]));
        Storage::fake('recordings');
        $links = app(RequestLinks::class);
        $link = $links->create((int) $this->w['client']->workspace_id, $this->w['user']->id, $this->w['client']->refresh(), 'Send me the offer', null, 20, 100)['link'];
        $bytes = $bytes();
        $upload = $links->start($link, ['name' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'type' => '']);
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $links->complete($links->chunk($upload, 0, hash('sha256', $bytes), $stream)->refresh());
        // Its words are taken out in the queue: at once, or later than all that is asked here.
        foreach (Queue::pushedJobs() as $class => $jobs) {
            foreach ($class === ReadForFactsJob::class ? [] : $jobs as $job) {
                app()->call([$job['job'], 'handle']);
            }
        }
        papersRun();
        $paper = ClientFile::query()->withoutGlobalScopes()->findOrFail($upload->refresh()->client_file_id);

        expect($this->model->asked)->toBe([])->and(paperPaid())->toBe([])->and($paper->path)->not->toBeNull()
            ->and($this->papers->priceOf($this->w['client'], $this->w['user']))->toMatchArray(['papers' => 1, 'pages' => 1, 'counting' => 0]);
    })->with([
        'a photo' => [fn (): string => phonePhoto(), 'offer.jpg'],
        'a text' => [fn (): string => PAPER_SAYS, 'offer.txt'],
    ]);

    it('stops nothing behind it when it costs more than is left', function () {
        $budget = app(ClientWorkspace::class)->budget((int) $this->w['client']->workspace_id)['budget_usd'];
        UsageLedgerEntry::query()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id, 'report_id' => 'x', 'source' => 'server', 'use_case' => 'client_ask',
            'provider' => 'claude', 'model' => 'x', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0, 'unit_price_usd' => 0, 'cost_usd' => $budget - 0.2, 'billable' => true, 'occurred_at' => now()]);
        $large = papersPaste($this->w, papersOfPages(8));
        $this->travel(1)->seconds();
        $small = papersPaste($this->w, 'The app is 3,000 riyals.');
        papersRun();

        // `look` since 29 December: its only number is a price, and that always waits.
        expect(paperState($large, 'pages'))->toBe(['state' => 'waiting', 'reason' => 'money', 'pages' => 8])->and(paperState($small))->toBe(['state' => 'read', 'reason' => 'look']);
    });

    it('waits in one row with the calls of the project, the oldest first', function () {
        $paper = papersPaste($this->w);
        $session = CaptureSession::factory()->create(['user_id' => $this->w['user']->id, 'client_id' => $this->w['client']->id, 'workspace_id' => $this->w['client']->workspace_id, 'started_at' => now()->subMinutes(12), 'ended_at' => now()->subMinutes(2)]);
        $words = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 4000, 'text' => PAPER_SAYS]]]);
        $door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);
        $door->waits(CallReader::source($session, $words));

        expect($door->nextToRead())->toBe(['recording_id' => $session->id, 'transcript_id' => $words->id, 'edited' => false]);
        papersRun();
        expect($this->model->sources)->toBe(['call', 'document'])->and(paperState($paper)['state'])->toBe('read')
            ->and(ClientFact::query()->withoutGlobalScopes()->whereNotNull('capture_session_id')->count())->toBe(1);
    });
});

describe('the switch of the papers', function (): void {
    it('lets no paper be read, counted or paid for while it is off, and calls as before; on again, what waited is read', function () {
        $waited = papersPaste($this->w);
        config(['madad.MX-20.papers' => false]);
        $this->travel(20)->minutes();
        $new = papersPaste($this->w, 'The app is 3,000 riyals.');
        $old = papersOld($this->w, papersOfPages(11));
        $session = CaptureSession::factory()->create(['user_id' => $this->w['user']->id, 'client_id' => $this->w['client']->id, 'workspace_id' => $this->w['client']->workspace_id, 'started_at' => now()->subMinutes(12), 'ended_at' => now()->subMinutes(2)]);
        $words = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 4000, 'text' => PAPER_SAYS]]]);
        ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id)->waits(CallReader::source($session, $words));
        $price = $this->papers->priceOf($this->w['client'], $this->w['user']);
        ReadForFacts::start($this->w['client']);
        papersRun();

        // The paper is the older one of the two: the call behind it is read all the same.
        expect($this->model->sources)->toBe(['call'])->and(paperState($waited, 'tries'))->toBe(['state' => 'waiting', 'reason' => 'off', 'tries' => 0])
            ->and([paperState($new), paperState($old)])->toBe([null, null])->and($price)->toBe(['papers' => 0, 'pages' => 0, 'usd' => 0.0, 'counting' => 0])
            ->and(ClientFact::query()->withoutGlobalScopes()->whereNotNull('client_file_id')->count())->toBe(0);

        config(['madad.MX-20.papers' => true]);
        $this->travel(11)->minutes();
        ReadForFacts::start($this->w['client']);
        papersRun();
        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect(paperFacts($waited))->toBe(['L1 website-price 5000 waiting'])->and($this->model->sources)->toBe(['call', 'document']);
    });

    it('keeps what a paper gave already, and stops a long one in the middle, which goes on from there', function () {
        $paper = papersPaste($this->w, "The app is 3,000 riyals.\n".papersOfPages(10));
        $parts = 0;
        $this->model->during = function () use (&$parts): void {
            $parts++ === 0 ? config(['madad.MX-20.papers' => false]) : null;
        };
        papersRun();
        $asked = count($this->model->asked);
        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect($asked)->toBe(1)->and(paperState($paper, 'parts'))->toBe(['state' => 'waiting', 'reason' => 'off', 'parts' => 1])->and(paperFacts($paper))->toBe(['L1 app-price 3000 waiting']);

        config(['madad.MX-20.papers' => true]);
        $this->travel(11)->minutes();
        ReadForFacts::start($this->w['client']);
        papersRun();
        expect(paperState($paper))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($paper))->toHaveCount(2)
            ->and(array_unique(array_map(static fn (array $lines): string => $lines[0], $this->model->asked)))->toHaveCount(count($this->model->asked));
    });

    it('does not count a paper as on its way that nobody will read', function () {
        $read = paperOf($this->w, PAPER_SAYS, 'text/plain');
        papersRun();
        config(['madad.MX-20.papers' => false]);
        paperOf($this->w, 'The app is 3,000 riyals.', 'text/plain');
        papersRun();
        $door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);

        expect(paperState($read)['state'])->toBe('read')->and($door->reading())->toMatchArray(['done' => 1, 'of' => 1]);
        config(['madad.MX-20.papers' => true]);
        expect($door->reading())->toMatchArray(['done' => 1, 'of' => 2]);
    });

    it('is off without a word, and only a clear yes turns it on', function (?string $says, bool $isOn) {
        $says === null ? putenv('MADAD_PAPERS') : putenv("MADAD_PAPERS={$says}");
        try {
            expect((require config_path('madad.php'))['MX-20']['papers'])->toBe($isOn);
        } finally {
            putenv('MADAD_PAPERS');
        }
    })->with([[null, false], ['', false], ['perhaps', false], ['false', false], ['0', false], ['off', false], ['true', true], ['1', true], ['on', true]]);
});

describe('a paper that came through a request link', function (): void {
    it('costs its owner nothing before their yes, however short it is', function (int $pages) {
        $paper = papersFromStranger($this->w, papersOfPages($pages));
        papersRun();
        $this->papers->nightly();
        $this->travel(2)->days();
        papersRun();

        expect($paper->status)->toBe('ready')->and($this->model->asked)->toBe([])->and(paperPaid())->toBe([])
            ->and(paperState($paper, 'pages'))->toBe(['state' => 'waiting', 'reason' => 'long', 'pages' => $pages]);

        $usd = PaperPrice::usd($pages);
        expect($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 1, 'pages' => $pages, 'usd' => $usd, 'counting' => 0])
            ->and($this->papers->readOld($this->w['client'], $this->w['user'], $usd))->toBe(1);
        papersRun();
        expect(paperState($paper)['state'])->toBe('read')->and(paperFacts($paper))->toHaveCount(1);
    })->with([1, 10, 11]);

    it('still waits when it goes to another project', function () {
        $paper = papersFromStranger($this->w);
        $other = Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id]);
        $paper->forceFill(['client_id' => $other->id])->save();
        papersRun();

        expect(paperState($paper))->toBe(['state' => 'waiting', 'reason' => 'long'])->and($this->model->asked)->toBe([]);
    });
});

describe('an old paper', function (): void {
    it('is counted for nothing when somebody asks for its price, and read after a yes', function () {
        $papers = [papersOld($this->w), papersOld($this->w, papersOfPages(4, 'The app is 3,000 riyals.'))];
        papersRun();
        expect(paperState($papers[0]))->toBeNull()->and($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 0, 'pages' => 0, 'usd' => 0.0, 'counting' => 2]);
        papersRun();
        expect($this->papers->priceOf($this->w['client'], $this->w['user']))->toBe(['papers' => 2, 'pages' => 5, 'usd' => 0.55, 'counting' => 0])->and($this->model->asked)->toBe([])->and(paperPaid())->toBe([])
            ->and($this->papers->priceOf($this->w['client'], $this->w['user'], $papers[0]->id))->toBe(['papers' => 1, 'pages' => 1, 'usd' => 0.2, 'counting' => 0]);

        expect($this->papers->readOld($this->w['client'], $this->w['user'], 0.2, $papers[0]->id))->toBe(1);
        papersRun();
        expect(paperState($papers[0])['state'])->toBe('read')->and(paperState($papers[1]))->toBe(['state' => 'waiting', 'reason' => 'long'])
            ->and($this->papers->readOld($this->w['client'], $this->w['user'], 0.35))->toBe(1);
        papersRun();
        expect(paperState($papers[1])['state'])->toBe('read')->and($this->model->asked)->toHaveCount(2);
    });

    it('is only counted when it comes to another project', function () {
        $paper = papersOld($this->w);
        $other = Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id]);
        ClientFile::query()->findOrFail($paper->id)->forceFill(['client_id' => $other->id])->save();
        papersRun();

        expect(paperState($paper, 'pages'))->toBe(['state' => 'waiting', 'reason' => 'long', 'pages' => 1])->and($this->model->asked)->toBe([]);
    });

    it('can be asked for again when its reading failed, and not when nobody can read it', function (string $reason, ?int $pages, int $papers) {
        $paper = papersOld($this->w);
        $door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);
        $door->waits([...PaperReader::source($paper), 'pages' => $pages]);
        ClientFactSource::query()->withoutGlobalScopes()->update(['state' => 'failed', 'reason' => $reason]);

        expect($this->papers->priceOf($this->w['client'], $this->w['user'])['papers'])->toBe($papers)->and($this->papers->readOld($this->w['client'], $this->w['user'], 1.0))->toBe($papers);
        papersRun();
        expect(count($this->model->asked))->toBe($papers);
    })->with(['its worker died' => ['lost', 3, 1], 'it has a password' => ['password', null, 0]]);
});

describe('the same paper twice', function (): void {
    beforeEach(function () {
        $this->first = papersPaste($this->w);
        $this->copy = papersPaste($this->w);
        papersRun();
    });

    it('is read once', function () {
        // `look` since 29 December: its only number is a price, and that always waits.
        expect($this->model->asked)->toHaveCount(1)->and(paperState($this->first))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperState($this->copy))->toBe(['state' => 'skipped', 'reason' => 'twice'])
            ->and(paperFacts($this->first))->toHaveCount(1)->and(paperFacts($this->copy))->toBe([]);
        papersPaste(papersShut(fn (): array => [...$this->w, 'client' => Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id])]));
        papersRun();
        expect($this->model->asked)->toHaveCount(2);
    });

    it('has its copy read when the first one is deleted', function () {
        app(ClientWorkspace::class)->deleteFile($this->first);
        papersRun();
        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect(paperState($this->copy))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($this->copy))->toBe(['L1 website-price 5000 waiting'])->and($this->model->asked)->toHaveCount(2);
    });

    it('has its copy read when nobody could read the first one', function (string $state, string $reason) {
        ClientFactSource::query()->withoutGlobalScopes()->where('client_file_id', $this->first->id)->update(['state' => $state, 'reason' => $reason]);
        $third = papersPaste($this->w);
        papersRun();

        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect(paperState($third))->toBe(['state' => 'read', 'reason' => 'look'])->and(paperFacts($third))->toBe(['L1 website-price 5000 waiting'])->and($this->model->asked)->toHaveCount(2);
    })->with([['failed', 'refused'], ['skipped', 'empty']]);

    it('finds at night that the first one went without a word', function () {
        ClientFile::query()->findOrFail($this->first->id)->deleteQuietly();
        papersRun();
        expect(paperState($this->copy)['state'])->toBe('skipped');

        $this->papers->nightly();
        papersRun();
        expect(paperState($this->copy)['state'])->toBe('read');
    });
});

describe('a paper that goes', function (): void {
    beforeEach(function () {
        $this->paper = papersPaste($this->w);
        papersRun();
        $this->door = ProjectFacts::of($this->w['client']->id, $this->w['client']->workspace_id, $this->w['user']->id);
    });

    it('takes along what it said and the names only it gave, also while Madad is shut', function (bool $isOpen) {
        expect(papersTopics($this->w))->toBe(['website-price']);
        config(['madad.open' => $isOpen]);
        app(ClientWorkspace::class)->deleteFile($this->paper);

        expect(papersTopics($this->w))->toBe([])->and(ClientFact::query()->withoutGlobalScopes()->count())->toBe(0)->and(ClientFactSource::query()->withoutGlobalScopes()->count())->toBe(0);
    })->with([true, false]);

    it('leaves the names that another paper gave too', function () {
        papersPaste($this->w, 'Dear Ahmed. The website is 5,000 riyals.');
        papersRun();
        papersLookedAt();
        app(ClientWorkspace::class)->deleteFile($this->paper);

        expect(papersTopics($this->w))->toBe(['website-price'])->and($this->door->facts())->toHaveCount(1);
    });

    it('is forgotten by the project it left, with what the person answered, and read in the new one', function () {
        papersLookedAt();
        $behind = $this->door->confirm($fact = $this->door->facts()[0]['id']);
        $other = Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id]);
        expect($behind)->toBeTrue()->and($this->door->fact($fact)['verdict'])->toBe('right');

        ClientFile::query()->findOrFail($this->paper->id)->forceFill(['client_id' => $other->id])->save();
        expect($this->door->facts())->toBe([])->and(papersTopics($this->w))->toBe([]);
        papersRun();

        expect(ClientFact::query()->withoutGlobalScopes()->pluck('client_id')->all())->toBe([$other->id])->and(paperState($this->paper)['state'])->toBe('read')->and($this->model->asked)->toHaveCount(2);
    });

    it('keeps what it said when it is back before anybody looked', function () {
        $other = Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id]);
        DB::transaction(function () use ($other): void {
            foreach ([$other->id, $this->w['client']->id] as $project) {
                ClientFile::query()->findOrFail($this->paper->id)->forceFill(['client_id' => $project])->save();
            }
        });

        // Strict since 29 December: what holds a sum of money on a paper always waits for the person.
        expect(paperFacts($this->paper))->toBe(['L1 website-price 5000 waiting'])->and(papersTopics($this->w))->toBe(['website-price'])->and($this->door->forgetPaper($this->paper->id))->toBe([])
            ->and(paperState($this->paper)['state'])->toBe('read');
    });

    it('lets what the person had put behind it stand again when it moves', function () {
        $last = papersPaste($this->w, 'The website is 4,000 riyals.');
        papersRun();
        papersLookedAt();
        [$of5, $of4] = array_map(fn (ClientFile $paper): string => ClientFact::query()->withoutGlobalScopes()->where('client_file_id', $paper->id)->sole()->id, [$this->paper, $last]);
        ClientFact::query()->withoutGlobalScopes()->whereKey($of5)->update(['replaced_at' => now(), 'replaced_by' => $of4]);

        $other = Client::factory()->create(['user_id' => $this->w['user']->id, 'workspace_id' => $this->w['client']->workspace_id]);
        ClientFile::query()->findOrFail($last->id)->forceFill(['client_id' => $other->id])->save();

        expect($this->door->fact($of5)['replaced_at'])->toBeNull()->and($this->door->fact($of4))->toBeNull();
    });
});

it('finds a paper at night that no reader was told about, and only that one', function () {
    $known = papersPaste($this->w, 'The app is 3,000 riyals.');
    $this->travel(2)->hours();
    $missed = papersShut(fn (): ClientFile => papersPaste($this->w));
    expect(ProjectFacts::missedPapers(now()->subDays(2), now()->subHour(), 10))->toBe([]);
    $this->travel(61)->minutes();
    expect(ProjectFacts::missedPapers(now()->subDays(2), now()->subHour(), 10))->toBe([$missed->id])->and(paperState($known))->not->toBeNull();

    app(ReadForFacts::class)->nightly();
    papersRun();
    expect(paperState($missed)['state'])->toBe('read');
});

it('puts nothing but ids into its job', function () {
    papersPaste($this->w, papersOfPages(20));
    papersRun();
    $this->papers->readOld($this->w['client'], $this->w['user'], PaperPrice::usd(20));
    papersRun();
    $parts = Queue::pushed(ReadForFactsJob::class)->filter(fn (ReadForFactsJob $job): bool => $job->going !== null);

    expect($parts)->not->toBeEmpty()->and(serialize($parts->all()))->not->toContain('money', 'riyals', 'Offer');
});

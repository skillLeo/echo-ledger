<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Models\Client;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\OldCalls;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Teach;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/draft_world.php';
require_once __DIR__.'/Support/pack_world.php';

/*
| What comes after a call follows the switch of each language too (App\Services\Madad\LanguageSwitch): a customer's finished call in
| a closed one is not read for its file, costs nothing, and gets no page. It says so, and is read once the language is open. The models
| are stand-ins that are counted. All words are invented.
*/

uses(ApiClient::class);

const AFTER_ENGLISH = [['Me', 'The website is five thousand riyals.'], ['Client', 'Okay, agreed.'], ['Me', 'I will send the photos on Thursday the 7th.'], ['Client', 'Thank you very much.']];

const AFTER_ARABIC = [['Me', 'الموقع بخمسة آلاف ريال.'], ['Client', 'حسنا، اتفقنا على هذا السعر.'], ['Me', 'سأرسل الصور يوم الخميس.'], ['Client', 'شكرا جزيلا على كل شيء.']];

const AFTER_URDU = [['Me', 'ویب سائٹ پانچ ہزار ریال کی ہے۔'], ['Client', 'ٹھیک ہے، یہ قیمت منظور ہے۔'], ['Me', 'میں تصویریں جمعرات کو بھیج دوں گا۔'], ['Client', 'آپ کا بہت شکریہ۔']];

const AFTER_EACH = [
    'English' => ['en', ['en'], AFTER_ENGLISH], 'Arabic' => ['ar', ['ar', 'ar-en'], AFTER_ARABIC], 'Arabic with English' => ['ar-en', ['ar', 'ar-en'], AFTER_ARABIC],
    'Urdu' => ['ur', ['ur', 'ur-en'], AFTER_URDU], 'Urdu with English' => ['ur-en', ['ur', 'ur-en'], AFTER_URDU],
];

beforeEach(function (): void {
    packDoor();
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PAGE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    $this->writer = new PretendPageWriter;
    $this->second = new PretendSecondReader;
    app()->instance(FactModel::class, $this->model);
    app()->instance(PageWriter::class, $this->writer);
    app()->instance(SecondReader::class, $this->second);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** The file of a customer, a tester or the owner. */
function afterFile(string $who): array
{
    $w = readJobFile();
    match ($who) {
        'tester' => Workspace::query()->whereKey($w['client']->workspace_id)->update(['is_test' => true]),
        'owner' => $w['user']->forceFill(['is_super_admin' => true])->save(),
        default => null,
    };

    return $w;
}

/** How far the reading of the call is, and why. */
function afterRow(array $w): ?array
{
    return readJobSource($w)?->only(['state', 'reason']);
}

function afterPageOf(array $w): array
{
    return test()->api(Fx::token(Fx::device($w['user'])))->getJson("/api/madad/calls/{$w['session']->id}/after")->assertOk()->json();
}

it('reads a customer\'s finished call only when its kind of talk is open, and everybody else\'s as before', function (string $kind, array $needed, array $said, string $who): void {
    $w = afterFile($who);
    openForCustomers(...array_diff(['en', 'ar', 'ur', 'ar-en', 'ur-en'], [$kind]));
    $w = readJobCall($w, $said);
    readJobRun();
    expect($this->model->asked)->toBe($who === 'customer' ? 0 : 1)
        ->and(afterRow($w))->toBe($who === 'customer' ? ['state' => 'waiting', 'reason' => 'language'] : ['state' => 'read', 'reason' => null])
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe($who === 'customer' ? 0 : 1);

    openForCustomers(...$needed); // and nothing else
    $other = readJobCall($w, $said);
    readJobRun();
    expect(afterRow($other))->toBe(['state' => 'read', 'reason' => null]);
})->with(AFTER_EACH)->with(['customer', 'tester', 'owner']);

it('is closed when the list is missing or broken', function (mixed $saved): void {
    $w = afterFile('customer');
    app(SettingsRepository::class)->set('madad.open.en', $saved);
    $w = readJobCall($w);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(afterRow($w))->toBe(['state' => 'waiting', 'reason' => 'language']);
})->with([['off'], [true], [['everyone']], ['Everyone '], [null]]);

it('goes on with the next call of the file at once, and reads the one that waited in the night after its language was opened', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $urdu = readJobCall($w, AFTER_URDU, ['started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(50)]);
    $english = readJobCall($w, AFTER_ENGLISH);
    readJobRun();
    expect([afterRow($urdu)['reason'], afterRow($english)['state'], $this->model->asked])->toBe(['language', 'read', 1]);

    // Night after night it is looked at, for nothing, and it is never given up.
    foreach (range(1, 6) as $night) {
        $this->travel(1)->days();
        app(ReadForFacts::class)->nightly();
        readJobRun();
    }
    expect([afterRow($urdu), $this->model->asked])->toBe([['state' => 'waiting', 'reason' => 'language'], 1]);

    openForCustomers('en', 'ur', 'ur-en');
    $this->travel(1)->days();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect([afterRow($urdu), $this->model->asked])->toBe([['state' => 'read', 'reason' => null], 2]);
});

it('tells the languages of a call from what was said in it', function (array $said, array $open, bool $isRead, array $named = []): void {
    $w = afterFile('customer');
    openForCustomers(...$open);
    $w = readJobCall($w, $said);
    if ($named !== []) {
        $w['transcript']->update(['segments' => array_map(static fn (array $line, ?string $language): array => [...$line, 'language' => $language], readJobLines($said), $named)]);
    }
    readJobRun();
    expect(afterRow($w)['state'])->toBe($isRead ? 'read' : 'waiting');
})->with(function (): array {
    $both = static fn (array $me, array $them): array => [$me[0], $them[1], $me[2], $them[3]];
    $many = static fn (string $who, string $line, int $times): array => array_fill(0, $times, [$who, $line]);
    $urdu = 'ویب سائٹ پانچ ہزار ریال کی ہے۔';

    return [
        'we speak English and they Urdu: both have to be open' => [$both(AFTER_ENGLISH, AFTER_URDU), ['en'], false],
        'the same the other way round' => [$both(AFTER_URDU, AFTER_ENGLISH), ['ur', 'ur-en'], false],
        'and both are' => [$both(AFTER_ENGLISH, AFTER_URDU), ['en', 'ur', 'ur-en'], true],
        'one line of Urdu in a long English call' => [[...$many('Me', 'The website is five thousand riyals.', 30), ['Me', $urdu]], ['en'], true],
        'more than a line or two of it' => [[...$many('Me', 'The website is five thousand riyals.', 20), ...$many('Me', $urdu, 4)], ['en'], false],
        'English lines among Urdu are Urdu with English' => [[...$many('Me', 'The website is five thousand riyals.', 4), ...$many('Me', $urdu, 10)], ['ur', 'ur-en'], true],
        'a word or two say nothing' => [[...AFTER_ENGLISH, ...$many('Client', 'جی ہاں', 9)], ['en'], true],
        'a call of single words' => [[['Me', 'Okay.'], ['Client', 'Yes.']], ['en'], true],
        'Urdu in Latin letters' => [[['Me', 'Main aap ko kal tak bhej doon ga.'], ['Client', 'Theek hai, yeh mujhe kal chahiye.']], ['en'], false],
        'Hindi letters are none of ours, whatever is open' => [[['Me', 'वेबसाइट पाँच हज़ार की है।'], ['Client', 'ठीक है, यह कीमत मंज़ूर है।']], ['en', 'ar', 'ur', 'ar-en', 'ur-en'], false],
        'French, as the engine named it' => [[['Me', 'Le site coûte cinq mille riyals.'], ['Client', 'Très bien, je suis d’accord.']], ['en', 'ar', 'ur', 'ar-en', 'ur-en'], false, ['fr', 'fr']],
        'Persian, as the engine named it' => [[['Me', 'قیمت سایت پنج هزار ریال است.'], ['Client', 'خیلی خوب، من موافقم.']], ['en', 'ar', 'ur', 'ar-en', 'ur-en'], false, ['fa', 'fa']],
        'one line of English that it took for French' => [AFTER_ENGLISH, ['en'], true, ['en', 'en', 'fr', 'en']],
        'Urdu that it took for Hindi' => [AFTER_URDU, ['ur', 'ur-en'], true, ['hi', 'hi', 'hi', 'hi']],
    ];
});

it('never asks about a voice note, which was no call with captions', function (): void {
    $w = afterFile('customer');
    openForCustomers();
    $w = readJobCall($w, AFTER_URDU, ['source_app' => SourceApp::VoiceNote]);
    readJobRun();
    expect([$this->model->asked, afterRow($w)['state']])->toBe([1, 'read']);
});

it('tells the app that nobody read the call, and not that there was nothing in it or that it comes in some minutes', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $w = readJobCall($w, AFTER_URDU);
    expect(afterPageOf($w))->toMatchArray(['kept' => true, 'state' => 'reading'])->not->toHaveKey('reason');
    readJobRun();
    expect(afterPageOf($w))->toMatchArray(['kept' => true, 'state' => 'ready', 'reason' => 'language', 'steps' => [], 'learned' => []]);

    openForCustomers('ur', 'ur-en');
    $this->travel(1)->days();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(afterPageOf($w))->toMatchArray(['kept' => true, 'state' => 'ready'])->not->toHaveKey('reason');
});

it('keeps what was read while the language was open', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $w = readJobCall($w);
    readJobRun();
    $facts = readJobFacts($w);
    openForCustomers();
    expect($facts)->not->toBe([])->and(readJobFacts($w))->toBe($facts)->and(afterPageOf($w))->not->toHaveKey('reason');
});

it('makes no page of a call in a closed language, says why at once, and makes it when the language is open', function (): void {
    $w = afterFile('customer');
    openForCustomers('ur', 'ur-en');
    $w = readJobCall($w, AFTER_ENGLISH);
    draftWanted($w);
    draftRun(1);
    expect(draftSeen($w))->toMatchArray(['state' => 'failed', 'reason' => 'language', 'page' => null])
        ->and([$this->model->asked, $this->writer->asked, $this->second->asked])->toBe([0, 0, 0])
        ->and(DB::table('madad_pages_made')->count())->toBe(0, 'it is none of the pages of the month');

    openForCustomers('en');
    draftWanted($w);
    draftRun();
    expect(draftSeen($w)['state'])->toBe('ready')->and(DB::table('madad_pages_made')->count())->toBe(1);

    // One that is there stays when the language is closed again.
    openForCustomers();
    expect(draftSeen($w)['state'])->toBe('ready');
});

it('makes no page either when the call was read while its language was open', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $w = readJobCall($w, AFTER_ENGLISH);
    readJobRun();
    openForCustomers('ur', 'ur-en');
    draftWanted($w);
    draftRun(1);
    expect(draftSeen($w))->toMatchArray(['state' => 'failed', 'reason' => 'language'])->and($this->writer->asked)->toBe(0);
});

it('makes the page for a tester and for the owner as before', function (string $who): void {
    $w = afterFile($who);
    openForCustomers();
    $w = readJobCall($w, AFTER_ENGLISH);
    draftWanted($w);
    draftRun();
    expect(draftSeen($w)['state'])->toBe('ready');
})->with(['tester', 'owner']);

it('says of the old calls that they cannot be read now, and takes nothing for them', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $w = readJobShut(static fn (): array => readJobCall($w, AFTER_URDU, ['started_at' => now()->subDays(20), 'ended_at' => now()->subDays(20)->addMinutes(9)]));
    expect(app(ReadForFacts::class)->readOld($w['client'], $w['user'], 9.0))->toBe(1);
    readJobRun();
    $shown = OldCalls::of(Client::acrossPeople()->findOrFail($w['client']->id), $w['user'])->shown();
    expect($shown)->toMatchArray(['waiting' => 1, 'waits_for' => 'ai', 'asked' => false])->and($this->model->asked)->toBe(0);
});

it('holds up no other call of the file, however long its language stays closed', function (): void {
    $w = afterFile('customer');
    openForCustomers('en');
    $w = readJobShut(static fn (): array => readJobCall($w, AFTER_ENGLISH, ['started_at' => now()->subDays(20), 'ended_at' => now()->subDays(20)->addMinutes(9)]));
    $closed = readJobCall($w, AFTER_URDU);
    readJobRun();
    $this->travel(8)->days();
    $calls = OldCalls::of(Client::acrossPeople()->findOrFail($w['client']->id), $w['user']);

    // Nobody asked for the one that waits, so the other one is offered, and Stop is not for it.
    $shown = $calls->shown();
    expect($shown)->toMatchArray(['asked' => false, 'waiting' => 1])->and($shown['offer']['calls'] ?? null)->toBe(1);
    $calls->stop();
    expect($calls->shown())->toMatchArray(['asked' => false, 'waiting' => 1]);

    $calls->read(1, 9.0);
    readJobRun();
    expect($this->model->asked)->toBe(1)->and($calls->shown())->toMatchArray(['asked' => false, 'waiting' => 1, 'done' => 1, 'offer' => null]);
    // In the list of what the file knows no word stands beside it: nobody reads it now, and it was not read.
    $sources = array_column(Teach::of(Client::acrossPeople()->findOrFail($w['client']->id))->sources()['sources'], 'state', 'id');
    expect($sources)->toMatchArray([$closed['session']->id => null, $w['session']->id => 'read']);

    openForCustomers('en', 'ur', 'ur-en');
    $this->travel(1)->days();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->asked)->toBe(2)->and($calls->shown())->toMatchArray(['waiting' => 0, 'done' => 2]);
});

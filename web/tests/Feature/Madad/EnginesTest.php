<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\Madad\CallRights;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The engines, judges and models that get something of a call (App\Services\Madad\Engines): each has one row, only a complete
| one that is switched on is used, and the relay hears of it with its next question. The rows here are made up; the last part
| looks at the real ones.
*/

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

uses(ApiClient::class);

beforeEach(function (): void {
    $this->freezeSecond();
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
});

const PRETEND_IDS = ['pretend-ear', 'pretend-whisper', 'pretend-judge'];

const MODEL_IDS = ['claude-haiku-5-5', 'claude-sonnet-5-6', 'claude-opus-5-5'];

const WHAT_A_MODEL_READS = ['checks', 'sentences', 'web', 'agreed'];

/** The rights a call gets while this row alone is open. */
const RIGHTS_OF = [
    'pretend-ear' => ['ear2', 'again'], 'pretend-whisper' => ['ear2', 'again'], 'pretend-judge' => ['again'],
    'claude-haiku-5-5' => WHAT_A_MODEL_READS, 'claude-sonnet-5-6' => WHAT_A_MODEL_READS, 'claude-opus-5-5' => WHAT_A_MODEL_READS,
];

function enginesAnswer(): TestResponse
{
    return callQuestion('GET', '/api/internal/madad/engines')->assertOk();
}

/** @return list<string> the ids the relay gets now */
function givenIds(): array
{
    $answer = enginesAnswer();

    return [...array_keys($answer->json('engines')), ...array_keys($answer->json('models'))];
}

/** Switches [$id] on or off as the page does. */
function switchEngine(string $id, bool $on, ?int $timeoutMs = 4000): void
{
    app(Engines::class)->set($id, $on, $timeoutMs, 1);
}

/** @return list<string> the rights of the next ticket of a new call of [$device]; none when there is no ticket */
function rightsOfNextTicket(Device $device): array
{
    $call = Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id]);

    return test()->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ticket")->json('rights') ?? [];
}

describe('the answer to the relay', function (): void {
    it('names each open engine with its settings, each open model, and the room at their companies', function (): void {
        $answer = enginesAnswer();

        expect($answer->json())->toBe([
            'engines' => [
                'pretend-ear' => ['enabled' => true, 'model' => 'pretend-ear-1', 'region' => 'southeastasia', 'timeout_ms' => 4000, 'relays' => 1],
                'pretend-whisper' => ['enabled' => true, 'model' => 'pretend-whisper-2', 'timeout_ms' => 4000, 'relays' => 1],
                'pretend-judge' => ['enabled' => true, 'model' => 'pretend-judge-1', 'timeout_ms' => 4000, 'opted_out' => true, 'relays' => 1],
            ],
            'models' => array_fill_keys(MODEL_IDS, ['timeout_ms' => 4000]),
            'asks' => [],
            'companies' => [
                'azure_mai' => ['at_once' => null, 'streams' => null, 'a_minute' => 299, 'a_day' => null, 'wait_seconds' => 0],
                'groq' => ['at_once' => null, 'streams' => null, 'a_minute' => 4, 'a_day' => 49, 'wait_seconds' => 0],
                'gemini' => ['at_once' => null, 'streams' => null, 'a_minute' => null, 'a_day' => null, 'wait_seconds' => 0],
                'anthropic' => ['at_once' => null, 'streams' => null, 'a_minute' => 1999, 'a_day' => null, 'wait_seconds' => 0],
            ],
        ])->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('is empty lists and no error when nothing is open', function (): void {
        foreach (app(Engines::class)->ids() as $id) {
            switchEngine($id, false);
        }

        expect(enginesAnswer()->getContent())->toBe('{"engines":{},"models":{},"asks":{},"companies":{}}');
    });

    it('holds no key, no person and no call', function (): void {
        $device = Fx::device();
        callChecksFor($device);
        $call = Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'title' => 'SECRET-TITLE']);

        $answer = (string) enginesAnswer()->getContent();
        foreach (['pretend-key', 'key', 'SECRET-TITLE', $call->id, $device->user->email, $device->user->name, '"by"', 'price'] as $never) {
            expect($answer)->not->toContain((string) $never);
        }
    });

    it('is without an engine from the very next question on when it is switched off', function (): void {
        expect(givenIds())->toContain('pretend-ear');
        switchEngine('pretend-ear', false);
        expect(givenIds())->not->toContain('pretend-ear')->toContain('pretend-whisper');
        switchEngine('pretend-ear', true, 2000);
        expect(enginesAnswer()->json('engines.pretend-ear.timeout_ms'))->toBe(2000);
    });
});

/*
| Each field of a row, taken away. `file` changes the rows of the engines, `model` those of the models, `do` something else.
*/
dataset('a field taken away', [
    'not switched on' => ['on', ['do' => fn (string $id) => switchEngine($id, false)]],
    'never switched' => ['on', ['do' => fn (string $id) => app(SettingsRepository::class)->set("madad.engine.{$id}", null)]],
    'no time limit' => ['timeout_ms', ['do' => fn (string $id) => switchEngine($id, true, null)]],
    'a time limit of 0' => ['timeout_ms', ['do' => fn (string $id) => switchEngine($id, true, 0)]],
    'a time limit past 8 seconds' => ['timeout_ms', ['do' => fn (string $id) => switchEngine($id, true, 8001)]],
    'no price' => ['price', ['file' => ['price' => null], 'model' => 'price']],
    'nobody knows how long it is kept' => ['keeps', ['file' => ['privacy' => ['keeps' => null]], 'model' => ['keeps' => null]]],
    'nobody knows how it is deleted' => ['deletes', ['file' => ['privacy' => ['deletes' => null]], 'model' => ['deletes' => null]]],
    'nobody knows whether it trains' => ['trains', ['file' => ['privacy' => ['trains' => null]], 'model' => ['trains' => null]]],
    'it trains' => ['trains', ['file' => ['privacy' => ['trains' => true]], 'model' => ['trains' => true]]],
    'not on our privacy page' => ['privacy_page', ['file' => ['privacy' => ['on_our_page' => false]], 'model' => ['privacy_page' => false]]],
    'not built' => ['driver', ['file' => ['built' => false]]],
    'it needs something nobody here can give' => ['driver', ['file' => ['needs' => ['a contract']]]],
    'the company is closed' => ['allowed', ['do' => fn (string $id, string $company) => config(['madad.MA-04d.engines_not_allowed' => [$company]])]],
    'the list of closed companies is gone' => ['allowed', ['do' => fn () => config(['madad.MA-04d.engines_not_allowed' => null])]],
    'something is still to do at the company' => ['allowed', ['do' => fn (string $id, string $company) => config(["madad.MA-14a.to_do.{$company}" => ['Sign the contract.']])]],
    'the list of what is to do is gone' => ['allowed', ['do' => fn () => config(['madad.MA-14a.to_do' => null])]],
    'no key' => ['key', ['do' => fn (string $id, string $company) => app(EngineKeys::class)->takeAway($company)]],
]);

it('gives a row, and the rights that stand on it alone, only while no field of it is missing', function (string $part, array $change): void {
    $device = Fx::device();
    callChecksFor($device);
    foreach (app(Engines::class)->ids() as $id) {
        $company = (string) app(Engines::class)->row($id)['company'];
        $isModel = in_array($id, MODEL_IDS, true);
        if (! isset($change['do']) && ! isset($change[$isModel ? 'model' : 'file'])) {
            continue; // a model has no driver of its own here
        }
        $before = config()->all();
        // This row alone is on, so that no other one gives the right in its place.
        foreach (app(Engines::class)->ids() as $other) {
            switchEngine($other, $other === $id);
        }
        expect(givenIds())->toBe([$id])->and(rightsOfNextTicket($device))->toBe(RIGHTS_OF[$id]);

        if (isset($change['do'])) {
            $change['do']($id, $company);
        } elseif (! $isModel) {
            pretendEngines([$id => $change['file']]);
        } else {
            // By the whole list: an id with a dot in it would be read as nesting.
            $change['model'] === 'price'
                ? config(['assist.models' => array_diff_key((array) config('assist.models'), [$id => true])])
                : config(['madad.MA-14a.models' => array_replace_recursive((array) config('madad.MA-14a.models'), [$id => $change['model']])]);
        }
        expect(givenIds())->not->toContain($id, "{$id} is given without: {$part}")->and(app(Engines::class)->missing($id))->toContain($part)
            ->and(rightsOfNextTicket($device))->toBe([], "{$id} still gives a right without: {$part}");

        config($before);
        app(EngineKeys::class)->key($company) ?? app(EngineKeys::class)->saveKey($company, "pretend-key-of-{$company}-for-calls", null);
        EngineKeys::places($company) === [] || app(EngineKeys::class)->savePlace($company, EngineKeys::places($company)[0], null);
        switchEngine($id, true);
        expect(givenIds())->toContain($id);
    }
})->with('a field taken away');

it('gives no engine whose key has no place, or is the key of the transcripts', function (): void {
    app(CredentialVault::class)->forget('madad_azure_mai', 'region');
    app(CredentialVault::class)->put('groq', 'api_key', 'pretend-key-of-groq-for-calls');

    expect(givenIds())->not->toContain('pretend-ear')->not->toContain('pretend-whisper')->toContain('pretend-judge')
        ->and(app(Engines::class)->missing('pretend-ear'))->toBe(['key'])->and(app(Engines::class)->missing('pretend-whisper'))->toBe(['key']);
});

it('gives an engine that needs our opt-out only from the day somebody confirmed it', function (): void {
    $engines = app(Engines::class);
    $engines->setTrainingOff('gemini', null, 1);
    expect(givenIds())->not->toContain('pretend-judge')->and($engines->missing('pretend-judge'))->toBe(['opted_out']);

    $engines->setTrainingOff('gemini', today()->addDay()->toDateString(), 1);
    expect(givenIds())->not->toContain('pretend-judge');

    $engines->setTrainingOff('gemini', today()->toDateString(), 1);
    expect(givenIds())->toContain('pretend-judge');
});

it('knows nothing of an engine that is not in the list, whatever is saved for it', function (): void {
    switchEngine('somebody-else', true);

    expect(givenIds())->not->toContain('somebody-else')->and(app(Engines::class)->missing('somebody-else'))->toBe(Engines::PARTS)
        ->and(app(Engines::class)->row('somebody-else'))->toBeNull();
});

it('takes a right out of the next ticket when the only engine it stood on is not open any more', function (string $alone, array $others, array $rights): void {
    $device = Fx::device();
    callChecksFor($device);
    madadFlag('gt_captions', true);
    foreach ($others as $other) {
        switchEngine($other, false);
    }
    expect(array_intersect($rights, rightsOfNextTicket($device)))->toBe($rights);

    switchEngine($alone, false);
    expect(array_intersect($rights, rightsOfNextTicket($device)))->toBe([]);

    switchEngine($alone, true);
    expect(array_intersect($rights, rightsOfNextTicket($device)))->toBe($rights);
})->with([
    'the second ear' => ['pretend-ear', ['pretend-whisper'], ['ear2']],
    'listen again, by an engine' => ['pretend-whisper', ['pretend-ear', 'pretend-judge'], ['again']],
    'listen again, by a judge' => ['pretend-judge', ['pretend-ear', 'pretend-whisper'], ['again']],
    'what a model reads' => ['claude-sonnet-5-6', ['claude-haiku-5-5', 'claude-opus-5-5'], ['checks', 'sentences', 'web', 'agreed', 'translate']],
]);

it('does not let a judge or a model stand for an ear', function (): void {
    $device = Fx::device();
    callChecksFor($device);
    switchEngine('pretend-ear', false);
    switchEngine('pretend-whisper', false);
    config(['madad.MA-04d.rights.ear2.engines' => ['azure_mai', 'groq', 'gemini', 'anthropic']]);

    expect(rightsOfNextTicket($device))->toBe(['again', 'checks', 'sentences', 'web', 'agreed']);
});

describe('the real rows', function (): void {
    beforeEach(function (): void {
        $real = require config_path('madad.php');
        config(['madad.MA-14a' => $real['MA-14a'], 'madad.MA-04d' => $real['MA-04d'], 'assist.models' => (require config_path('assist.php'))['models']]);
        $this->engines = app(Engines::class);
    });

    it('are those of services/madad-engines and the models of the calls', function (): void {
        $built = [];
        foreach ([...glob(base_path('../services/madad-engines/src/engines/*.rs')) ?: [], ...glob(base_path('../services/madad-engines/src/judges/*.rs')) ?: []] as $file) {
            preg_match('/^\s*id: "([^"]+)"/m', (string) file_get_contents($file), $m) === 1 && $built[] = $m[1];
        }

        expect($built)->not->toBe([])->and($this->engines->ids())->toEqualCanonicalizing([...$built, ...MODEL_IDS]);
    });

    // Opening one is a decision: its points are done, its line in to_do is gone, and then its name goes in here.
    it('are all shut today but the models of Anthropic, even with every switch on, every key there and every opt-out confirmed', function (): void {
        foreach (array_keys(EngineKeys::COMPANIES) as $company) {
            app(EngineKeys::class)->saveKey($company, "pretend-key-of-{$company}-for-calls", null);
            EngineKeys::places($company) === [] || app(EngineKeys::class)->savePlace($company, EngineKeys::places($company)[0], null);
            $this->engines->setTrainingOff($company, today()->toDateString(), 0);
        }
        foreach ($this->engines->ids() as $id) {
            switchEngine($id, true);
        }

        expect(array_keys($this->engines->open()))->toEqualCanonicalizing(MODEL_IDS)
            // So a call gets its checks and its sentences, and nobody hears a line of it again.
            ->and(app(CallRights::class)->withEngine(CallRights::ALL))->toBe(['checks', 'sentences', 'web', 'agreed', 'translate']);
    });

    it('of Anthropic are shut without a key of their own, and each one while its switch is off', function (): void {
        $given = fn (): array => app(CallRights::class)->withEngine(CallRights::ALL);
        expect(array_keys($this->engines->open()))->toEqualCanonicalizing(MODEL_IDS);

        switchEngine('claude-haiku-5-5', false);
        expect($this->engines->missing('claude-haiku-5-5'))->toBe(['on'])->and(array_keys($this->engines->open()))->toEqualCanonicalizing(['claude-sonnet-5-6', 'claude-opus-5-5']);
        switchEngine('claude-sonnet-5-6', false);
        switchEngine('claude-opus-5-5', false);
        expect($this->engines->open())->toBe([])->and($given())->toBe([]);

        foreach (MODEL_IDS as $id) {
            switchEngine($id, true);
        }
        app(EngineKeys::class)->takeAway('anthropic');
        foreach (MODEL_IDS as $id) {
            expect($this->engines->missing($id))->toBe(['key']);
        }
        expect($given())->toBe([]);
    });

    it('of a company that keeps what it gets for days are open only while our privacy page says so', function (): void {
        $page = preg_replace('/\s+/', ' ', (string) $this->get('/privacy')->assertOk()->getContent());

        expect(Engines::toDo('anthropic'))->toBe([])
            ->and($page)->toContain('<li><strong>Anthropic (Claude)</strong> keeps the text and pictures we send for up to 30 days,');
    });

    it('of Groq wait for a higher limit in writing: its paid plan hears as little as the free one', function (): void {
        expect(Engines::toDo('groq'))->toHaveCount(1)
            ->and(Engines::toDo('groq')[0])->toStartWith('Ask Groq in writing for a higher limit')->not->toContain('Take its paid plan')
            ->and(config('madad.MA-14a.limits.groq'))->toMatchArray(['a_minute' => 10, 'a_day' => 100]);
    });

    // Its paid plan hears 100 lines a day for all customers together. OpenAI has its place (services/assist-relay/config/relay.toml, `[ears.row]`).
    it('of Groq hear no call of a customer: it is closed, and no right names it, also when nothing is left to do there', function (): void {
        foreach (config('madad.MA-04d.rights') as $right => $needs) {
            expect($needs['engines'])->not->toContain('groq', $right);
        }
        app(EngineKeys::class)->saveKey('groq', 'pretend-key-of-groq-for-calls', null);
        switchEngine('groq-whisper', true);
        config(['madad.MA-14a.to_do' => array_diff_key(config('madad.MA-14a.to_do'), ['groq' => true])]);
        // The relay gets no key of it either: a copy of the relay's settings from before still has it in its list, and it stays silent there.
        expect($this->engines->missing('groq-whisper'))->toBe(['allowed'])->and(app(EngineKeys::class)->give())->not->toHaveKey('groq');

        // Off the closed list too it is open, and still nobody's second ear: the rights do not know it.
        config(['madad.MA-04d.engines_not_allowed' => array_values(array_diff(config('madad.MA-04d.engines_not_allowed'), ['groq']))]);
        expect($this->engines->missing('groq-whisper'))->toBe([])->and(app(CallRights::class)->withEngine(['ear2', 'ear2_me', 'again']))->toBe([]);
    });

    it('of OpenAI are a second ear only once all of it is done, and our privacy page names it', function (): void {
        $ears = fn (): array => app(CallRights::class)->withEngine(['ear2', 'again']);
        app(EngineKeys::class)->saveKey('openai', 'pretend-key-of-openai-for-calls', null);
        switchEngine('gpt-transcribe', true);
        [$closed, $toDo] = [config('madad.MA-04d.engines_not_allowed'), config('madad.MA-14a.to_do')];
        $isDone = [array_values(array_diff($closed, ['openai'])), array_diff_key($toDo, ['openai' => true])];

        // As it is today, and with only one of the two done in the settings.
        foreach ([[$closed, $toDo], [$isDone[0], $toDo], [$closed, $isDone[1]]] as [$list, $points]) {
            config(['madad.MA-04d.engines_not_allowed' => $list, 'madad.MA-14a.to_do' => $points]);
            expect($this->engines->missing('gpt-transcribe'))->toContain('allowed')->and($ears())->toBe([]);
        }
        expect(implode(' ', $toDo['openai']))->toContain('for sound')->toContain('for text')->toContain('30 days');

        // Both done: its own row says that the privacy page does not name it yet, and that alone keeps it shut.
        config(['madad.MA-04d.engines_not_allowed' => $isDone[0], 'madad.MA-14a.to_do' => $isDone[1]]);
        expect($this->engines->missing('gpt-transcribe'))->not->toContain('allowed')->not->toBe([])->and($ears())->toBe([]);
    });

    it('of AssemblyAI are a second ear only once all of it is done: it is off the closed list, its points are done, and training is off', function (): void {
        $ears = fn (): array => app(CallRights::class)->withEngine(['ear2', 'again']);
        app(EngineKeys::class)->saveKey('assemblyai', 'pretend-key-of-assemblyai-for-calls', null);
        switchEngine('assemblyai-sync', true);
        $this->engines->setTrainingOff('assemblyai', today()->toDateString(), 0);
        [$closed, $toDo] = [config('madad.MA-04d.engines_not_allowed'), config('madad.MA-14a.to_do')];
        $isDone = [array_values(array_diff($closed, ['assemblyai'])), array_diff_key($toDo, ['assemblyai' => true])];

        // As it is today, and with only one of the two done in the settings.
        foreach ([[$closed, $toDo], [$isDone[0], $toDo], [$closed, $isDone[1]]] as [$list, $points]) {
            config(['madad.MA-04d.engines_not_allowed' => $list, 'madad.MA-14a.to_do' => $points]);
            expect($this->engines->missing('assemblyai-sync'))->toBe(['allowed'])->and($ears())->toBe([]);
        }

        config(['madad.MA-04d.engines_not_allowed' => $isDone[0], 'madad.MA-14a.to_do' => $isDone[1]]);
        expect($this->engines->missing('assemblyai-sync'))->toBe([])->and($ears())->toBe(['ear2', 'again']);

        $this->engines->setTrainingOff('assemblyai', null, 0);
        expect($this->engines->missing('assemblyai-sync'))->toBe(['opted_out'])->and($ears())->toBe([]);
    });

    it('of AssemblyAI wait for its own sentence on our privacy page too', function (): void {
        $page = preg_replace('/\s+/', ' ', (string) $this->get('/privacy')->assertOk()->getContent());
        $says = str_contains($page, '<li><strong>AssemblyAI</strong> keeps no live sound and no live text, and does not train its models on them.');
        $waits = array_filter(Engines::toDo('assemblyai'), fn (string $point): bool => str_starts_with($point, 'Our privacy page has to say'));

        // The sentence is true only from the day training is off. It comes in the release that takes this point out.
        expect($waits)->toHaveCount($says ? 0 : 1);
    });

    it('say for each closed company what is still to do', function (): void {
        foreach (config('madad.MA-04d.engines_not_allowed') as $company) {
            expect(Engines::toDo($company))->not->toBe([], $company);
        }
    });

    it('that stand on our privacy page by their own word are named there', function (): void {
        $names = ['soniox' => 'Soniox', 'groq' => 'Groq', 'elevenlabs' => 'ElevenLabs', 'assemblyai' => 'AssemblyAI', 'gemini' => 'Google Gemini',
            'azure_mai' => 'Microsoft Azure', 'openai' => 'OpenAI', 'echonova' => 'EchoNova', 'munsit' => 'Munsit', 'anthropic' => 'Anthropic'];
        $page = $this->get('/privacy')->assertOk()->getContent();
        $rows = array_filter(array_map($this->engines->row(...), $this->engines->ids()), fn (array $row): bool => $row['privacy_page']);

        expect($rows)->not->toBe([]);
        foreach ($rows as $row) {
            expect($page)->toContain($names[$row['company']]);
        }
    });

    it('have each limit with the page it was read on and the day', function (): void {
        foreach (config('madad.MA-14a.limits') as $company => $limits) {
            expect(array_keys(EngineKeys::COMPANIES))->toContain($company)
                ->and($limits['pages'])->each->toStartWith('https://')->and($limits['read_on'])->toMatch('/^20\d\d-\d\d-\d\d$/')
                ->and(array_filter(app(CompanyRoom::class)->of($company)))->not->toBe([], $company);
        }
    });

    it('leave the live streams of translated calls under half of what the company allows, with one number for both', function (): void {
        // 100 since 28 December 2026: 49 are under half, so 24 calls with two streams each.
        $half = app(CompanyRoom::class)->of('soniox')['streams'] * CompanyRoom::relays();
        expect($half)->toBe(49)->and(config('madad.MA-06a.open_streams'))->toBe(2 * intdiv($half, 2))->toBe(48);
    });

    it('leave the finished recordings of the customers more than half of the 25 that Soniox takes at the same time', function (): void {
        expect(app(CompanyRoom::class)->of('soniox'))->toMatchArray(['at_once' => 12, 'streams' => 49, 'a_minute' => 499]);
    });

    // A report of the relay with an id that is not there is refused whole, and its cost is booked nowhere.
    it('have each their line in the weekly numbers, at the company that is paid', function (): void {
        foreach ($this->engines->ids() as $id) {
            expect(config('madad.MA-13a.engines')[$id]['provider'] ?? null)->toBe($this->engines->row($id)['company'], $id);
        }
        // The model that is used, not the preview that may hear no customer.
        expect(config('madad.MA-13a.engines')['mai-2.5']['name'])->toBe($this->engines->row('mai-2.5')['model'])->toBe('MAI-Transcribe-2');
    });
});

it('names AssemblyAI the place of our one setting, always: without a name the call server asks in Europe', function (string $region, string $given): void {
    // Its row is closed for customers today; here it is open, with the rest of its own print.
    config(['madad.MA-14a.engines' => resource_path('madad/engines.jsonl'), 'madad.MA-14a.to_do' => [], 'madad.MA-04d.engines_not_allowed' => []]);
    app()->forgetInstance(Engines::class);
    app(EngineKeys::class)->saveKey('assemblyai', 'pretend-key-of-assemblyai-for-calls', null);
    app(SettingsRepository::class)->set('assemblyai.region', $region);
    $engines = app(Engines::class);
    $engines->setTrainingOff('assemblyai', today()->toDateString(), 0);
    $engines->set('assemblyai-sync', true, 4000, 0);

    expect($engines->give()['engines'])->toHaveKey('assemblyai-sync')
        ->and($engines->give()['engines']['assemblyai-sync']['region'] ?? null)->toBe($given);
})->with([['eu', 'eu'], ['us', 'us']]);

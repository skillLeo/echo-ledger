<?php

declare(strict_types=1);

use App\Models\Credential;
use App\Models\Setting;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CompanyRoom;
use App\Services\Madad\Costs\CallCosts;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use Illuminate\Support\Arr;
use Tests\Feature\Security\Support\ApiClient;

/*
 * What a call may ask a model for: each kind has a switch, a time limit, and the most questions and money of one call. What the
 * relay is told, and what this server asks itself, follow the switch from the next question on.
 */

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/open_engines.php';

uses(ApiClient::class);

beforeEach(function (): void {
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    callTicketsSetUp();
    openEngines();
    $this->steps = app(AiSteps::class);
    /** What the relay is told: the kinds it may ask. */
    $this->given = fn (): array => callQuestion('GET', '/api/internal/madad/engines')->assertOk()->json('asks');
});

/** Switches [$id] as the page does, with small numbers. */
function switchAsk(string $id, bool $on, int $ms = 2000, int $asks = 10, int $cents = 20): void
{
    app(AiSteps::class)->set($id, $on, $ms, $asks, $cents, 1);
}

it('has a row for each kind of question a call asks a model, and for no ear', function (): void {
    $ids = $this->steps->ids();

    expect([...AiSteps::EARS, ...$ids])->toEqualCanonicalizing(array_keys(CallCosts::STEPS))
        ->and(array_intersect(AiSteps::EARS, $ids))->toBe([])
        ->and(array_diff([...AiSteps::OURS, ...AiSteps::FIRST_WORDS, ...array_keys(AiSteps::LONGER_MS), ...array_keys(config('madad.MM-14b.asks'))], $ids))->toBe([]);
});

it('is off at the start, each kind', function (): void {
    expect(($this->given)())->toBe([]);
    foreach ($this->steps->ids() as $id) {
        expect($this->steps->row($id)['on'])->toBeFalse()->and($this->steps->missing($id))->toContain('on')->and($this->steps->ask($id, 0, 0.0, 0.0))->toBeNull();
    }
});

it('begins with numbers that are in range, hold the made-up hour, and are never more than one call may cost', function (): void {
    config(['assist.models' => (require config_path('assist.php'))['models']]); // the real prices
    $costs = app(CallCosts::class);
    $costs->engines((string) file_get_contents(resource_path('madad/engines.jsonl')));
    foreach ((array) file(resource_path('madad/made-up-hour.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $costs->add((string) $line);
    }
    $rows = collect($costs->rows())->groupBy('step');

    foreach (array_keys(config('madad.MM-14b.asks')) as $id) {
        $usual = $this->steps->usual($id);
        expect($usual)->each->toBeInt();
        foreach ($this->steps->row($id)['models'] as $model) {
            expect(app(Engines::class)->row($model)['kind'] ?? null)->toBe('model', "{$id} asks {$model}");
        }
        // Both as the comment in config/madad.php says it.
        $hour = $rows->get(CallCosts::STEPS[$id]);
        expect((int) $hour?->sum('answers') * 2.9)->toBeLessThanOrEqual($usual['most_asks'], $id)
            ->and((int) $hour?->sum('micros'))->toBeLessThanOrEqual($usual['most_cents'] * 10_000, $id)
            ->and($usual['most_cents'])->toBeLessThanOrEqual((int) config('madad.MA-04d.ticket_cents'), $id)
            ->and((int) $hour?->sum('answers') === 0)->toBe(in_array($id, ['short_reply', 'missed', 'keep_warm'], true), $id);
    }
});

it('tells the relay each kind that is on, with its models and its limits, and never those of the server itself', function (): void {
    foreach ($this->steps->ids() as $id) {
        switchAsk($id, true);
    }
    $given = ($this->given)();

    expect(array_keys($given))->toEqualCanonicalizing(array_values(array_diff(array_keys(config('madad.MM-14b.asks')), AiSteps::OURS)))
        ->and($given['translation'])->toBe(['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 2000, 'most_asks' => 10, 'most_cents' => 20])
        ->and($given['sentence']['models'])->toBe(['claude-opus-5-5']);
});

it('names the fast way only for the sentences, and only once somebody has switched it on', function (): void {
    $limits = ['models' => ['claude-opus-5-5'], 'timeout_ms' => 1500, 'most_asks' => 75, 'most_cents' => 130];
    $this->steps->set('sentence', true, 1500, 75, 130, 1);
    expect(($this->given)()['sentence'])->toBe($limits);
    $this->steps->set('sentence', true, 1500, 75, 130, 1, true);
    expect(($this->given)()['sentence'])->toBe([...$limits, 'fast' => true]);
    $this->steps->set('sentence', true, 1500, 75, 130, 1);
    expect(($this->given)()['sentence'])->toBe($limits);

    // The other kinds have no such way, whatever is saved, and a word that is not exactly "yes" is a no.
    $this->steps->set('short_reply', true, 1500, 75, 130, 1, true);
    app(SettingsRepository::class)->set('madad.ask.short_reply', ['on' => true, 'timeout_ms' => 1500, 'most_asks' => 75, 'most_cents' => 130, 'fast' => true]);
    expect(($this->given)()['short_reply'])->not->toHaveKey('fast');
    foreach ([null, 1, 'true', 'on', []] as $broken) {
        app(SettingsRepository::class)->set('madad.ask.sentence', ['on' => true, 'timeout_ms' => 1500, 'most_asks' => 75, 'most_cents' => 130, 'fast' => $broken]);
        expect(($this->given)()['sentence'])->toBe($limits);
    }
});

it('is gone from the relay\'s very next answer when it is switched off', function (): void {
    switchAsk('first_look', true, 1200, 1000, 15);
    switchAsk('sentence', true);
    expect(($this->given)()['first_look'])->toBe(['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 1200, 'most_asks' => 1000, 'most_cents' => 15]);

    switchAsk('first_look', false, 1200, 1000, 15);
    expect(array_keys(($this->given)()))->toBe(['sentence']);
});

it('is off when its row is broken, without a number, or with one out of range', function (mixed $saved): void {
    switchAsk('first_look', true);
    expect(($this->given)())->toHaveKey('first_look');

    app(SettingsRepository::class)->set('madad.ask.first_look', $saved);
    expect(($this->given)())->toBe([]);
})->with(function (): array {
    $good = ['on' => true, 'timeout_ms' => 1200, 'most_asks' => 10, 'most_cents' => 20];

    return [
        'nothing' => [null], 'a word' => ['on'], 'a list' => [[true, 1200, 10, 20]], 'only the switch' => [['on' => true]],
        'a switch that is a word' => [[...$good, 'on' => 'yes']], 'a switch that is a number' => [[...$good, 'on' => 1]],
        'no time limit' => [[...$good, 'timeout_ms' => null]], 'a time limit of 0' => [[...$good, 'timeout_ms' => 0]], 'one that is too long' => [[...$good, 'timeout_ms' => 10_001]],
        'no number of questions' => [array_diff_key($good, ['most_asks' => 0])], 'no question' => [[...$good, 'most_asks' => 0]], 'less than none' => [[...$good, 'most_asks' => -1]],
        'too many questions' => [[...$good, 'most_asks' => 5_001]], 'a number as a word' => [[...$good, 'most_asks' => '10']],
        'no money' => [array_diff_key($good, ['most_cents' => 0])], 'no cent' => [[...$good, 'most_cents' => 0]], 'too much money' => [[...$good, 'most_cents' => 1_001]], 'half a cent' => [[...$good, 'most_cents' => 0.5]],
    ];
});

it('saves a number out of range as none, so the kind is off', function (int $ms, int $asks, int $cents, string $part): void {
    switchAsk('first_look', true, $ms, $asks, $cents);

    expect($this->steps->missing('first_look'))->toBe([$part])->and(($this->given)())->toBe([]);
})->with([[499, 10, 20, 'timeout_ms'], [10_001, 10, 20, 'timeout_ms'], [1200, 0, 20, 'most_asks'], [1200, 5_001, 20, 'most_asks'], [1200, 10, 0, 'most_cents'], [1200, 10, 1_001, 'most_cents']]);

it('asks nothing of a kind that nobody knows, that listens, or for which no model is chosen', function (string $id): void {
    app(SettingsRepository::class)->set("madad.ask.{$id}", ['on' => true, 'timeout_ms' => 1200, 'most_asks' => 10, 'most_cents' => 20]);

    expect(($this->given)())->toBe([])->and($this->steps->missing($id))->not->toBe([])->and($this->steps->ask($id, 0, 0.0, 0.0))->toBeNull();
})->with(['something else' => 'something_else', 'the judge' => 'judge', 'no model yet' => 'second_look']);

it('asks no model whose money the server would refuse to book', function (): void {
    $paid = config('madad.MA-13a.engines');
    $models = config('madad.MA-14a.models');
    $asked = array_merge(...array_column(config('madad.MM-14b.asks'), 'models'));

    // Those a kind asks today, and every other one an admin can open.
    expect($asked)->not->toBe([])->and(array_values(array_diff($asked, array_keys($models))))->toBe([]);
    foreach ($models as $model => $facts) {
        expect($paid[$model]['provider'] ?? null)->toBe($facts['company'], "{$model} is not in the list of what is paid");
    }
});

it('is off without its place in the settings of the server', function (mixed $all): void {
    switchAsk('first_look', true);
    config(['madad.MM-14b.asks' => $all]);

    expect(($this->given)())->toBe([])->and($this->steps->missing('first_look'))->toContain('known');
})->with(['no list' => [null], 'an empty one' => [[]], 'a broken row' => [['first_look' => 'claude-haiku-5-5']], 'no model in it' => [['first_look' => ['models' => []]]]]);

it('asks only the models that are open, and nothing when none is', function (): void {
    switchAsk('translation', true);
    switchAsk('after_call', true);
    app(Engines::class)->set('claude-haiku-5-5', false, 4000, 1);
    expect(($this->given)()['translation']['models'])->toBe(['claude-sonnet-5-6']);

    app(Engines::class)->set('claude-sonnet-5-6', false, 4000, 1);
    expect(($this->given)())->toBe([])->and($this->steps->ask('after_call', 0, 0.0, 1.0)['models'] ?? null)->toBe(['claude-opus-5-5']);

    app(EngineKeys::class)->takeAway('anthropic');
    expect($this->steps->ask('after_call', 0, 0.0, 1.0))->toBeNull()->and($this->steps->missing('after_call'))->toBe(['model']);
});

describe('a question of this server itself', function (): void {
    it('is asked until the most questions or the most money of the call is reached, whichever comes first', function (int $asks, float $cents, float $next, bool $may): void {
        switchAsk('after_call', true, 120_000, 3, 65);

        expect($this->steps->ask('after_call', $asks, $cents, $next))
            ->toBe($may ? ['models' => ['claude-opus-5-5'], 'timeout_ms' => 120_000, 'most_asks' => 3, 'most_cents' => 65] : null);
    })->with([
        'the first' => [0, 0.0, 21.6, true], 'the last' => [2, 43.2, 21.6, true], 'one more' => [3, 43.2, 1.0, false],
        'exactly all the money' => [1, 43.4, 21.6, true], 'a little over it' => [1, 43.5, 21.6, false], 'nothing left' => [1, 65.0, 0.0, false],
        'less than no question' => [-1, 0.0, 1.0, false], 'less than no money' => [0, -5.0, 1.0, false], 'a cost below nothing' => [0, 64.0, -5.0, false],
        'no number' => [0, NAN, 1.0, false], 'without end' => [0, 0.0, INF, false],
    ]);

    it('is not sent any more when somebody switched it off while the job runs', function (): void {
        switchAsk('before_call', true);
        $job = app(AiSteps::class);
        expect($job->ask('before_call', 0, 0.0, 1.0))->not->toBeNull();

        // Another request saves the switch: this job has its own copy of the settings.
        Setting::query()->where('key', 'madad.ask.before_call')->sole()->update(['value' => ['on' => false, 'timeout_ms' => 2000, 'most_asks' => 10, 'most_cents' => 20]]);
        expect($job->ask('before_call', 1, 1.0, 1.0))->toBeNull();
    });

    it('is not sent any more when somebody took the company\'s key away while the job runs', function (): void {
        switchAsk('before_call', true);
        $job = app(AiSteps::class);
        expect($job->ask('before_call', 0, 0.0, 1.0))->not->toBeNull();

        // Another request deletes the key: this job has its own copy of the keys.
        Credential::query()->where('provider', 'madad_anthropic')->sole()->delete();
        expect($job->ask('before_call', 1, 1.0, 1.0))->toBeNull();
    });

    it('is not sent while the company told us to wait, and goes to a model of another company', function (): void {
        switchAsk('after_call', true);
        app(CompanyRoom::class)->busy('anthropic', 300);
        expect($this->steps->ask('after_call', 0, 0.0, 1.0))->toBeNull();

        $this->travel(290)->seconds();
        expect($this->steps->ask('after_call', 0, 0.0, 1.0))->toBeNull();
        $this->travel(20)->seconds();
        expect($this->steps->ask('after_call', 0, 0.0, 1.0)['models'])->toBe(['claude-opus-5-5']);

        config(['madad.MA-14a.models.other-model' => ['company' => 'groq'] + config('madad.MA-14a.models.claude-opus-5-5'), 'madad.MM-14b.asks.after_call.models' => ['claude-opus-5-5', 'other-model']]);
        openEngines();
        $steps = app(AiSteps::class);
        expect($steps->ask('after_call', 0, 0.0, 1.0)['models'])->toBe(['claude-opus-5-5', 'other-model']);
        app(CompanyRoom::class)->busy('anthropic', 300);
        expect($steps->ask('after_call', 0, 0.0, 1.0)['models'])->toBe(['other-model']);
    });

    it('trusts the count it is given, so the document says how a job counts first and then asks', function (): void {
        switchAsk('after_call', true, 120_000, 3, 65);
        // Two at the same moment, both with the count from before: both may, and that is one too many.
        expect($this->steps->ask('after_call', 2, 43.0, 21.0))->not->toBeNull()->and($this->steps->ask('after_call', 2, 43.0, 21.0))->not->toBeNull();

        preg_match('/^### What the server asks itself$(.+?)^## /ms', (string) file_get_contents(base_path('../docs/MADAD_API.md')), $part);
        $places = array_map(fn (string $words): int|false => strpos($part[1], $words), ['**Count first, then ask.**', '`lockForUpdate`', 'Call `AiSteps::ask()`', 'and commit', 'Only then is the model asked']);
        $inOrder = $places;
        sort($inOrder);
        expect($places)->not->toContain(false)->toBe($inOrder);
    });

    it('is no question of the relay, and none of the relay\'s is asked here', function (): void {
        switchAsk('before_call', true);
        switchAsk('first_look', true);

        expect(array_keys(($this->given)()))->toBe(['first_look'])->and($this->steps->ask('first_look', 0, 0.0, 0.0))->toBeNull();
    });
});

it('names nobody and holds no key in what the relay gets', function (): void {
    foreach ($this->steps->ids() as $id) {
        switchAsk($id, true);
    }
    $answer = (string) callQuestion('GET', '/api/internal/madad/engines')->getContent();

    foreach (['pretend-key', '"by"', '"at"', '"on"', '"name"'] as $never) {
        expect($answer)->not->toContain($never);
    }
});

describe('the twenty seconds that were saved with the switch of "Before the call"', function (): void {
    beforeEach(function (): void {
        $this->update = require database_path('migrations/2027_04_04_000001_names_and_sentences_before_a_call_have_a_minute.php');
        $this->saved = fn (string $id = 'before_call'): ?array => Setting::query()->where('key', "madad.ask.{$id}")->first()?->value;
    });

    it('become a minute at the update, whether the row is on or off, and nothing else of it changes', function (bool $on): void {
        switchAsk('before_call', $on, 20_000, 3, 30);
        $was = ($this->saved)();
        $this->update->up();

        expect(Arr::except(($this->saved)(), ['timeout_ms', 'raised_from']))->toBe(Arr::except($was, 'timeout_ms'))
            ->and(Arr::only((array) app(AiSteps::class)->row('before_call'), ['on', 'timeout_ms', 'most_asks', 'most_cents']))->toBe(['on' => $on, 'timeout_ms' => 60_000, 'most_asks' => 3, 'most_cents' => 30]);

        // Run once more it finds nothing to do, and the way back gives the row as it was.
        $raised = ($this->saved)();
        $this->update->up();
        expect(($this->saved)())->toBe($raised);
        $this->update->down();
        expect(($this->saved)())->toBe($was);
    })->with(['on' => true, 'off' => false]);

    it('leaves every other number as it is, and every other row', function (string $id, int $ms): void {
        switchAsk($id, true, $ms);
        $was = ($this->saved)($id);
        $this->update->up();
        expect(($this->saved)($id))->toBe($was);
        $this->update->down();
        expect(($this->saved)($id))->toBe($was);
    })->with([
        'less' => ['before_call', 19_999], 'more' => ['before_call', 20_001], 'an admin chose 45 s' => ['before_call', 45_000], 'an admin chose the minute' => ['before_call', 60_000],
        'the questions after a call' => ['after_call', 20_000],
    ]);

    it('are not brought back over a number that an admin saved after the update', function (int $ms): void {
        switchAsk('before_call', true, 20_000);
        $this->update->up();
        switchAsk('before_call', true, $ms);
        $this->update->down();

        expect(($this->saved)()['timeout_ms'])->toBe($ms);
    })->with(['another one' => 45_000, 'the same minute' => 60_000]);

    it('need no row: where nobody saved one, none is made', function (): void {
        $this->update->up();
        $this->update->down();

        expect(($this->saved)())->toBeNull();
    });
});

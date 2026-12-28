<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Enums\SessionStatus;
use App\Models\Device;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A model translates every finished line of a call, when one setting of the server names it. Without the setting nothing of it is
 * anywhere, and a named model is asked only while its company may get words of a call.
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
    // A computer: no phone has a model for every line yet.
    $this->device = Fx::device(null, ['platform' => DevicePlatform::Windows]);
    callChecksFor($this->device);
    madadFlag(['gt_captions', 'md_every_line'], true);
    $this->told = fn (): string => callQuestion('GET', '/api/internal/madad/engines')->assertOk()->getContent();
    $this->asks = fn (): array => json_decode(($this->told)(), true)['asks'];
    /** What a new call of this person may use, as its ticket says. */
    $this->rights = function (): array {
        callTicketsSetUp();
        $call = Fx::session($this->device->user, $this->device, ['status' => SessionStatus::Recording, 'workspace_id' => $this->device->workspace_id]);

        return callClaims($this->api(Fx::token($this->device))->postJson("/api/madad/calls/{$call->id}/ticket")->assertOk()->json('token'))['rights'];
    };
});

/** The setting names [$model], and everything that shuts OpenAI for our customers is open, as in our own trial. */
function everyLineBy(string $model): void
{
    config([
        'madad.MX-59.translates' => $model,
        'madad.MX-59.models.gpt-6-luna.privacy_page' => true,
        'madad.MA-04d.engines_not_allowed' => array_values(array_diff((array) config('madad.MA-04d.engines_not_allowed'), ['openai'])),
    ]);
    app(EngineKeys::class)->saveKey('openai', 'pretend-key-of-openai-for-calls', null);
    app()->forgetInstance(Engines::class);
    app(Engines::class)->set($model, true, 4000, 1);
}

it('is nowhere while the setting names no model', function (mixed $setting): void {
    $before = [($this->told)(), ($this->rights)(), app(Engines::class)->ids()];
    config(['madad.MX-59.translates' => $setting]);
    app()->forgetInstance(Engines::class);

    expect(($this->told)())->toBe($before[0])->not->toContain('every_line', 'luna')
        ->and(($this->rights)())->toBe($before[1])->toContain('translate')->not->toContain('every_line')
        ->and(app(Engines::class)->ids())->toBe($before[2]);
})->with(['as it ships' => 'soniox', 'empty' => '', 'nothing' => null, 'a slip' => 7]);

it('ships off, and with OpenAI shut twice', function (): void {
    $shipped = require config_path('madad.php');

    expect($shipped['MX-59']['translates'])->toBe('soniox')
        ->and([$shipped['MX-59']['timeout_ms'], $shipped['MX-59']['purse_cents'], $shipped['MX-59']['purse_cents_ar_ur'], $shipped['MX-59']['question']])->toBe([2000, 60, 120, null])
        ->and($shipped['MX-59']['models']['gpt-6-luna']['privacy_page'])->toBeFalse()
        ->and($shipped['MA-04d']['engines_not_allowed'])->toContain('openai');
});

it('gives the relay the named model with its limits, and the ticket the right', function (): void {
    $before = ($this->asks)();
    everyLineBy('gpt-6-luna');

    expect(($this->asks)())->toBe([...$before, 'every_line' => ['models' => ['gpt-6-luna'], 'timeout_ms' => 2000, 'most_asks' => 3000, 'most_cents' => 120]])
        ->and(json_decode(($this->told)(), true)['companies'])->toHaveKey('openai')
        ->and(($this->rights)())->toContain('translate', 'every_line');
});

it('takes a model of another company by its name, when the relay has a way to it', function (): void {
    $before = [($this->asks)(), ($this->rights)()];
    everyLineBy('claude-sonnet-5-6');
    // Slower and dearer than the first one: how long a line waits and what a call may cost are settings too.
    config(['madad.MX-59.timeout_ms' => 2600, 'madad.MX-59.purse_cents' => 130]);
    expect(($this->asks)())->toBe([...$before[0], 'every_line' => ['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 2600, 'most_asks' => 3000, 'most_cents' => 130]])
        ->and(($this->rights)())->toContain('every_line')
        ->and(app(Engines::class)->ids())->not->toContain('gpt-6-luna');

    config(['madad.MA-04d.rights.every_line.engines' => ['openai']]);
    expect(($this->asks)())->toBe($before[0])->and(($this->rights)())->toBe($before[1]);
});

it('gives the right only to the people of its own switch, which is off for everybody by itself', function (): void {
    everyLineBy('gpt-6-luna');
    [$listed, $other] = [$this->device, Fx::device(null, ['platform' => DevicePlatform::MacOs])];
    callChecksFor($other);
    $has = function (Device $device): bool {
        $this->device = $device;
        $rights = ($this->rights)();
        expect($rights)->toContain('translate');

        return in_array('every_line', $rights, true);
    };
    $flags = app(InterfaceFlags::class);
    expect(InterfaceFlags::defaultAvailability('md_every_line'))->toBe('off')
        ->and(InterfaceFlags::SERVER_ONLY)->toContain('md_every_line')
        ->and((require config_path('madad.php'))['MA-04d']['rights']['every_line']['flag'])->toBe('md_every_line');

    // The translated captions are on for everybody, and a model for every line is not part of them.
    madadFlag('md_every_line', false);
    expect([$has($listed), $has($other)])->toBe([false, false]);

    $flags->set('md_every_line', false, 0, [], [$listed->user_id], 'off');
    expect([$has($listed), $has($other)])->toBe([true, false]);
    $flags->set('md_every_line', false, 0, [], [], 'off');
    expect([$has($listed), $has($other)])->toBe([false, false]);
});

// The switch goes by the person, and the same person has a computer and a phone.
it('gives the right to a computer and to no phone, which cannot say yet that a translation has changed', function (DevicePlatform $platform, bool $has): void {
    everyLineBy('gpt-6-luna');
    $this->device->update(['platform' => $platform]);
    $rights = ($this->rights)();

    expect($rights)->toContain('translate')->and(in_array('every_line', $rights, true))->toBe($has);
})->with([
    'Windows' => [DevicePlatform::Windows, true], 'a Mac' => [DevicePlatform::MacOs, true], 'Linux' => [DevicePlatform::Linux, true],
    'Android' => [DevicePlatform::Android, false], 'an iPhone' => [DevicePlatform::Ios, false],
]);

it('never asks OpenAI for anybody while our privacy page does not name it, however much else is open', function (string $setting, array $models, array $by): void {
    // As it ships, and all that an admin can press is on: the key, the row, the switch for everybody.
    $shipped = require config_path('madad.php');
    everyLineBy('gpt-6-luna');
    app(Engines::class)->set('claude-sonnet-5-6', true, 4000, 1);
    config(['madad.MX-59.models' => $shipped['MX-59']['models'], 'madad.MX-59.translates' => $setting]);
    app()->forgetInstance(Engines::class);

    // Neither its name nor its key reaches the relay, in no direction and as no stand-in.
    expect(($this->told)())->not->toContain('luna')->not->toContain('openai')
        ->and(app(Engines::class)->missing('gpt-6-luna'))->toBe(['privacy_page'])
        ->and(($this->asks)()['every_line']['models'] ?? null)->toBe($models)
        ->and(($this->asks)()['every_line']['by_direction'] ?? [])->toBe($by)
        // Sonnet goes on alone where it is named.
        ->and(($this->rights)())->toContain('every_line');
})->with([
    'the setting for customers' => ['gpt-6-luna; ar-en ar-ur ur-ar ur-en=claude-sonnet-5-6,gpt-6-luna', [],
        ['ar-en' => ['claude-sonnet-5-6'], 'ar-ur' => ['claude-sonnet-5-6'], 'ur-ar' => ['claude-sonnet-5-6'], 'ur-en' => ['claude-sonnet-5-6']]],
    'behind Sonnet for every line' => ['claude-sonnet-5-6,gpt-6-luna', ['claude-sonnet-5-6'], []],
]);

it('says that our privacy page names a company only when it does', function (): void {
    $page = strip_tags($this->get('/privacy')->assertOk()->getContent());
    $names = ['openai' => 'OpenAI'];

    foreach ((require config_path('madad.php'))['MX-59']['models'] as $model => $facts) {
        expect($names)->toHaveKey($facts['company']);
        expect($facts['privacy_page'] && ! str_contains($page, $names[$facts['company']]))->toBeFalse("{$model}: the page does not name its company");
    }
});

it('names two models, and the second one stands in for the first', function (): void {
    $before = [($this->asks)(), ($this->rights)()];
    everyLineBy('gpt-6-luna');
    app(Engines::class)->set('claude-sonnet-5-6', true, 4000, 1);
    $asks = function (string $setting): array {
        config(['madad.MX-59.translates' => $setting]);
        app()->forgetInstance(Engines::class);

        return ($this->asks)()['every_line'] ?? [];
    };
    // Each asks for itself, as often as any kind may, and both are paid by one purse.
    $both = ['models' => ['claude-sonnet-5-6', 'gpt-6-luna'], 'timeout_ms' => 2000, 'most_asks' => AiSteps::MAX_ASKS, 'most_cents' => 120];
    expect($asks('claude-sonnet-5-6,gpt-6-luna'))->toBe($both)->and(($this->rights)())->toContain('every_line');
    expect($asks(' claude-sonnet-5-6 , gpt-6-luna ,'))->toBe($both);

    // One of them is shut, or a slip: the other one is there alone, also when it is the second.
    $only = fn (string $model): array => ['models' => [$model], 'timeout_ms' => 2000, 'most_asks' => 3000, 'most_cents' => 120];
    expect($asks('claude-sonnet-5-6,gpt-6-lunar'))->toBe($only('claude-sonnet-5-6'))
        ->and($asks('gpt-6-luna,gpt-6-luna'))->toBe($only('gpt-6-luna'))
        ->and($asks('soniox,gpt-6-luna'))->toBe($only('gpt-6-luna'));
    app(EngineKeys::class)->takeAway('openai');
    expect($asks('claude-sonnet-5-6,gpt-6-luna'))->toBe($only('claude-sonnet-5-6'));

    expect($asks(' , '))->toBe([])->and(($this->asks)())->toBe($before[0])->and(($this->rights)())->toBe($before[1]);
});

it('names a translator for each direction, and everybody else has the one for every line', function (): void {
    $before = [($this->asks)(), ($this->rights)()];
    everyLineBy('gpt-6-luna');
    app(Engines::class)->set('claude-sonnet-5-6', true, 4000, 1);
    $asks = function (string $setting): array {
        config(['madad.MX-59.translates' => $setting]);
        app()->forgetInstance(Engines::class);

        return ($this->asks)()['every_line'] ?? [];
    };
    $limits = fn (int $asks): array => ['timeout_ms' => 2000, 'most_asks' => $asks, 'most_cents' => 120];
    [$dear, $cheap] = [['claude-sonnet-5-6'], ['gpt-6-luna']];
    $theirs = ['ar-en' => $dear, 'ar-ur' => $dear, 'ur-ar' => $dear];

    // One model for a line, wherever it goes, is one question for a line.
    expect($asks('gpt-6-luna; ar-en ar-ur ur-ar=claude-sonnet-5-6'))->toBe(['models' => $cheap, ...$limits(3000), 'by_direction' => $theirs])
        ->and(($this->rights)())->toContain('every_line');
    expect($asks(" ar-en  ar-ur = claude-sonnet-5-6 ;ur-ar=claude-sonnet-5-6;\n gpt-6-luna;"))->toBe(['models' => $cheap, ...$limits(3000), 'by_direction' => $theirs]);
    // Two for one direction, and none for another: there the engine that hears translates.
    expect($asks('gpt-6-luna; ar-en=claude-sonnet-5-6,gpt-6-luna; en-ur=soniox'))
        ->toBe(['models' => $cheap, ...$limits(AiSteps::MAX_ASKS), 'by_direction' => ['ar-en' => [...$dear, ...$cheap], 'en-ur' => []]]);
    // Only directions: every other line stays with the engine that hears.
    expect($asks('ar-en=gpt-6-luna'))->toBe(['models' => [], ...$limits(3000), 'by_direction' => ['ar-en' => $cheap]])
        ->and(app(Engines::class)->ids())->toContain('gpt-6-luna');

    // The model of a direction is shut. Nobody takes its place who was not named for it.
    app(Engines::class)->set('claude-sonnet-5-6', false, 4000, 1);
    expect($asks('gpt-6-luna; ar-en=claude-sonnet-5-6; ar-ur=claude-sonnet-5-6,gpt-6-luna'))
        ->toBe(['models' => $cheap, ...$limits(3000), 'by_direction' => ['ar-en' => [], 'ar-ur' => $cheap]]);
    expect($asks('ar-en=claude-sonnet-5-6'))->toBe([])->and(($this->asks)())->toBe($before[0])->and(($this->rights)())->toBe($before[1]);
});

it('asks nobody when a direction cannot be read, or stands there twice', function (string $setting): void {
    $before = ($this->asks)();
    everyLineBy('gpt-6-luna');
    config(['madad.MX-59.translates' => $setting]);
    app()->forgetInstance(Engines::class);

    expect(($this->asks)())->toBe($before)->and(($this->rights)())->not->toContain('every_line');
})->with([
    'a language that is none' => 'gpt-6-luna; ra-en=gpt-6-luna',
    'into itself' => 'gpt-6-luna; ar-ar=gpt-6-luna',
    'no direction' => 'gpt-6-luna; =gpt-6-luna',
    'one word' => 'gpt-6-luna; ar=gpt-6-luna',
    'twice' => 'gpt-6-luna; ar-en=gpt-6-luna; ar-en ur-en=soniox',
    'two for every line' => 'gpt-6-luna; claude-sonnet-5-6',
    'two signs' => 'ar-en=ar-ur=gpt-6-luna',
]);

it('asks nobody another question than the one of the file, when no model for every line can get it', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'question');
    file_put_contents($file, json_encode(['text' => '{from} {to} {into} <line>', 'into' => ['en' => 'English']]));
    everyLineBy('gpt-6-luna');
    config(['madad.MX-59.question' => $file]);
    expect(($this->asks)()['every_line'])->toHaveKey('question');
    config(['madad.MX-59.translates' => 'ar-en=gpt-6-luna']);
    app()->forgetInstance(Engines::class);
    expect(($this->asks)())->not->toHaveKey('every_line');
    config(['madad.MX-59.question' => null]);
    expect(($this->asks)()['every_line'])->not->toHaveKey('question');
    unlink($file);
});

it('gives the relay another question from a file, letter for letter', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'question');
    $ours = fn (string $name): array => json_decode((string) file_get_contents(base_path("../services/madad-translate/data/{$name}.json")), true);
    $long = $ours('every_line_question_long');
    $other = ['text' => "Say it in {into}, from {from} to {to}.\n<line> is the line.", 'into' => ['ar' => 'Arabic, polite', 'ur' => 'Urdu with آپ']];
    everyLineBy('gpt-6-luna');
    config(['madad.MX-59.question' => $file]);
    try {
        expect($ours('every_line_question'))->toHaveKeys(['rules.ur', 'when_known'])->and($long)->toHaveKey('rules.ur');
        foreach ([$ours('every_line_question'), $long, $other, [...$other, 'when_not_known' => 'Do not show it.']] as $question) {
            // What the relay does not know stays here.
            file_put_contents($file, json_encode([...$question, 'note' => 'ours']));
            expect(($this->asks)()['every_line']['question'])->toBe($question);
        }
        // One that nobody can use is no question, and then no model is asked.
        $wrong = [
            '', '[]', 'no JSON', json_encode(['text' => $other['text']]), json_encode(['text' => $other['text'], 'into' => []]), json_encode(['text' => $other['text'], 'into' => ['ar' => ' ']]),
            json_encode(['text' => 7, 'into' => $other['into']]), json_encode(['text' => str_replace('<line>', '', $other['text']), 'into' => $other['into']]),
            json_encode(['text' => str_replace('{into}', '', $other['text']), 'into' => $other['into']]), json_encode(['text' => $other['text'].str_repeat('a', 6_000), 'into' => $other['into']]),
            json_encode([...$other, 'text_into_english' => 'Say it.']), json_encode([...$other, 'to_whom' => 'yes']), json_encode([...$other, 'last' => ' ']), json_encode([...$other, 'when_known' => 7]), json_encode([...$other, 'when_not_known' => ' ']),
            // Rules without their place in the text would be asked of nobody.
            json_encode([...$other, 'rules' => ['ur' => 'Never short.']]), json_encode([...$other, 'text' => $other['text'].'{rules}', 'rules' => []]), json_encode([...$other, 'text' => $other['text'].'{rules}', 'rules' => 'Never short.']),
            json_encode([...$other, 'examples' => ['about' => 'Some.', 'rows' => [['en' => 'a', 'ar_said' => 'a', 'ar' => 'a', 'ur' => 'a', 'into' => 'ur']]]]), json_encode([...$other, 'examples' => ['about' => 'Some.', 'rows' => [['en' => 'Yes.']]]]),
            json_encode([...$other, 'examples' => ['about' => str_repeat('a', 6_000), 'rows' => []]]),
        ];
        foreach ($wrong as $n => $text) {
            file_put_contents($file, $text);
            expect(($this->asks)())->not->toHaveKey('every_line', "file {$n}");
        }
    } finally {
        unlink($file);
    }
    expect(($this->asks)())->not->toHaveKey('every_line')->and(($this->rights)())->not->toContain('every_line');
    config(['madad.MX-59.question' => null]);
    expect(($this->asks)()['every_line'])->not->toHaveKey('question');
});

it('reads the name, the time and the money from the settings of the server', function (array $set, array $read): void {
    foreach ($set as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    try {
        $now = (require config_path('madad.php'))['MX-59'];
    } finally {
        foreach (array_keys($set) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    expect([$now['translates'], $now['timeout_ms'], $now['purse_cents'], $now['purse_cents_ar_ur']])->toBe($read);
})->with([
    'all four' => [['MADAD_TRANSLATES' => 'claude-sonnet-5-6', 'MADAD_TRANSLATES_MS' => '2600', 'MADAD_TRANSLATES_CENTS' => '90', 'MADAD_TRANSLATES_CENTS_AR_UR' => '150'], ['claude-sonnet-5-6', 2600, 90, 150]],
    'only the name' => [['MADAD_TRANSLATES' => 'gpt-6-luna'], ['gpt-6-luna', 2000, 60, 120]],
    // No number is no time and no money, and then the model is off.
    'a slip' => [['MADAD_TRANSLATES' => 'gpt-6-luna', 'MADAD_TRANSLATES_MS' => 'two', 'MADAD_TRANSLATES_CENTS' => ''], ['gpt-6-luna', 0, 0, 120]],
]);

it('is shut when one thing is missing, and all else stays as it is', function (Closure $without): void {
    $before = [($this->asks)(), ($this->rights)()];
    everyLineBy('gpt-6-luna');
    $without();
    app()->forgetInstance(Engines::class);

    expect(($this->asks)())->toBe($before[0])->and(($this->rights)())->toBe($before[1]);
})->with([
    'our privacy page does not name OpenAI' => fn () => config(['madad.MX-59.models.gpt-6-luna.privacy_page' => false]),
    'OpenAI may get nothing of a call' => fn () => config(['madad.MA-04d.engines_not_allowed' => ['openai']]),
    'something is still to do at OpenAI' => fn () => config(['madad.MA-14a.to_do' => ['openai' => ['Name it.']]]),
    'its key is gone' => fn () => app(EngineKeys::class)->takeAway('openai'),
    'its row is switched off' => fn () => app(Engines::class)->set('gpt-6-luna', false, 4000, 1),
    'nobody knows its price' => fn () => config(['assist.models' => array_diff_key((array) config('assist.models'), ['gpt-6-luna' => 1])]),
    'the name is a slip' => fn () => config(['madad.MX-59.translates' => 'gpt-6-lunar']),
    'its time is no time' => fn () => config(['madad.MX-59.timeout_ms' => 0]),
    'it has no limit for its money' => fn () => config(['madad.MX-59.purse_cents' => null]),
]);

it('is nothing without the translation itself, and stops with Madad in calls', function (): void {
    everyLineBy('gpt-6-luna');
    config(['madad.MA-04d.rights.translate' => null]);
    expect(($this->rights)())->not->toContain('translate')->not->toContain('every_line');

    app(CallSwitch::class)->set(false, 1);
    expect(app(AiSteps::class)->everyLine())->toBe([])->and(($this->asks)())->toBe([]);
});

it('lets one call of a test server cost more, and everybody else keeps the usual limit', function (?string $set, int $cents) {
    // A stronger model for every line takes more than a dollar for an hour, and then nothing would be left for the checks.
    putenv($set === null ? 'MADAD_CALL_CENTS' : "MADAD_CALL_CENTS={$set}");
    try {
        expect((require config_path('madad.php'))['MA-04d']['ticket_cents'])->toBe($cents);
    } finally {
        putenv('MADAD_CALL_CENTS');
    }
})->with([
    'nobody says anything' => [null, 150],
    'the test server' => ['500', 500],
    // A slip never takes the money of the checks away, and never opens it without an end.
    'no number' => ['five', 150], 'empty' => ['', 150], 'nothing' => ['0', 150], 'too much' => ['100000', 150],
]);

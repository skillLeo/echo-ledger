<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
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
    $this->device = Fx::device();
    callChecksFor($this->device);
    madadFlag('gt_captions', true);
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
        ->and($shipped['MX-59']['models']['gpt-6-luna']['privacy_page'])->toBeFalse()
        ->and($shipped['MA-04d']['engines_not_allowed'])->toContain('openai');
});

it('gives the relay the named model with its limits, and the ticket the right', function (): void {
    $before = ($this->asks)();
    everyLineBy('gpt-6-luna');

    expect(($this->asks)())->toBe([...$before, 'every_line' => ['models' => ['gpt-6-luna'], 'timeout_ms' => 2000, 'most_asks' => 3000, 'most_cents' => 20]])
        ->and(json_decode(($this->told)(), true)['companies'])->toHaveKey('openai')
        ->and(($this->rights)())->toContain('translate', 'every_line');
});

it('takes a model of another company by its name, once the relay has a way to it', function (): void {
    $before = [($this->asks)(), ($this->rights)()];
    everyLineBy('claude-sonnet-5-6');
    expect(($this->asks)())->toBe($before[0])->and(($this->rights)())->toBe($before[1]);

    config(['madad.MA-04d.rights.every_line.engines' => ['openai', 'anthropic']]);
    expect(($this->asks)()['every_line']['models'])->toBe(['claude-sonnet-5-6'])->and(($this->rights)())->toContain('every_line')
        ->and(app(Engines::class)->ids())->not->toContain('gpt-6-luna');
});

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
    'it has no limit for its money' => fn () => config(['madad.MX-59.most_cents' => null]),
]);

it('is nothing without the translation itself, and stops with Madad in calls', function (): void {
    everyLineBy('gpt-6-luna');
    config(['madad.MA-04d.rights.translate' => null]);
    expect(($this->rights)())->not->toContain('translate')->not->toContain('every_line');

    app(CallSwitch::class)->set(false, 1);
    expect(app(AiSteps::class)->everyLine())->toBe([])->and(($this->asks)())->toBe([]);
});

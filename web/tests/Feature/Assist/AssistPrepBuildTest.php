<?php

declare(strict_types=1);

use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistUsage;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\AccountExporter;
use App\Services\Assist\PrepLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Get ready (V23-14): one structured call turns a prep's bubbles into the preparation (prepared answers, the client
 * opening), on the tier the plan allows, within the month's prep budget; corrections, edited answers, copies, retention.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

/** @return array{0: mixed, 1: string, 2: Device} a person on [$plan] with an interview prep that has a job post */
function readyPrep(object $test, string $plan = 'pro', string $type = 'interview'): array
{
    $device = assistPerson($plan);
    $api = (fn () => $this->api(Fx::token($device)))->call($test);
    // The name Me introduces themself with (the client opening says it; a name nobody gave is left out).
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => $type, 'my_name' => $type === 'interview' ? 'Ayesha' : 'Hassam'])->json('id');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => $type === 'interview' ? 'job' : 'my_work',
        'text' => 'Sales Executive at Mehran Foods, Faisalabad. About 40 shops on one route. Route sales up 25% in 2025. Login, product list and payments done.'])->assertCreated();

    return [$api, $id, $device];
}

it('builds an interview preparation from an Urdu voice note and a photo of the CV', function () {
    $ai = fakePrepAi();
    $voice = fakePrepVoice();
    $voice->heard = 'میں نے قریشی ٹیکسٹائلز میں 2 سال سیلز کی۔';
    $voice->language = 'ur';
    $ai->imageText = 'Ayesha Khan. Sales Executive at Mehran Foods? Applying. 2 years at Qureshi Textiles, Faisalabad. About 40 shops on one route. Route sales up 25% in 2025. Field sales to shops, monthly targets.';
    $device = assistPerson('pro');
    $api = $this->api(Fx::token($device));
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => prepAudio('note.m4a', 'audio')], ['Accept' => 'application/json'])->assertCreated();
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->assertCreated();

    // Accepted at once; the queue is sync here, so it is built by the time the answer comes back.
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202)->assertJsonPath('prep.tier', 'standard');

    $prep = $api->getJson("/api/assist/preps/{$id}")->assertOk()->json('prep');
    expect($prep['status'])->toBe('ready')->and($prep['tier'])->toBe('standard')->and($prep['model'])->toBe('claude-sonnet-5-5');
    $build = collect($ai->calls)->firstWhere('call', 'build');
    expect($build['input']['meeting'])->toBe('interview')
        ->and(json_encode($build['input']['parts'], JSON_UNESCAPED_UNICODE))->toContain('قریشی')->toContain('[My CV]')->toContain('[My notes]');
    // Every number the result keeps is in what the person gave: the answer with "900 cartons" (in nothing given) is gone.
    $result = $prep['result'];
    expect(json_encode($result))->not->toContain('900')
        ->and(collect($result['questions'])->pluck('q')->all())->toBe(['Tell me about yourself.', 'How big was your route?', 'Have you used SAP?'])
        ->and($result['missing_info'])->toHaveCount(3);
    expect(mb_strlen($prep['pack']))->toBeLessThanOrEqual(20000)->and($prep['pack'])->toContain('## Your preparation')->toContain('Prepared answers');
    // The old brief fields are filled, so today's apps improve at once.
    $fields = $api->getJson("/api/assist/preps/{$id}")->json();
    expect($fields['title'])->toBe('Sales Executive at Mehran Foods')->and($fields['company'])->toBe('Mehran Foods');
    $usage = AssistUsage::query()->where('assist_prep_id', $id)->where('kind', 'prep_build')->sole();
    expect($usage->model)->toBe('claude-sonnet-5-5')->and((float) $usage->cost_usd)->toBeGreaterThan(0.0)->and($usage->assist_session_id)->toBeNull();
});

it('writes a client opening without a "left" part when nothing is left, and leaves contact details out', function () {
    fakePrepAi();
    [$api, $id] = readyPrep($this, 'pro', 'existing_client');

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    $prep = $api->getJson("/api/assist/preps/{$id}")->json('prep');
    expect($prep['result']['opening'])->toStartWith("Hi everyone, I'm Hassam.")->not->toContain('left')
        ->not->toContain('0300')->not->toContain('@example.com')
        ->and($prep['pack'])->not->toContain('hassam@example.com')
        ->and($prep['pack'])->toContain("Don't promise new work, prices or dates");
});

it('runs Light on Free whatever is asked, refuses Best on Pro with the lowest plan, and gives Business Best', function () {
    $ai = fakePrepAi();
    [$free, $id] = readyPrep($this, 'free');
    $free->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202);
    expect(collect($ai->calls)->where('call', 'build')->last()['model'])->toBe('claude-haiku-5-5');

    [$pro, $id] = readyPrep($this, 'pro');
    $pro->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(403)
        ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'prep_best')->assertJsonPath('lowest_plan', 'business');
    $pro->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'light'])->assertStatus(202);
    expect(collect($ai->calls)->where('call', 'build')->last()['model'])->toBe('claude-haiku-5-5');

    [$business, $id] = readyPrep($this, 'business');
    $business->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202);
    expect(collect($ai->calls)->where('call', 'build')->last()['model'])->toBe('claude-opus-5-5')
        ->and($business->getJson("/api/assist/preps/{$id}")->json('prep.tier'))->toBe('best');
});

it('runs Light to save the month\'s prep budget at 90 percent, and refuses past it', function () {
    $ai = fakePrepAi();
    [$api, $id, $device] = readyPrep($this, 'pro');
    $spend = fn (float $usd) => AssistUsage::query()->create(['assist_session_id' => null, 'assist_prep_id' => null, 'workspace_id' => $device->workspace_id,
        'user_id' => $device->user_id, 'suggestion_id' => 'spent-'.uniqid(), 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'light',
        'kind' => 'prep_read', 'cost_usd' => $usd, 'occurred_at' => now()]);
    // Pro's 1.50 a month: 1.40 is past 90 percent.
    $spend(1.40);

    $api->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'standard'])->assertStatus(202);
    $prep = $api->getJson("/api/assist/preps/{$id}")->json('prep');
    expect($prep['tier'])->toBe('light')->and($prep['notice'])->toBe('prep_light_to_save')
        ->and(collect($ai->calls)->where('call', 'build')->last()['model'])->toBe('claude-haiku-5-5');

    $spend(1.0);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
});

it('takes five corrections on Light, answers the sixth with corrections_used, and a new Get ready starts the count again', function () {
    $ai = fakePrepAi();
    [$api, $id] = readyPrep($this, 'pro');
    $api->postJson("/api/assist/preps/{$id}/correct", ['text' => 'x'])->assertStatus(409)->assertJsonPath('code', 'prep_not_ready');
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    for ($i = 1; $i <= 5; $i++) {
        $api->postJson("/api/assist/preps/{$id}/correct", ['text' => "It was 40 shops, not {$i}."])->assertStatus(202);
    }
    expect(collect($ai->calls)->where('call', 'correct')->pluck('model')->unique()->all())->toBe(['claude-haiku-5-5'])
        ->and($api->getJson("/api/assist/preps/{$id}")->json('prep'))->toMatchArray(['corrections_used' => 5, 'corrections_left' => 0]);
    $api->postJson("/api/assist/preps/{$id}/correct", ['text' => 'One more'])->assertStatus(429)->assertJsonPath('code', 'corrections_used');

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    $api->postJson("/api/assist/preps/{$id}/correct", ['text' => 'Again'])->assertStatus(202);
    expect(AssistUsage::query()->where('assist_prep_id', $id)->where('kind', 'prep_update')->count())->toBe(6);
});

it('keeps an answer the person edited as their own words, in the result and the pack', function () {
    fakePrepAi();
    [$api, $id] = readyPrep($this);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    $api->postJson("/api/assist/preps/{$id}/answers/1", ['text' => 'Forty shops, every week.'])->assertOk();
    $api->postJson("/api/assist/preps/{$id}/answers/99", ['text' => 'x'])->assertNotFound();

    $prep = $api->getJson("/api/assist/preps/{$id}")->json('prep');
    expect($prep['result']['questions'][1])->toMatchArray(['answer' => 'Forty shops, every week.', 'own' => true])
        ->and($prep['pack'])->toContain('Forty shops, every week. (Your words)');
});

describe('an answer in the person\'s own words', function () {
    beforeEach(function () {
        $this->ai = fakePrepAi();
        [$this->prepApi, $this->prepId] = readyPrep($this);
        $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/prepare", [])->assertStatus(202);
        $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/answers/1", ['text' => 'Forty shops, every week.'])->assertOk();
        /** What our AI answers next, with these questions in place of its usual ones; then Get ready, or a correction. */
        $this->again = function (array $questions, ?string $correct = null): array {
            $this->ai->builds = [[...prepInterviewResult(), 'questions' => $questions]];
            $correct === null ? $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/prepare", [])->assertStatus(202)
                : $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/correct", ['text' => $correct])->assertStatus(202);
            $prep = $this->prepApi->getJson("/api/assist/preps/{$this->prepId}")->json('prep');

            return [array_map(fn (array $q): array => [$q['q'], $q['answer'], $q['own']], $prep['result']['questions']), $prep['pack']];
        };
        $this->mine = ['How big was your route?', 'Forty shops, every week.', true];
        $this->asked = fn (string $q, string $answer = 'The words of our AI.'): array => ['q' => $q, 'why' => '', 'answer' => $answer, 'type' => 'duty'];
    });

    it('stays when our AI words its question differently or leaves it out, and goes into the call', function () {
        [$questions, $pack] = ($this->again)([($this->asked)('How many shops did you visit?'), ($this->asked)('Why this job?')]);

        expect($questions)->toBe([['How many shops did you visit?', 'The words of our AI.', false], $this->mine, ['Why this job?', 'The words of our AI.', false]])
            ->and($pack)->toContain('How big was your route?')->toContain('Forty shops, every week. (Your words)');
        // And the next time too.
        expect(($this->again)([])[0])->toBe([$this->mine]);
    });

    it('stands behind its question as before, whatever its capitals, and takes the place of a question that our AI gave its words to', function () {
        expect(($this->again)([($this->asked)('Why this job?'), ($this->asked)('How big was  your ROUTE?')])[0])
            ->toBe([['Why this job?', 'The words of our AI.', false], ['How big was  your ROUTE?', 'Forty shops, every week.', true]])
            ->and(($this->again)([($this->asked)('What was your route?', 'Forty shops,  every week.')])[0])->toBe([['How big was  your ROUTE?', 'Forty shops, every week.', true]]);
    });

    it('never stands at another question, though the words are the same', function () {
        $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/answers/2", ['text' => 'Forty shops, every week.'])->assertOk();

        // The first own question is left out, the second one is there: no answer moves over to it, and a question of our AI gets no "Your words".
        expect(($this->again)([($this->asked)('Have you used SAP?'), ($this->asked)('Did you travel much?', 'Forty shops, every week.'), ($this->asked)('Why this job?')])[0])
            ->toBe([['Have you used SAP?', 'Forty shops, every week.', true], $this->mine, ['Why this job?', 'The words of our AI.', false]]);
        // And when our AI answers the second one with the words of the first.
        $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/answers/0", ['text' => 'No, never.'])->assertOk();
        expect(($this->again)([($this->asked)('Have you used SAP?', 'Forty shops, every week.')])[0])->toBe([['Have you used SAP?', 'No, never.', true], $this->mine]);
    });

    it('takes the place of the last questions of our AI, when there are twelve', function () {
        $twelve = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];

        [$questions] = ($this->again)(array_map(fn (string $n): array => ($this->asked)("Is this question {$n}?"), $twelve));

        expect(array_column($questions, 0))->toBe(['Is this question one?', $this->mine[0], ...array_map(fn (string $n): string => "Is this question {$n}?", array_slice($twelve, 1, 10))])
            ->and(array_column($questions, 2))->toBe([false, true, ...array_fill(0, 10, false)]);
    });

    it('stays after a correction in which our AI loses it', function () {
        $this->ai->corrected = fn (array $result): array => [...$result, 'questions' => [($this->asked)('Why this job?')]];

        expect(($this->again)([], correct: 'The job is in Lahore.')[0])->toBe([['Why this job?', 'The words of our AI.', false], $this->mine]);
    });

    it('stays when it is saved while our AI writes', function () {
        $this->ai->duringBuild = fn () => $this->prepApi->postJson("/api/assist/preps/{$this->prepId}/answers/2", ['text' => 'I learn a new program in a week.'])->assertOk();

        [$questions] = ($this->again)([($this->asked)('Why this job?')]);

        expect($questions)->toBe([['Why this job?', 'The words of our AI.', false], $this->mine, ['Have you used SAP?', 'I learn a new program in a week.', true]]);
    });
});

it('marks a ready preparation stale when its bubbles change', function () {
    fakePrepAi();
    [$api, $id] = readyPrep($this);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    expect($api->getJson("/api/assist/preps/{$id}")->json('prep.status'))->toBe('ready');

    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'extra', 'text' => 'Notice period: one month.'])->assertCreated();

    expect($api->getJson("/api/assist/preps/{$id}")->json('prep.status'))->toBe('stale');
});

it('says when the build failed, as a code, and bills what it cost', function () {
    $ai = fakePrepAi();
    $ai->fail = true;
    [$api, $id] = readyPrep($this);

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    expect($api->getJson("/api/assist/preps/{$id}")->json('prep'))->toMatchArray(['status' => 'failed', 'error' => 'prep_unavailable']);
    expect(AssistUsage::query()->where('assist_prep_id', $id)->where('kind', 'prep_build')->sole()->outcome)->toBe('error');
});

it('copies a prep with its bubbles for the next round', function () {
    fakePrepAi();
    [$api, $id] = readyPrep($this);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    $copy = $api->postJson("/api/assist/preps/{$id}/copy")->assertCreated()->json();

    expect($copy['id'])->not->toBe($id)->and($copy['items'])->toHaveCount(1)->and($copy['prep']['status'])->toBe('none');
    expect(AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $copy['id'])->sole()->text)->toContain('Mehran Foods');
});

it('deletes preps 180 days after their meeting unless kept, with their items and files', function () {
    fakePrepAi();
    [$api, $id] = readyPrep($this);
    $kept = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'scheduled_at' => now()->subDays(200)->toAtomString()])->json('id');
    $api->patchJson("/api/assist/preps/{$kept}", ['keep' => true])->assertOk()->assertJsonPath('keep', true);
    $old = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'scheduled_at' => now()->subDays(181)->toAtomString()])->json('id');
    $api->postJson("/api/assist/preps/{$old}/items", ['section' => 'job', 'text' => 'Old'])->assertCreated();
    expect($api->getJson("/api/assist/preps/{$id}")->json('delete_after'))->not->toBeNull();

    $this->artisan('assist:prune-preps')->assertSuccessful();

    expect(AssistPrep::query()->withoutGlobalScopes()->pluck('id')->sort()->values()->all())->toBe(collect([$id, $kept])->sort()->values()->all())
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $old)->count())->toBe(0);
});

it('erases and exports the new prep data with the account', function () {
    fakePrepAi();
    [$api, $id, $device] = readyPrep($this);
    $api->post('/api/assist/library', ['file' => UploadedFile::fake()->createWithContent('cv.txt', 'CV-SECRET')], ['Accept' => 'application/json'])->assertCreated();
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    $export = app(AccountExporter::class);
    $preps = (fn () => $this->prepData(User::query()->findOrFail($device->user_id)))->call($export);
    expect(json_encode($preps, JSON_UNESCAPED_UNICODE))->toContain('Mehran Foods')->toContain('CV-SECRET');

    app(AccountEraser::class)->eraseAssistPreps(User::query()->findOrFail($device->user_id));
    expect(AssistPrepItem::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(AssistPrep::query()->withoutGlobalScopes()->withTrashed()->count())->toBe(0);
});

it('gives the prep limits in GET /api/me/entitlements, the same as every prep payload', function () {
    $device = assistPerson('free');
    $api = $this->api(Fx::token($device));

    $limits = $api->getJson('/api/me/entitlements')->assertOk()->json('limits.prep');

    expect($limits)->toBe(app(PrepLimits::class)->for($device->workspace_id, $device->user_id))
        ->and($limits)->toMatchArray(['files' => 3, 'pages' => 10, 'voice_notes' => 3, 'saved_cvs' => 1, 'tiers' => ['light'], 'default_tier' => 'light']);
});

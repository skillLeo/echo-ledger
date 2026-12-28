<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;

/*
| For the tests of the engines of calls: a made-up list of engines whose rows are complete, so that a test does not depend on
| what is allowed at the real companies today.
*/

/** The made-up rows: one engine and one judge that only listen, one engine that asks for the opt-out. */
const PRETEND_ENGINES = [
    'pretend-ear' => ['kind' => 'engine', 'vendor' => 'Microsoft', 'models' => ['pretend-ear-1', 'pretend-ear-2']],
    'pretend-whisper' => ['kind' => 'engine', 'vendor' => 'Groq', 'models' => ['pretend-whisper-2']],
    'pretend-judge' => ['kind' => 'judge', 'vendor' => 'Google', 'models' => ['pretend-judge-1'], 'needs' => ['the vendor\'s opt-out from training, then --opted-out']],
];

/**
 * The file the server reads, with these rows; [$change] puts other fields into a row.
 *
 * @param  array<string, array<string, mixed>>  $change
 */
function pretendEngines(array $change = []): void
{
    $lines = [];
    foreach (PRETEND_ENGINES as $id => $row) {
        $lines[] = json_encode(array_replace_recursive(['id' => $id, 'built' => true, 'needs' => [], 'price' => ['usd' => 0.1, 'per' => 'hour'],
            'privacy' => ['keeps' => 'nothing', 'deletes' => 'nothing', 'trains' => false, 'on_our_page' => true]], $row, $change[$id] ?? []));
    }
    $path = sys_get_temp_dir().'/engines-'.getmypid().'-'.bin2hex(random_bytes(4)).'.jsonl';
    file_put_contents($path, implode("\n", $lines)."\n");
    register_shutdown_function(static fn () => @unlink($path));
    config(['madad.MA-14a.engines' => $path]);
}

/**
 * Every made-up engine and every model of the settings with a complete row, switched on. What a test switched itself stays
 * as it is, however often this is called.
 */
function openEngines(): void
{
    if (config('madad.MA-14a.engines') === resource_path('madad/engines.jsonl')) {
        pretendEngines();
        config(['madad.MA-14a.to_do' => [], 'madad.MA-04d.engines_not_allowed' => ['munsit', 'echonova', 'openai', 'assemblyai', 'elevenlabs']]);
        // The real rights name no engine at Groq (EnginesTest, "the real rows"). The made-up one there is this list's second ear.
        foreach (['ear2', 'again'] as $right) {
            config(["madad.MA-04d.rights.{$right}.engines" => [...config("madad.MA-04d.rights.{$right}.engines"), 'groq']]);
        }
    }
    app(SettingsRepository::class)->set(SettingsRepository::GEMINI_HEARS, true); // tools load this file too, without Pest's helpers
    $keys = app(EngineKeys::class);
    foreach (['azure_mai', 'groq', 'gemini', 'anthropic'] as $company) {
        if (app(CredentialVault::class)->get('madad_'.$company, 'api_key') === null) {
            $keys->saveKey($company, "pretend-key-of-{$company}-for-calls", null);
            EngineKeys::places($company) === [] || $keys->savePlace($company, EngineKeys::places($company)[0], null);
        }
    }
    foreach ((array) config('madad.MA-14a.models') as $id => $model) {
        // A model without a price has no complete row; here each has one.
        config(['assist.models' => array_replace_recursive((array) config('assist.models'), [$id => ['price' => ['input' => 1.0, 'output' => 5.0]]])]);
    }
    $engines = app(Engines::class);
    $engines->mark('gemini') === [] && $engines->setTrainingOff('gemini', today()->toDateString(), 0);
    foreach ($engines->ids() as $id) {
        $engines->row($id)['at'] === null && $engines->set($id, true, 4000, 0);
    }
}

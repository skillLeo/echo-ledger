<?php

use App\Stt\Drivers\GeminiDriver;
use App\Stt\EngineNames;
use Symfony\Component\Finder\Finder;

it('reads a model that closed as the one that answers for it, and leaves every other name alone', function () {
    expect(EngineNames::current('universal-3-5-pro'))->toBe('assemblyai-stt-3-7')
        ->and(EngineNames::current('stt-rt-v5'))->toBe('stt-rt-v6')
        ->and(EngineNames::current('stt-async-v5'))->toBe('stt-async-v6')
        ->and(EngineNames::current('universal-2'))->toBe('universal-2')
        ->and(EngineNames::current('universal-3-6-pro'))->toBe('universal-3-6-pro');
});

it('keeps the order of a list and names each model once', function (mixed $saved, array $read) {
    expect(EngineNames::currentList($saved))->toBe($read);
})->with([
    'a closed name' => [['universal-3-5-pro', 'universal-2'], ['assemblyai-stt-3-7', 'universal-2']],
    'the old and the new name' => [['universal-2', 'universal-3-5-pro', 'assemblyai-stt-3-7'], ['universal-2', 'assemblyai-stt-3-7']],
    'blanks and other values' => [['', ' universal-2 ', null, 7], ['universal-2']],
    'no list' => ['universal-2', []],
    'nothing saved' => [null, []],
]);

it('finds no closed name in the code, the tests, the docs or the apps', function () {
    $root = dirname(__DIR__, 3);
    $closed = [...array_keys(EngineNames::RENAMED), ...array_keys(GeminiDriver::RENAMED_MODELS), 'stt-rt-v3', 'stt-async-v3', 'whisper-1"', "whisper-1'",
        'gpt-4o-transcribe', 'gpt-4o-mini-transcribe'];
    // The lists themselves and the tests of a saved old name, also that nobody can choose one.
    $may = ['web/app/Stt/EngineNames.php', 'web/app/Stt/Drivers/GeminiDriver.php', 'web/tests/Unit/EngineNamesTest.php', 'web/tests/Feature/Stt/GeminiDriverTest.php',
        'web/tests/Feature/Api/TranscribeFinalJobTest.php', 'web/tests/Feature/Admin/AdminSettingsPageTest.php', 'web/tests/Feature/Api/SonioxDriverTest.php',
        'services/madad-engines/src/registry.rs', 'services/madad-engines/tests/cli.rs',
        // The bench hears the same sound with the old engine and with the new one, and its tests play both.
        'tools/madad-bench/assemblyai_check.py', 'tools/madad-bench/test_assemblyai_check.py', 'tools/madad-bench/recordings.py', 'tools/madad-bench/test_recordings.py',
        'tools/madad-bench/match/engines.json', 'tools/madad-bench/hearing/README.md', 'tools/madad-bench/hearing/finished.py',
        'tools/madad-bench/hearing/test_finished.py'];
    // One name in a file whose other names count: the pretend engine has to refuse it.
    $mayOne = ["tools/madad-pretend-engines.test.mjs: whisper-1'"];
    $places = array_values(array_filter(['web/app', 'web/config', 'web/tests', 'docs', 'desktop/src', 'desktop/src-tauri/src', 'desktop/src-tauri/tests', 'desktop/scripts', 'mobile/app/src', 'services', 'tools'],
        fn (string $place): bool => is_dir("{$root}/{$place}")));
    $files = Finder::create()->files()->in(array_map(fn (string $place): string => "{$root}/{$place}", $places))
        ->name(['*.php', '*.md', '*.json', '*.rs', '*.ts', '*.tsx', '*.mjs', '*.js', '*.py', '*.sh', '*.ps1', '*.html', '*.kt', '*.xml'])->notPath(['#(^|/)research/#', '#(^|/)node_modules/#', '#(^|/)target/#'])->size('< 3M');
    $read = 0;
    $found = [];
    foreach ($files as $file) {
        $read++;
        $path = substr($file->getPathname(), strlen($root) + 1);
        if (in_array($path, $may, true)) {
            continue;
        }
        $text = $file->getContents();
        foreach ($closed as $name) {
            if (str_contains($text, $name) && ! in_array("{$path}: {$name}", $mayOne, true)) {
                $found[] = "{$path}: {$name}";
            }
        }
    }
    expect($places)->toContain('web/app', 'tools', 'desktop/scripts')->and($read)->toBeGreaterThan(500)->and($found)->toBe([]);
});

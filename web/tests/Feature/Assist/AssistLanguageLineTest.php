<?php

declare(strict_types=1);

use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\Text;
use App\Services\Assist\PromptPack;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Security\Support\ApiClient;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * The Urdu language line is written in Urdu script and "Roman Urdu:" in English letters (pack 1.1.3 and later), in HTTP mode as
 * on the relay: the pack says so with an example of each, and an answer whose "Urdu:" line has no Urdu-script letters
 * is counted in the log as a metric, without its words.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
});

it('says which letters each language line is written in, with an example, as the relay\'s pack', function () {
    expect(PromptPack::shipped()->systemRules())
        ->toContain('Write Urdu: lines in Urdu script, Roman Urdu: lines in English letters and Arabic: lines in Arabic script.')
        // Work words stay as people say them at work (the check accepts "وہ notice period پوچھ رہی ہیں۔").
        ->toContain('keep work and technical words in English letters as people say them at work, for example notice period, deadline, bugs, API or database')
        ->toContain('Explain the question; do not translate the answer.');
    foreach (glob(base_path('../services/assist-relay/pack/*')) ?: [] as $file) {
        expect(file_get_contents(resource_path('prompts/assist/'.basename($file))))->toBe(file_get_contents($file));
    }
    expect(PromptPack::shipped()->version())->toBe('2.2.0');
});

it('names a language line in the wrong letters as the relay does', function (string $text, ?string $metric) {
    expect(Text::languageLineProblem($text))->toBe($metric);
})->with([
    ["One month.\nUrdu: Woh notice period pooch rahi hain.", 'urdu_not_in_urdu_script'],
    ["One month.\nArabic: He asks about the notice.", 'arabic_not_in_arabic_script'],
    ["One month.\nRoman Urdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", 'roman_urdu_in_urdu_script'],
    'only letters count: a trailing Urdu full stop is not Urdu script' => ["One month.\nUrdu: Woh notice period pooch rahi hain۔", 'urdu_not_in_urdu_script'],
    'nor does it put Roman Urdu in Urdu script' => ["One month.\nRoman Urdu: Woh notice period pooch rahi hain۔", null],
    ["One month.\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", null],
    ["One month.\nUrdu: وہ notice period پوچھ رہی ہیں۔", null],
    ["One month.\nRoman Urdu: Woh notice period pooch rahi hain.", null],
    ["One month.\nArabic: يسأل عن فترة الإشعار.", null],
    ['One month.', null],
    ['Urdu: 30', null],
]);

it('counts an answer whose Urdu line is in English letters, without its words', function (string $reply, bool $counted) {
    fakeAssistModels()->on('claude-haiku-5-5', [$reply, ['usage' => [300, 0, 0, 12]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['language_help' => 'urdu']]);
    Log::spy();

    assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'What is your notice period?', 'start_ms' => 1000, 'end_ms' => 4000]);

    $logged = fn (string $message, array $context): bool => $message === 'Live Assist language line';
    if (! $counted) {
        Log::shouldNotHaveReceived('warning', $logged);

        return;
    }
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($id): bool {
        return $message === 'Live Assist language line'
            && $context['metric'] === 'urdu_not_in_urdu_script' && $context['session'] === $id && $context['model'] === 'claude-haiku-5-5'
            && ! str_contains((string) json_encode($context), 'Woh') && ! str_contains((string) json_encode($context), 'notice');
    });
})->with([
    'Urdu in English letters' => ["One month, as I said.\nUrdu: Woh notice period pooch rahi hain.", true],
    'Urdu in Urdu script' => ["One month, as I said.\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", false],
]);

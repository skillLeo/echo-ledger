<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Support\HintLine;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\DoubleCheck;
use App\Services\EngineComparison;
use App\Services\RiyalWords;
use App\Services\SettingsRepository;
use App\Services\ShortNoteCheck;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\KeytermPolicy;
use App\Stt\SttManager;
use App\Stt\TranscriptNormalizer;
use App\Support\UnsureMarkers;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class, AdminTestHelpers::class);

// Off until somebody turns it on: what each of its three values does stands in Admin/ChangeSwitchTest.
beforeEach(fn () => app(SettingsRepository::class)->set(ChangeSwitch::RIYALS, ChangeSwitch::EVERYONE));

/*
| An engine writes "reals" where a caller says "riyals". In a finished English text the word directly behind a number becomes
| "riyals", and the line keeps what the engine wrote. All calls and people are invented.
*/

/**
 * A finished call as an engine sent it, saved by the server.
 *
 * @param  list<string>|string  $lines
 * @param  array<string, mixed>  $project
 * @param  array<string, mixed>  $recording
 */
function finishedRiyalCall(array|string $lines, array $project = [], string $language = 'en', TranscriptKind $kind = TranscriptKind::Final, ?string $title = null, array $recording = []): Transcript
{
    $client = $project === [] ? null : Client::factory()->create(['name' => 'Farah Khan', ...array_diff_key($project, ['words' => 1])]);
    foreach ($project['words'] ?? [] as $word) {
        $client?->keyterms()->create(['term' => $word]);
    }
    $session = CaptureSession::factory()->create(['client_id' => $client?->id, 'title' => $title, ...($client !== null ? ['user_id' => $client->user_id] : []), ...$recording]);
    $transcript = $session->transcripts()->create(['kind' => $kind, 'provider' => SttProviderKey::AssemblyAi->value, 'status' => TranscriptStatus::Processing, 'language' => $language]);
    $segments = [];
    foreach ((array) $lines as $i => $line) {
        $words = array_map(fn (string $w, int $n): Word => new Word($w, $i * 10_000 + $n * 300, $i * 10_000 + $n * 300 + 250, 0.9), explode(' ', $line), array_keys(explode(' ', $line)));
        $segments[] = new Segment($i % 2 + 1, $i % 2 === 0 ? 'Me' : 'Client', $i * 10_000, $i * 10_000 + 9000, $line, $words);
    }

    return app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript(TranscriptNormalizer::plainText($segments), $segments, $language))->refresh();
}

/** What stands in the first line of the call afterwards. */
function firstRiyalLine(Transcript $transcript): string
{
    return $transcript->segments[0]['text'];
}

it('writes riyals directly behind a number', function (string $heard, string $shown): void {
    expect(firstRiyalLine(finishedRiyalCall($heard)))->toBe($shown);
})->with([
    ['The painting is 7,500 reals for the whole villa.', 'The painting is 7,500 riyals for the whole villa.'],
    ['At least 11,000 reels, or I sell it.', 'At least 11,000 riyals, or I sell it.'],
    ['It is two hundred reais now.', 'It is two hundred riyals now.'],
    ['He wants 40 riles a day.', 'He wants 40 riyals a day.'],
    ['Tax on a 60-reel repair.', 'Tax on a 60-riyal repair.'],
    ['We took 70,000 reals off, so 9,200 reals is left.', 'We took 70,000 riyals off, so 9,200 riyals is left.'],
    ['It was 60k reals.', 'It was 60k riyals.'],
    ['Between 50-60 Reals.', 'Between 50-60 riyals.'],
    ['Say twenty-one reals and 3.5 reals.', 'Say twenty-one riyals and 3.5 riyals.'],
    ['The price is two thousand five hundred reels.', 'The price is two thousand five hundred riyals.'],
    ['They paid us almost 2 million reels.', 'They paid us almost 2 million riyals.'],
    ['Take 5,000 reels off the invoice.', 'Take 5,000 riyals off the invoice.'],
    ['I sold the car for 32,000 reels.', 'I sold the car for 32,000 riyals.'],
    ['The price is 5,000 reels and 200 for delivery.', 'The price is 5,000 riyals and 200 for delivery.'],
    ['A 3-real fee.', 'A 3-riyal fee.'],
]);

it('changes nothing else', function (string $line): void {
    $transcript = finishedRiyalCall($line);

    expect(firstRiyalLine($transcript))->toBe($line)->and($transcript->segments[0])->not->toHaveKey('mended')->and($transcript->edited_at)->toBeNull();
})->with([
    'a price in rupees' => ['The truck is 6,600 rupees and 40 dirhams.'],
    'no number' => ['The reels are ready and it costs reals.'],
    'a word between' => ['It is 4,000 Saudi reals.'],
    'a word that only ends like a number' => ['Quality reels and often reals and someone reels.'],
    'real people' => ['We had 40 real people there.'],
    'another number' => ['That is 100, reals or not.'],
    'a dollar price' => ['It was $60 reals.'],
    'reels of cable' => ['Send 60 reels of cable.'],
    'reels as films' => ['We edited 60 reels for the video team.'],
    'films by the month' => ['How much for 10 reels a month? It is 2,000 riyals.'],
    'films by the week' => ['We post 3 reels a week on Facebook.'],
    'films in a package' => ['Our marketing package has 12 reels and 8 photos.'],
    'films of last night' => ['My cousin made five hundred reels last night.'],
    'a package of films' => ['The 10-reel package is 900 riyals.'],
    'thousands of films' => ['They have 6,000 reels on TikTok.'],
    'an account full of films' => ['The account has 1,500 reels already.'],
    'the films of a year' => ['We made 1,200 reels last year.'],
    'the films of a page' => ['She has 2,000 reels on her page.'],
    'at least so many films' => ['At least 1,100 reels by summer.'],
    'a price for films' => ['We charge 5,000 riyals for 1,200 reels.'],
    'paid for films' => ['They paid for 1,200 reels.'],
    'films that a budget allows' => ['With this budget 1,200 reels are possible.'],
    'films in a fee' => ['For this fee 1,200 reels are included.'],
    'films that were paid' => ['Now that you paid 1,200 reels were yours.'],
    'films at a discount' => ['You get 1,200 reels at a discount.'],
    'films and photos' => ['Our budget is 1,200 reels and 300 photos.'],
    'a page with films' => ['They bought the page with 2,000 reels.'],
    'reels in a year' => ['In 2025 reels were everywhere.'],
    'reels on a day' => ['On March 5 reels go online.'],
    'reels as a title' => ['They posted 12 Reels.'],
    'three reels, one film word' => ['A 3-reel campaign on Instagram.'],
]);

it('leaves reels alone when the call speaks of films elsewhere, and still mends reals', function (): void {
    $transcript = finishedRiyalCall(['We made 6,000 reels last year.', 'Nice.', 'Yes.', 'Ok.', 'Ok.', 'They are all on Instagram.', 'What is the price?', 'It is 5,000 reals.']);

    expect(array_column($transcript->segments, 'text'))->toContain('We made 6,000 reels last year.', 'It is 5,000 riyals.');
});

it('leaves reels alone when the project has the word in its list', function (): void {
    expect(firstRiyalLine(finishedRiyalCall('The price was 6,000 reels.', ['words' => ['Reels']])))->toBe('The price was 6,000 reels.')
        ->and(firstRiyalLine(finishedRiyalCall('The price was 6,000 reels.', ['words' => ['Palm']])))->toBe('The price was 6,000 riyals.')
        ->and(firstRiyalLine(finishedRiyalCall('It was 60 reals.', ['words' => ['Reels']])))->toBe('It was 60 riyals.');
});

it('writes rials in a call about Oman', function (array|string $lines, array $project = [], ?string $title = null): void {
    expect(firstRiyalLine(finishedRiyalCall($lines, $project, title: $title)))->toBe('It is 400 rials for a 60-rial repair.');
})->with([
    'the city' => [['It is 400 reals for a 60-reel repair.', 'Bring it to Muscat.']],
    'the country' => [['It is 400 reals for a 60-reel repair.', 'I am in Oman.']],
    'the people' => [['It is 400 reals for a 60-reel repair.', 'An Omani driver.']],
    'the code' => [['It is 400 reals for a 60-reel repair.', 'So 400 OMR.']],
    'the name of the project' => ['It is 400 reals for a 60-reel repair.', ['name' => 'Muscat Trading']],
    'the words of the project' => ['It is 400 reals for a 60-reel repair.', ['words' => ['Oman Steel']]],
    'the title' => ['It is 400 reals for a 60-reel repair.', [], 'Call with Oman Steel'],
]);

it('writes riyals for a person called Al Omani', function (string $name): void {
    expect(firstRiyalLine(finishedRiyalCall(['It is 400 reals.', "I am {$name}."])))->toBe('It is 400 riyals.');
})->with(['Khalid Al Omani', 'Khalid Al-Omani']);

it('changes nothing when Oman stands beside Saudi Arabia or Qatar: one rial is worth about ten riyals', function (): void {
    expect(firstRiyalLine(finishedRiyalCall(['It is 400 reals.', 'From Muscat to Riyadh.'])))->toBe('It is 400 reals.')
        ->and(firstRiyalLine(finishedRiyalCall(['It is 400 reals.', 'In Doha.'], ['name' => 'Muscat Trading'])))->toBe('It is 400 reals.');
});

it('is no disagreement with a second engine that wrote the same, or riyals', function (string $second): void {
    $transcript = finishedRiyalCall('It is 7,500 reals.');
    $marked = ShortNoteCheck::mark($transcript->segments, [1 => $second], SttProviderKey::Groq);

    expect($marked['stats']['disputed'])->toBe(0)->and($marked['segments'][0])->not->toHaveKey('check')->not->toHaveKey('uncertain')
        // The check of single lines counts "7500" and "7,500" as two, with or without riyals.
        ->and(DoubleCheck::agrees($transcript->segments[0]['text'], RiyalWords::asMended(str_replace('7500', '7,500', $second), $transcript->segments)))->toBeTrue();
})->with(['It is 7,500 reals.', 'It is 7500 reels.', 'It is 7,500 riyals.']);

it('doubts no more words than without riyals when two engines heard another number', function (array|string $first, string $second): void {
    $doubted = function (string $switch) use ($first, $second): array {
        app(SettingsRepository::class)->set(ChangeSwitch::RIYALS, $switch);
        $lines = array_map(fn (array $line): array => [...$line, 'channel' => 1], finishedRiyalCall($first)->segments);

        return ShortNoteCheck::mark($lines, [1 => $second], SttProviderKey::Groq, [1 => $second], SttProviderKey::Soniox)['stats'];
    };

    expect($doubted('everyone'))->toBe($doubted('off'));
})->with([
    'another number' => ['Yes, the villa is 7,500 reals for a month.', 'Yes, the villa is 7,000 reals for a month.'],
    'in words and in digits' => ['Yes, the villa is two hundred reals for a night.', 'Yes, the villa is 200 reals for a night.'],
    'with a k' => ['Yes, the villa is 7k reals for a month.', 'Yes, the villa is 7 k reals for a month.'],
    'a price and as many films' => [['The price is 1,200 reals for the car.', 'We made 1,200 reels last year.'], 'The price is 1,200 reals for the car. We made 1,200 reels last year.'],
    'another price in reels' => ['The price is 7,500 reels for the car.', 'The price is 7,000 reels for the car.'],
]);

it('still shows a second engine that heard another price, in its own words', function (): void {
    $marked = ShortNoteCheck::mark(finishedRiyalCall('Yes, it is 7,500 reals for the car.')->segments, [1 => 'Yes, it was 7,500 reals for the car.'], SttProviderKey::Groq);

    expect($marked['segments'][0]['check']['text'])->toContain('was')->toContain('reals')->not->toContain('riyals')
        ->and(ShortNoteCheck::mark(finishedRiyalCall('It is 7,500 reals.')->segments, [1 => 'It is 7,500 dollars.'], SttProviderKey::Groq)['stats']['disputed'])->toBe(1);
});

it('keeps the whole number that stood before the word', function (): void {
    expect(finishedRiyalCall('It is two hundred reals for the villa.')->segments[0]['mended'])->toBe([['heard' => 'two hundred reals', 'shown' => 'two hundred riyals']])
        ->and(finishedRiyalCall('It is a hundred and twenty-five thousand reals.')->segments[0]['mended'][0]['heard'])->toBe('a hundred and twenty-five thousand reals')
        ->and(finishedRiyalCall('It is 2 thousand reals.')->segments[0]['mended'][0]['heard'])->toBe('2 thousand reals');
});

it('changes nothing in a call about Brazil, and nothing when both are named', function (array|string $lines, array $project = [], string $language = 'en'): void {
    $transcript = finishedRiyalCall($lines, $project, $language);

    expect(firstRiyalLine($transcript))->toBe(((array) $lines)[0])->and($transcript->text)->not->toContain('iyal')->not->toContain('rials');
})->with([
    'the country' => [['It is 400 reals.', 'I live in Brazil.']],
    'the city' => [['It is 400 reals.', 'We are in Sao Paulo.']],
    'the city as it is written there' => [['It is 400 reais.', 'We are in São Paulo.']],
    'the people' => [['It is 400 reals.', 'A Brazilian bank.']],
    'the code' => [['It is 400 reals.', 'BRL 400.']],
    'the sign' => [['It is 400 reals.', 'R$ 400.']],
    'a Portuguese line' => [['Custa 400 reais por mês.', 'Ok.']],
    'a Portuguese text' => ['Isso custa 400 reais.', [], 'pt'],
    'the project' => ['It is 400 reals.', ['name' => 'Brazil Coffee']],
    'Oman and Brazil' => [['It is 400 reals.', 'From Oman to Brazil.']],
]);

it('touches only finished texts in English', function (string $language, TranscriptKind $kind): void {
    expect(firstRiyalLine(finishedRiyalCall('It is 400 reals.', [], $language, $kind)))->toBe('It is 400 reals.');
})->with([['ur', TranscriptKind::Final], ['ar', TranscriptKind::Final], ['en', TranscriptKind::Live], ['en', TranscriptKind::Trial]]);

it('leaves a line alone that was heard in another language', function (): void {
    $lines = [['text' => 'Son 400 reals.', 'language' => 'es'], ['text' => 'It is 400 reals.', 'language' => 'en']];

    expect(array_column(RiyalWords::inLines($lines, '')[0], 'text'))->toBe(['Son 400 reals.', 'It is 400 riyals.']);
});

it('leaves a word to a rule that the person wrote for it', function (): void {
    $rule = [['from' => 'reals', 'to' => 'SAR']];
    app(SettingsRepository::class)->set('vocabulary.replacements', [['from' => 'reels', 'to' => 'videos']]);

    expect(firstRiyalLine(finishedRiyalCall('It is 400 reals, 60 reels or 20 riles.', ['replacements' => $rule])))->toBe('It is 400 SAR, 60 videos or 20 riyals.');
});

it('keeps what the engine wrote with the line, and the time of every word', function (): void {
    $transcript = finishedRiyalCall(['It is 7,500 reals, not a 60-reel repair.', 'Ok.']);
    $line = $transcript->segments[0];

    expect($line['text'])->toBe('It is 7,500 riyals, not a 60-riyal repair.')
        ->and($line['mended'])->toBe([['heard' => '7,500 reals', 'shown' => '7,500 riyals'], ['heard' => '60-reel', 'shown' => '60-riyal']])
        ->and(array_column($line['words'], 'text'))->toBe(['It', 'is', '7,500', 'riyals,', 'not', 'a', '60-riyal', 'repair.'])
        ->and($line['words'][3]['start_ms'])->toBe(900)
        ->and($transcript->segments[1])->not->toHaveKey('mended')
        ->and($transcript->text)->toBe("Me: It is 7,500 riyals, not a 60-riyal repair.\nClient: Ok.")
        ->and($transcript->edited_at)->toBeNull()->and($transcript->revisions()->count())->toBe(0);
});

it('leaves a line that came in Hindi letters as unsure as it was, whatever words the engine gave it', function (string $heard, array $words, string $shown): void {
    $transcript = CaptureSession::factory()->create()->transcripts()
        ->create(['kind' => TranscriptKind::Final, 'provider' => SttProviderKey::AssemblyAi->value, 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    $line = new Segment(1, 'Me', 0, 9000, $heard, array_map(fn (string $word, int $n): Word => new Word($word, $n * 300, $n * 300 + 250, 0.9), $words, array_keys($words)));
    $line = app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript($heard, [$line], 'en'))->refresh()->segments[0];

    expect(UnsureMarkers::mark($line, 0.5))->toBe($shown)->and($line['uncertain'])->toBeTrue()->and($line['raw_text'])->toBe($heard)
        ->and($line['mended'])->toBe([['heard' => '7,500 reals', 'shown' => '7,500 riyals']]);
})->with([
    'its words, as they stand in the line' => ['It is नहीं 7,500 reals, for the villa', ['It', 'is', 'नहीं', '7,500', 'reals,', 'for', 'the', 'villa'], 'It is [?نہیں] 7,500 riyals, for the villa'],
    'its words without the comma' => ['It is नहीं 7,500 reals, for the villa', ['It', 'is', 'नहीं', '7,500', 'reals', 'for', 'the', 'villa'], 'It is [?نہیں] 7,500 [?riyals,] for the villa'],
    'no words' => ['It is नहीं 7,500 reals, for the villa', [], 'It is [?نہیں] 7,500 riyals, for the villa'],
    'a line that is mostly in Hindi letters' => ['यह नहीं 7,500 reals है', ['यह', 'नहीं', '7,500', 'reals', 'है'], '[?یہ نہیں 7,500 riyals ہے]'],
]);

it('keeps the note while a person edits the rest of the line, and drops it with the price', function (): void {
    $transcript = finishedRiyalCall('It is 400 reals for Ali.');
    $editor = app(TranscriptEditor::class);

    expect($editor->edit($transcript, [0 => 'It is 400 riyals for Omar.'])->segments[0]['mended'])->toHaveCount(1)
        ->and($editor->edit($transcript->fresh(), [0 => 'It is 400 dollars for Omar.'])->segments[0])->not->toHaveKey('mended')
        ->and($editor->restoreOriginal($transcript->fresh())->segments[0]['mended'])->toHaveCount(1);
});

it('is found by both words, also after its views were made', function (): void {
    [$device, $token] = $this->enroll(platform: 'windows');
    $this->asToken($token);
    $transcript = finishedRiyalCall(['Good morning.', 'It is 7,500 reals.'], recording: ['user_id' => $device->user_id, 'device_id' => $device->id]);

    foreach (['riyals' => 'riyals', 'reals' => 'riyals', '"7,500 reals"' => '7,500 riyals', '"is 7,500 reals"' => 'is 7,500 riyals'] as $asked => $marked) {
        $found = $this->getJson('/api/search?q='.urlencode($asked))->json('data');
        expect($found)->toHaveCount(1)->and($found[0]['hits'][0]['start_ms'])->toBe(10_000)->and($found[0]['hits'][0]['snippet'])->toBe('It is 7,500 riyals.');
        [$from, $length] = $found[0]['hits'][0]['highlights'][0];
        expect(mb_substr($found[0]['hits'][0]['snippet'], $from, $length))->toBe($marked);
    }
    // The words of the views are searched too, and take nothing away.
    (fn () => $this->remember($transcript, ['status' => 'ready', 'arabic' => ['صباح الخير', 'السعر']]))->call(app(TranscriptViews::class));
    expect($transcript->fresh()->search_text)->toContain('7,500 reals')->toContain('7,500 riyals')->toContain('السعر');
});

it('gives the line with its note to the apps', function (): void {
    [$device, $token] = $this->enroll(platform: 'windows');
    $this->asToken($token);
    $transcript = finishedRiyalCall('It is 7,500 reals.', recording: ['user_id' => $device->user_id, 'device_id' => $device->id]);

    $this->getJson("/api/transcripts/{$transcript->id}")->assertOk()->assertJsonPath('segments.0.text', 'It is 7,500 riyals.')
        ->assertJsonPath('segments.0.mended.0.heard', '7,500 reals');
});

it('mends a comparison run only when it becomes the transcript', function (): void {
    $run = finishedRiyalCall('It is 7,500 reals.', kind: TranscriptKind::Trial);
    expect(firstRiyalLine($run))->toBe('It is 7,500 reals.');

    app(EngineComparison::class)->useAsTranscript($run);
    $now = Transcript::query()->findOrFail($run->id);

    expect($now->kind)->toBe(TranscriptKind::Final)->and(firstRiyalLine($now))->toBe('It is 7,500 riyals.')->and($now->search_text)->toContain('7,500 reals');
});

it('shows under the line what the engine wrote', function (): void {
    Filament::setCurrentPanel('app');
    $admin = $this->signInAsAdmin();
    $transcript = finishedRiyalCall('It is 7,500 reals.', recording: ['user_id' => $admin->id]);
    $this->readyRecording($transcript->captureSession);

    $this->panelComponent(ViewCaptureSession::class, ['record' => $transcript->capture_session_id])->assertSee('The engine wrote:')->assertSee('7,500 reals');
});

/* A word list that names a currency makes an engine write it where another one was said. */

it('sends no word to an engine that is only a currency', function (string $term): void {
    $client = Client::factory()->create();
    $client->keyterms()->createMany([['term' => $term], ['term' => 'Farah Khan']]);

    expect(KeytermPolicy::toSend([$term, 'Farah Khan'], noCurrencies: true))->toBe(['Farah Khan'])
        ->and(app(SttManager::class)->keytermsFor($client))->toBe(['Farah Khan'])
        ->and(app(SttManager::class)->keytermsFor($client, neverNumbers: true))->toBe(['Farah Khan'])
        ->and($client->keytermList())->toBe([$term, 'Farah Khan']);
})->with(['riyals', 'Riyal', 'rials', 'dirhams', 'Dinar', 'rupees', 'dollars', 'euro', 'SAR', 'AED', 'Saudi riyals', 'Omani Rial', 'riyals, dirhams', 'ريال', 'الدرهم', 'ريال سعودي', 'روپے', 'ڈالر']);

it('sends no currency that is left when a number was taken out', function (string $term): void {
    checkNumbers();
    $client = Client::factory()->create();
    $client->keyterms()->create(['term' => $term]);

    expect(KeytermPolicy::toSend([$term], noCurrencies: true))->toBe([])->and(app(SttManager::class)->keytermsFor($client))->toBe([])
        ->and(app(SttManager::class)->keytermsFor($client, neverNumbers: true))->toBe([]);
})->with(['100 Saudi riyals', '500 riyals', 'five thousand Omani rials']);

it('still sends names and words that only look like a currency', function (string $term): void {
    expect(KeytermPolicy::toSend([$term], noCurrencies: true))->toBe([$term]);
})->with(['Dinar Trading', 'Saudi', 'Omani', 'CAD', 'QR', 'BD', 'Pound', 'US', 'May', 'Dirham Bank', 'فرح خان', 'Reels']);

it('says under a currency that it is not used for listening', function (): void {
    expect(HintLine::for('riyals'))->toBe('Currencies are never suggested to the engine. This is saved, but not used for listening.')
        ->and(HintLine::for('Farah Khan'))->toBeNull();
});

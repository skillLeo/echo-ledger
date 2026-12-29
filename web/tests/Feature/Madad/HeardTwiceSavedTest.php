<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Reading\FactModel;
use App\Services\TranscriptEditor;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/reading_world.php';

/*
| What only one of two engines heard is not saved as a fact of a person, on the whole way from the finished words to the file. The line
| keeps both readings, and what the person has confirmed stays. All people, days and prices are invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    $this->freezeSecond();
});

/** The second engine has heard other words in the first line, or is no longer asked about it (null). */
function heardTwiceSays(array $w, ?string $second): void
{
    $segments = $w['transcript']->refresh()->segments;
    unset($segments[0]['check']);
    $w['transcript']->update(['segments' => $second === null ? $segments : [[...$segments[0], 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]], ...array_slice($segments, 1)]]);
}

/** @return list<string> each fact of the file that can be opened: its kind, its value and the last day that keeps it */
function heardTwiceFacts(array $w): array
{
    return array_map(fn (array $fact): string => trim($fact['kind'].' '.($fact['value']['value'] ?? '').' '.($fact['value']['due'] ?? '')), readJobDoor($w)->facts());
}

it('saves no promise whose day only one engine heard, and keeps both readings of the line', function (string $line, string $second) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobFile();
    $one = readJobCall($w, [['Me', $line], ['Client', 'Good.']]);
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21']);

    $two = readJobCall($w, [['Me', $line], ['Client', 'Good.']]);
    heardTwiceSays($two, $second);
    readJobRun();

    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21'])
        ->and(readJobSource($two))->state->toBe('read')->dropped->toBe(['unclear' => 1])
        ->and($two['transcript']->refresh()->segments[0])->toMatchArray(['text' => $line, 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]])
        ->and($one['session']->id)->not->toBe($two['session']->id);
})->with([
    'en: another day' => ['I will send the photos by 21 August.', 'I will send the photos by 25 August.'],
    'en: no month' => ['I will send the photos by 21 August.', 'I will send the photos by the 21st.'],
    'ar: another day' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 25 أغسطس.'],
    'ar: no month' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 21.'],
    'ur: another day' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'],
    'ur: no month' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 21 تاریخ تک تصویریں بھیج دوں گا۔'],
]);

it('takes a promise out of the file when the second engine comes late, and brings it back when it hears the same', function () {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 21 August.'], ['Client', 'Good.']]);
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21']);

    heardTwiceSays($w, 'I will send the photos by 25 August.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe([]);

    heardTwiceSays($w, 'I will send photos by August 21.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21'])->and($this->model->asked)->toBe(1);
});

it('keeps what the person has confirmed, whatever a second engine hears later', function (string $line, string $second, string $fact) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', $line], ['Client', 'I must think about it.'], ['Me', 'The app is three thousand riyals.']]);
    readJobRun();
    $said = array_find(readJobDoor($w)->facts(), fn (array $one): bool => $one['source']['line'] === 0);
    expect(readJobDoor($w)->confirm($said['id']))->toBeTrue();

    heardTwiceSays($w, $second);
    readJobRun();
    expect(heardTwiceFacts($w))->toContain($fact);

    // Another line is corrected: the whole call is looked at once more.
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'The app is four thousand riyals.']);
    readJobRun();
    expect(heardTwiceFacts($w))->toContain($fact)->toContain('price 4000')->and($this->model->asked)->toBe(1);
})->with([
    'a promise' => ['I will send the photos by 21 August.', 'I will send the photos by 25 August.', 'promise 21-8 2027-08-21'],
    'a price' => ['The website is five thousand riyals.', 'The website is nine thousand riyals.', 'price 5000'],
]);

it('believes the words of the person: a line they corrected has no second reading any more', function () {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 21 August.'], ['Client', 'Good.']]);
    readJobRun();
    heardTwiceSays($w, 'I will send the photos by 25 August.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe([]);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'I will send the photos by 25 August.']);
    readJobRun();

    expect($w['transcript']->refresh()->segments[0])->not->toHaveKey('check')
        ->and(heardTwiceFacts($w))->toBe(['promise 25-8 2027-08-25'])->and($this->model->asked)->toBe(1);
});

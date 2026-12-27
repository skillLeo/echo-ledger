<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\FixedLines;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\OwnerWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\TwoLanguages;
use App\Services\Madad\Agreed\Draft\WritesAgain;
use App\Services\Madad\Reading\NotRead;

/*
 * The owner changes one language of a line and both say it: the day by the program, a line that code knows by code, the rest by a
 * writer that is not believed. And a line whose languages differ is written once more. No database, no clock, no network.
 */

/** A writer of the other language. [$answers] come one after the other; a NotRead is thrown. */
final class OwnersPretendWriter implements OtherWords
{
    /** @var list<array{words: array<string, string>, to: string, again: array<string, list<string>>, form: string|null}> */
    public array $asked = [];

    /** @param  list<array<string, string>|NotRead>  $answers */
    public function __construct(private array $answers = []) {}

    public function write(array $words, string $from, string $to, array $again, ?string $form, Closure $pay): array
    {
        $this->asked[] = ['words' => $words, 'to' => $to, 'again' => $again, 'form' => $form];
        $answer = array_shift($this->answers) ?? [];

        return $answer instanceof NotRead ? throw $answer : $answer;
    }
}

/** A writer of a page. [$answers] come one after the other; a NotRead is thrown. */
final class PageWriterInTurn implements PageWriter
{
    /** @var list<array<int, mixed>> */
    public array $asked = [];

    /** @var list<Closure> */
    public array $paid = [];

    /** @param  list<array<string, array<string, array{label: string, text: string}>>|Throwable>  $answers */
    public function __construct(private array $answers) {}

    public function write(array $points, array $languages, Closure $pay): array
    {
        $this->asked[] = $points;
        $this->paid[] = $pay;
        $answer = array_shift($this->answers) ?? [];

        return $answer instanceof Throwable ? throw $answer : $answer;
    }
}

/** @return array<string, array<string, string>> what stands in both languages after the owner typed [$typed] into the field "text" */
function ownerTypes(OtherWords $writer, array $typed, array $was = ['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], array $languages = ['en', 'ar'], ?string $form = null, bool $mayPay = true): array
{
    return new OwnerWords($writer)->inBoth(['text' => $typed], ['text' => $was], $languages, [], $form, $mayPay ? static fn (): array => [] : null);
}

/** @return array{0: string|null, 1: string}|null the day of the line and its words; null: the owner is asked for the day */
function ownerDay(string $text, string $lang = 'en', ?string $date = '2027-01-05', ?string $picked = null, array $since = ['2027-01-05', '2027-01-05']): ?array
{
    $typed = OwnerWords::withDay(['text' => [$lang => $text], 'date' => $picked ?? $date ?? ''], ['text' => [$lang => 'x']], $date, $since);

    return $typed === null ? null : [$typed['date'] === '' ? null : $typed['date'], $typed['text'][$lang]];
}

/** @return array{id: string, group: string, who: null, about: array<string, string>, quotes: list<array{who: null, words: string}>, program_writes: list<string>} */
function pointToWrite(string $id): array
{
    return ['id' => $id, 'group' => 'tasks', 'who' => null, 'about' => [], 'quotes' => [['who' => null, 'words' => 'x']], 'program_writes' => []];
}

/** @return array<string, array{label: string, text: string}> */
function bothOf(string $en, string $ar): array
{
    return ['en' => ['label' => 'Website', 'text' => $en], 'ar' => ['label' => 'الموقع', 'text' => $ar]];
}

// ---- The day ----------------------------------------------------------------------------------------------------------------

it('takes a day out of the words, so that the program prints it in both languages', function (string $text, string $lang, string $day, string $left) {
    expect(ownerDay($text, $lang))->toBe([$day, $left]);
})->with([
    'Friday for today' => ['Send the photos on Friday', 'en', '2027-01-08', 'Send the photos'],
    'before a second sentence' => ['Send 3 photos on Friday. Pay on delivery', 'en', '2027-01-08', 'Send 3 photos. Pay on delivery'],
    'at the beginning' => ['On Friday, send the photos', 'en', '2027-01-08', 'send the photos'],
    'with an hour' => ['Send the photos on Friday at 4 pm', 'en', '2027-01-08', 'Send the photos at 4 pm'],
    'tomorrow' => ['Send the photos tomorrow', 'en', '2027-01-06', 'Send the photos'],
    'a date' => ['Send the photos on 14 January', 'en', '2027-01-14', 'Send the photos'],
    'Arabic' => ['إرسال الصور يوم الجمعة', 'ar', '2027-01-08', 'إرسال الصور'],
    'Arabic tomorrow' => ['إرسال الصور بكرة', 'ar', '2027-01-06', 'إرسال الصور'],
    'Urdu' => ['تصاویر جمعے کو بھیجنا', 'ur', '2027-01-08', 'تصاویر بھیجنا'],
    'Urdu, the day of Friday' => ['تصاویر جمعہ کے دن بھیجنا', 'ur', '2027-01-08', 'تصاویر بھیجنا'],
]);

it('leaves words that are no day of the calendar as they were typed', function (string $text, string $lang, ?string $date) {
    expect(ownerDay($text, $lang, $date))->toBe([$date, $text]);
})->with([
    'a limit' => ['Send the photos before Friday', 'en', '2027-01-05'],
    'each week' => ['A report every Friday', 'en', null],
    'not on it' => ['No work on Friday', 'en', null],
    'from one to another' => ['Open from Sunday to Thursday', 'en', null],
    'a name with a day in it' => ['Black Friday campaign', 'en', null],
    'a day that the line has already' => ['Photos by Friday', 'en', '2027-01-08'],
    'an Arabic limit' => ['إرسال الصور قبل الجمعة', 'ar', '2027-01-05'],
    'an Urdu limit' => ['تصاویر جمعہ تک بھیجنا', 'ur', '2027-01-05'],
]);

it('asks for the day when the words can mean two, or another one than the line', function (string $text, string $lang, ?string $date, ?string $picked, array $since) {
    expect(ownerDay($text, $lang, $date, $picked, $since))->toBeNull();
})->with([
    'Friday, typed a week after the call' => ['Send the photos on Friday', 'en', null, null, ['2027-01-05', '2027-01-12']],
    'today, typed a day after the call' => ['Send the photos today', 'en', null, null, ['2027-01-05', '2027-01-06']],
    'the words say Friday, the field Monday' => ['Send the photos on Friday', 'en', '2027-01-05', '2027-01-11', ['2027-01-05', '2027-01-05']],
    'a day that stays in the words, and another one of the line' => ['Photos by Friday', 'en', '2027-01-05', null, ['2027-01-05', '2027-01-05']],
    'yesterday or tomorrow' => ['تصاویر کل', 'ur', null, null, ['2027-01-05', '2027-01-05']],
]);

it('believes the day that the owner picked when the words can mean it', function () {
    expect(ownerDay('Send the photos on Friday', date: null, picked: '2027-01-15', since: ['2027-01-05', '2027-01-12']))->toBe(['2027-01-15', 'Send the photos']);
});

// ---- The other language -----------------------------------------------------------------------------------------------------

it('needs no model for a line that code knows, and none for another number in the same words', function (array $typed, array $was, array $languages, array $both) {
    $writer = new OwnersPretendWriter;

    expect(ownerTypes($writer, $typed, $was, $languages))->toEqual(['text' => $both])->and($writer->asked)->toBe([]);
})->with([
    'a known line' => [['en' => 'Send the logo', 'ar' => 'إرسال الصور'], ['en' => 'Send the photos', 'ar' => 'إرسال الصور'], ['en', 'ar'], ['en' => 'Send the logo', 'ar' => 'إرسال الشعار']],
    'eight became nine' => [['en' => 'Two languages, 9 pages'], ['en' => 'Two languages, 8 pages', 'ar' => 'لغتان، 8 صفحات'], ['en', 'ar'], ['en' => 'Two languages, 9 pages', 'ar' => 'لغتان، 9 صفحات']],
    'eighty in Arabic' => [['en' => '80 pages'], ['en' => '8 pages', 'ar' => '8 صفحات'], ['en', 'ar'], ['en' => '80 pages', 'ar' => '80 صفحة']],
    'Urdu to Arabic' => [['ur' => '12 صفحات'], ['ur' => '8 صفحات', 'ar' => '8 صفحات'], ['ur', 'ar'], ['ur' => '12 صفحات', 'ar' => '12 صفحة']],
]);

it('asks a model for the number whose Arabic word is another one', function () {
    $writer = new OwnersPretendWriter([['text' => 'لغتان، 80 صفحة']]);

    expect(ownerTypes($writer, ['en' => 'Two languages, 80 pages'], ['en' => 'Two languages, 8 pages', 'ar' => 'لغتان، 8 صفحات']))->toBe(['text' => ['en' => 'Two languages, 80 pages', 'ar' => 'لغتان، 80 صفحة']])
        ->and($writer->asked)->toHaveCount(1);
});

it('takes the other language from a model only when code finds the same in it, and asks twice at most', function (array $answers, ?string $ar, int $asked) {
    $writer = new OwnersPretendWriter($answers);

    expect(ownerTypes($writer, ['en' => 'Sends 12 photos, not the video']))->toBe($ar === null ? [] : ['text' => ['en' => 'Sends 12 photos, not the video', 'ar' => $ar]])->and($writer->asked)->toHaveCount($asked);
})->with([
    'right at once' => [[['text' => 'إرسال 12 صورة، وليس الفيديو']], 'إرسال 12 صورة، وليس الفيديو', 1],
    'another number, then right' => [[['text' => 'إرسال 20 صورة، وليس الفيديو'], ['text' => 'إرسال 12 صورة، وليس الفيديو']], 'إرسال 12 صورة، وليس الفيديو', 2],
    'the "not" is lost two times' => [[['text' => 'إرسال 12 صورة والفيديو'], ['text' => 'إرسال 12 صورة مع الفيديو']], null, 2],
    'nothing comes back' => [[[], []], null, 2],
    'a word that no page says' => [[['text' => 'ملزم قانونًا: إرسال 12 صورة، وليس الفيديو'], []], null, 2],
    'the model is busy' => [[new NotRead('busy')], null, 1],
]);

it('tells the model what was different the last time', function () {
    $writer = new OwnersPretendWriter([['text' => 'إرسال 20 صورة'], ['text' => 'إرسال 12 صورة']]);
    ownerTypes($writer, ['en' => 'Sends 12 photos']);

    expect($writer->asked[0]['again'])->toBe([])->and($writer->asked[1]['again']['text'])->not->toBe([])->and($writer->asked[1]['words'])->toBe(['text' => 'Sends 12 photos']);
});

it('keeps the other language when the owner only put one right, and writes it anew when both were right before', function () {
    $writer = new OwnersPretendWriter([['text' => 'Sends the photos of the restaurant']]);

    expect(ownerTypes($writer, ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة'], ['en' => 'Sends 12 photos', 'ar' => 'إرسال 20 صورة']))->toBe(['text' => ['ar' => 'إرسال 12 صورة', 'en' => 'Sends 12 photos']])
        ->and($writer->asked)->toBe([])
        // Code finds no difference between a shop and a restaurant, so the old words are never taken for the new ones.
        ->and(ownerTypes($writer, ['en' => 'Sends the photos of the shop', 'ar' => 'إرسال صور المطعم'], ['en' => 'Sends the photos of the shop', 'ar' => 'إرسال صور المحل']))->toBe(['text' => ['ar' => 'إرسال صور المطعم', 'en' => 'Sends the photos of the restaurant']])
        ->and($writer->asked)->toHaveCount(1);
});

it('writes the other language of a line that has only one, when it is saved once more', function () {
    $writer = new OwnersPretendWriter([['text' => 'إرسال 12 صورة']]);

    expect(ownerTypes($writer, ['en' => 'Sends 12 photos', 'ar' => ''], ['en' => 'Sends 12 photos']))->toBe(['text' => ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة']])
        // Who writes the missing language beside the other one wants both as they are typed, and pays for nothing.
        ->and(ownerTypes($writer, ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة'], ['en' => 'Sends 12 photos']))->toBe([])
        // Who takes one language away wants the other one alone.
        ->and(ownerTypes($writer, ['en' => 'Sends 12 photos', 'ar' => ''], ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة']))->toBe([])->and($writer->asked)->toHaveCount(1);
});

it('asks nobody when there is nothing to write', function (array $typed, array $languages, bool $mayPay) {
    $writer = new OwnersPretendWriter([['text' => 'x']]);

    expect(ownerTypes($writer, $typed, languages: $languages, mayPay: $mayPay))->toBe([])->and($writer->asked)->toBe([]);
})->with([
    'one language' => [['en' => 'Sends twelve photos'], ['en'], true],
    'nothing is new' => [['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], ['en', 'ar'], true],
    'both were written' => [['en' => 'Sends twelve photos', 'ar' => 'إرسال اثنتي عشرة صورة'], ['en', 'ar'], true],
    'no model may be asked' => [['en' => 'Sends twelve photos'], ['en', 'ar'], false],
    'words that no page takes' => [['en' => 'A legally binding contract'], ['en', 'ar'], true],
]);

// ---- A woman, a man ---------------------------------------------------------------------------------------------------------

it('finds words that speak to a woman only, or to a man only', function (string $text, string $lang, ?string $form) {
    expect(HeOrShe::in($text, $lang))->toBe($form);
})->with([
    'both, Arabic' => ['إرسال الصور', 'ar', null],
    'you send, to a woman' => ['ترسلين الصور', 'ar', HeOrShe::HER],
    'you will pay, to a woman' => ['ستدفعين الإيجار', 'ar', HeOrShe::HER],
    'two designs' => ['تصميمين للشعار', 'ar', null],
    'two tickets' => ['تذكرتين إلى جدة', 'ar', null],
    'exercises' => ['تمارين كل أسبوع', 'ar', null],
    'you and we' => ['آپ اور ہم مل کر کام کریں گے', 'ur', null],
    'an insurance' => ['تأمين السيارة', 'ar', null],
    'both, Urdu' => ['تصاویر بھیجنا', 'ur', null],
    'you will send, to a woman' => ['آپ تصاویر بھیجیں گی', 'ur', HeOrShe::HER],
    'you will send, to a man' => ['آپ تصاویر بھیجیں گے', 'ur', HeOrShe::HIM],
    'in front of you' => ['آپ کے سامنے مرمت ہوگی', 'ur', null],
    'she' => ['She sends the photos', 'en', HeOrShe::HER],
]);

it('takes a form for one of the two only when the owner said which', function (?string $form, array $says) {
    $writer = new OwnersPretendWriter([['text' => 'ترسلين 12 صورة'], []]);

    expect(ownerTypes($writer, ['en' => 'Sends 12 photos'], form: $form))->toBe($says)->and($writer->asked[0]['form'])->toBe($form);
})->with([
    'a woman' => [HeOrShe::HER, ['text' => ['en' => 'Sends 12 photos', 'ar' => 'ترسلين 12 صورة']]],
    'a man' => [HeOrShe::HIM, []],
    'nobody said it' => [null, []],
]);

// ---- Written once more ------------------------------------------------------------------------------------------------------

it('has only the lines that differ written again, once, and pays in the same way', function () {
    $first = ['p1' => bothOf('8 pages', '8 صفحات'), 'p2' => bothOf('8 pages', '80 صفحة'), 'p3' => bothOf('Not in this price', 'ضمن هذا السعر'), 'p4' => []];
    $writer = new PageWriterInTurn([$first, ['p2' => bothOf('8 pages', '8 صفحات'), 'p3' => bothOf('Not in this price', 'السعر')]]);
    $pay = static fn (): array => [];
    $written = new WritesAgain($writer)->write(array_map(pointToWrite(...), ['p1', 'p2', 'p3', 'p4']), ['en', 'ar'], $pay);

    expect($writer->asked)->toHaveCount(2)->and(array_column($writer->asked[1], 'id'))->toBe(['p2', 'p3'])
        ->and($writer->asked[1][0]['again'])->toContain('did not say the same')
        ->and($writer->paid)->toBe([$pay, $pay])
        // The second answer counts only where it is right; the gates of the page see the first one of the other.
        ->and($written)->toBe([...$first, 'p2' => bothOf('8 pages', '8 صفحات')]);
});

it('keeps the first answer when the second question goes wrong', function (Throwable $wrong) {
    $first = ['p1' => bothOf('8 pages', '80 صفحة')];

    expect(new WritesAgain(new PageWriterInTurn([$first, $wrong]))->write([pointToWrite('p1')], ['en', 'ar'], static fn (): array => []))->toBe($first);
})->with(['busy' => new NotRead('busy', later: true), 'no money' => new NotRead('money')]);

it('asks once when all is right, and for a page in one language', function (array $languages, array $answer) {
    $writer = new PageWriterInTurn([$answer]);
    new WritesAgain($writer)->write([pointToWrite('p1')], $languages, static fn (): array => []);

    expect($writer->asked)->toHaveCount(1);
})->with([
    'the same' => [['en', 'ar'], ['p1' => bothOf('8 pages', '8 صفحات')]],
    'one language' => [['ar'], ['p1' => ['ar' => ['label' => 'الموقع', 'text' => '8 صفحات']]]],
    'left out on purpose' => [['en', 'ar'], []],
]);

it('passes the first question on when it fails', function () {
    new WritesAgain(new PageWriterInTurn([new NotRead('busy')]))->write([pointToWrite('p1')], ['en', 'ar'], static fn (): array => []);
})->throws(NotRead::class);

// ---- The lines that code knows ----------------------------------------------------------------------------------------------

it('says every line that it knows with the same meaning in all three languages', function () {
    $file = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/madad/words/two_languages.json'), true, flags: JSON_THROW_ON_ERROR);
    $different = [];
    foreach ([['en', 'ar'], ['en', 'ur'], ['ar', 'ur'], ['ar', 'en'], ['ur', 'en'], ['ur', 'ar']] as [$from, $to]) {
        foreach ($file['lines'] as $line) {
            foreach (str_contains($line['en'][0], '{thing}') ? $file['things'] : [[]] as $thing) {
                $text = str_replace('{thing}', $thing[$from] ?? '', $line[$from][0]);
                $says = FixedLines::say($text, $from, $to);
                $says !== null && TwoLanguages::differ($text, $from, $says, $to) === [] ?: $different[] = "{$text} | {$says}";
            }
        }
        foreach ($file['counted']['lines'] as $line) {
            foreach ([3, 10, 11, 80, 99] as $n) {
                $of = static fn (string $lang): string => str_replace('{n}', (string) $n, is_array($line[$lang]) ? $line[$lang][$n <= 10 ? 'few' : 'many'] : $line[$lang]);
                FixedLines::say($of($from), $from, $to) === $of($to) ?: $different[] = $of($from).' | '.FixedLines::say($of($from), $from, $to);
            }
        }
    }

    expect($different)->toBe([]);
});

it('knows only whole lines', function (string $text) {
    expect(FixedLines::say($text, 'en', 'ar'))->toBeNull();
})->with(['Send the logo and the photos', '2 pages', '1 pages', '8 pages, 9 photos', 'Website?', 'Website: 8 pages', '', '...']);

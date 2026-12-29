<?php

declare(strict_types=1);

use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Views\TranscriptViews;

/*
 * A translated view keeps every number, amount, percent, date and time of its line. A line whose
 * translation changes one is asked once more; if it still differs, the translation stays, marked to check.
 */

/** A value as the table compares it: 15000 and 15000.0 are the same, "15000" is not. */
function translatedValue(mixed $v): mixed
{
    return is_array($v) ? array_map(translatedValue(...), $v) : (is_int($v) || is_float($v) ? Text::key($v) : $v);
}

/** @return array<string, array{0: array<string, mixed>}> the shared translation cases, named by their id */
function translationCases(): array
{
    $rows = [];
    foreach (Book::table('translation_cases')['cases'] as $row) {
        $rows[$row['id']] = [$row];
    }

    return $rows;
}

it('finds the facts of the shared translation cases that are not the same', function (array $case) {
    $doubts = array_map(fn (Doubt $d): array => [$d->kind, $d->first?->value, $d->second?->value], KeyFacts::translated($case['source'], $case['translation'], $case['lang'], $case['to']));
    expect(translatedValue($doubts))->toBe(translatedValue($case['doubts']));
})->with(translationCases());

it('fails exactly the wrong lines of the shared translation cases in a Show as view', function (array $case) {
    // Roman Urdu is spoken in calls marked Urdu.
    $language = $case['lang'] === 'ur-Latn' ? 'ur' : $case['lang'];
    $view = ['en' => 'english', 'ur' => 'urdu'][$case['to']];
    $watched = array_filter($case['doubts'], fn (array $doubt): bool => $doubt[0] !== 'day'); // the views do not look at a lost "tomorrow"
    expect(TranscriptViews::failures($case['source'], [$view => $case['translation']], [$view], $language))->toBe($watched === [] ? [] : [$view]);
})->with(array_filter(translationCases(), fn (array $row): bool => in_array($row[0]['to'], ['en', 'ur'], true)));

it('marks a view that lost the year of a date or has one that nobody said', function (string $line, string $view, string $good, string $bad, string $language) {
    expect(TranscriptViews::failures($line, [$view => $good], [$view], $language))->toBe([])
        ->and(TranscriptViews::failures($line, [$view => $bad], [$view], $language))->toBe([$view]);
})->with([
    'lost in Latin letters' => ['کام 21 اگست سن 2026 کو ختم ہے', 'roman', 'Kaam 21 August san 2026 ko khatam hai', 'Kaam 21 August ko khatam hai', 'ur'],
    'lost, without the word for the year' => ['کام 21 اگست 2026 کو ختم ہے', 'roman', 'Kaam 21 August 2026 ko khatam hai', 'Kaam 21 August ko khatam hai', 'ur'],
    'lost in English' => ['ننتهي يوم 21 أغسطس سنة 2026', 'english', 'We finish on 21 August 2026', 'We finish on 21 August', 'ar'],
    'said by nobody' => ['ننتهي يوم 21 أغسطس', 'english', 'We finish on 21 August', 'We finish on 21 August 2026', 'ar'],
]);

it('lets a translation turn its numbers round, and still finds two that swapped their places', function () {
    $line = 'I will pay 500 dollars in 3 days';
    expect(TranscriptViews::failures($line, ['urdu' => 'میں 3 دن میں 500 ڈالر ادا کروں گا'], ['urdu'], 'en'))->toBe([])
        ->and(TranscriptViews::failures($line, ['urdu' => 'میں 500 دن میں 3 ڈالر ادا کروں گا'], ['urdu'], 'en'))->toBe(['urdu'])
        ->and(TranscriptViews::failures('12 people for three days', ['urdu' => 'بارہ دن کے لیے 3 لوگ'], ['urdu'], 'en'))->toBe(['urdu'])
        // Two amounts of the same money keep their order.
        ->and(TranscriptViews::failures('500 dollars now and 300 dollars later', ['urdu' => 'ابھی 300 ڈالر اور بعد میں 500 ڈالر'], ['urdu'], 'en'))->toBe(['urdu'])
        // Roman Urdu is the same line in other letters: nothing in it changes its place.
        ->and(TranscriptViews::failures('تین دن میں 500 ڈالر', ['roman' => '500 dollar teen din mein'], ['roman'], 'ur'))->toBe(['roman']);
});

it('finds a number that was left out of Roman Urdu or of اردو when the view shows digits', function (string $line, string $view, string $text) {
    expect(TranscriptViews::failures($line, [$view => $text], [$view], 'ur'))->toBe([$view]);
})->with([
    '10 to 15 thousand became 10' => ['دس پندرہ ہزار روپے لگیں گے', 'roman', '10 hazar rupay lagein ge'],
    'the same in اردو' => ['دس پندرہ ہزار روپے لگیں گے', 'urdu', '10 ہزار روپے لگیں گے'],
    'one of two percents' => ['بیس فیصد تیس فیصد', 'roman', '20%'],
    'a number nobody can read' => ['قیمت پچیس ہزار روپے ہے', 'roman', 'qeemat 25,0000 rupay hai'],
]);

it('knows March and May alone from the word beside them in the other language', function () {
    expect(TranscriptViews::factDoubts('The contract starts in March', 'معاہدہ مارچ میں شروع ہوگا', 'urdu', 'en'))->toBe([])
        ->and(TranscriptViews::factDoubts('يبدأ في مايو', 'It starts in May', 'english', 'ar'))->toBe([])
        ->and(TranscriptViews::factDoubts('معاہدہ مارچ میں شروع ہوگا', 'The contract starts in March', 'english', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('معاہدہ مارچ میں شروع ہوگا', 'Muahida March mein shuru hoga', 'roman', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('نبدأ في ماي', 'We start in May', 'english', 'ar'))->toBe([])
        ->and(TranscriptViews::factDoubts('معاہدہ مارچ میں شروع ہوگا', 'The contract starts soon', 'english', 'ur'))->toHaveCount(1)
        ->and(TranscriptViews::factDoubts('The contract starts in March', 'معاہدہ مئی میں شروع ہوگا', 'urdu', 'en'))->toHaveCount(1);
});

it('leaves an English line of an Urdu call alone when the view repeats it', function () {
    expect(TranscriptViews::factDoubts('So ten thousand is fine', 'So ten thousand is fine', 'urdu', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('So five thousand rupees', 'So 5,000 rupees', 'roman', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('We can do fifteen percent', 'We can do 15%', 'roman', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('So five thousand rupees', 'So 9,000 rupees', 'roman', 'ur'))->toHaveCount(1)
        ->and(TranscriptViews::factDoubts('saat lakh', 'nau lakh', 'roman', 'ur'))->toHaveCount(1);
});

it('takes a plain hour for the full hour, and three chairs for no hour', function () {
    expect(TranscriptViews::factDoubts('الاجتماع الساعة ثلاثة', 'The meeting is at three', 'english', 'ar'))->toBe([])
        ->and(TranscriptViews::factDoubts('الاجتماع الساعة ثلاثة', 'The meeting is at half past three', 'english', 'ar'))->toHaveCount(1)
        ->and(TranscriptViews::factDoubts('الاجتماع الساعة ثلاثة', 'The meeting has 3 chairs', 'english', 'ar'))->toHaveCount(1)
        ->and(TranscriptViews::factDoubts('الساعة ثلاثة نحتاج 3 كراسي', 'We need 3 chairs at three', 'english', 'ar'))->toBe([])
        ->and(TranscriptViews::factDoubts('الساعة ثلاثة نحتاج 3 كراسي', 'We need 3 chairs', 'english', 'ar'))->toHaveCount(1)
        ->and(TranscriptViews::factDoubts('Is 3 okay for you?', 'کیا تین بجے ٹھیک ہے؟', 'urdu', 'en'))->toBe([])
        ->and(TranscriptViews::factDoubts('Meeting at 3 with 5 people', 'پانچ بجے 3 لوگوں کے ساتھ میٹنگ ہے', 'urdu', 'en'))->toHaveCount(1);
});

it('has at least 60 shared translation cases, with 15,000 that became 50,000 from each language', function () {
    $cases = Book::table('translation_cases')['cases'];
    $changed = array_filter($cases, fn (array $c): bool => $c['doubts'] === [['amount', 15000, 50000]]);
    expect(count($cases))->toBeGreaterThanOrEqual(60)
        ->and(array_values(array_unique(array_column($changed, 'lang'))))->toEqualCanonicalizing(['ar', 'ur', 'en']);
});

it('fails a translation that changes 15,000 to 50,000 and passes one that keeps it, in any way of writing it', function () {
    $urdu = 'قیمت پندرہ ہزار روپے ہے';
    expect(TranscriptViews::failures($urdu, ['english' => 'The price is 50,000 rupees'], ['english'], 'ur'))->toBe(['english'])
        ->and(TranscriptViews::failures($urdu, ['english' => 'The price is 15,000 rupees'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures($urdu, ['english' => 'The price is fifteen thousand rupees'], ['english'], 'ur'))->toBe([])
        // Arabic: "خمستعش ألف ريال" is 15,000 riyals.
        ->and(TranscriptViews::failures('الميزانية خمستعش ألف ريال', ['english' => 'The budget is 15,000 riyals'], ['english'], 'ar'))->toBe([])
        ->and(TranscriptViews::failures('الميزانية خمستعش ألف ريال', ['english' => 'The budget is 50,000 riyals'], ['english'], 'ar'))->toBe(['english'])
        // An English call translated into Urdu.
        ->and(TranscriptViews::failures('The fee is 15,000 rupees', ['urdu' => 'فیس پچاس ہزار روپے ہے'], ['urdu'], 'en'))->toBe(['urdu'])
        ->and(TranscriptViews::failures('The fee is 15,000 rupees', ['urdu' => 'فیس پندرہ ہزار روپے ہے'], ['urdu'], 'en'))->toBe([]);
});

it('finds a lakh, a percent, a date and a time that went missing or changed', function () {
    expect(TranscriptViews::failures('ڈیڑھ لاکھ روپے چاہئیں', ['english' => 'I need 150,000 rupees'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('ڈیڑھ لاکھ روپے چاہئیں', ['english' => 'I need 100,000 rupees'], ['english'], 'ur'))->toBe(['english'])
        ->and(TranscriptViews::failures('The discount is 15%', ['urdu' => 'ڈسکاؤنٹ پچاس فیصد ہے'], ['urdu'], 'en'))->toBe(['urdu'])
        ->and(TranscriptViews::failures('Send it by 5 March', ['urdu' => 'اسے بھیج دیں'], ['urdu'], 'en'))->toBe(['urdu'])
        ->and(TranscriptViews::failures('Send it by 5 March', ['urdu' => 'اسے پانچ مارچ تک بھیج دیں'], ['urdu'], 'en'))->toBe([]);
});

it('reads a line in Latin letters of an Urdu call as Roman Urdu, and as English only when its English view repeats it', function () {
    expect(TranscriptViews::failures('saat lakh rupay de do', ['english' => 'Please pay 700,000 rupees'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('saat lakh rupay de do', ['english' => 'Please pay 100,000 rupees'], ['english'], 'ur'))->toBe(['english'])
        // English said in an Urdu call: "do" is not the number two, and its numbers count too.
        ->and(TranscriptViews::failures('Do you have the invoice?', ['english' => 'Do you have the invoice?'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('Do you want fifteen thousand?', ['english' => 'Do you want 15,000?'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('Do you want fifteen thousand?', ['english' => 'Do you want 50,000?'], ['english'], 'ur'))->toBe(['english'])
        // English pairs that Roman Urdu does not have, and "so do" that is not 102.
        ->and(TranscriptViews::failures('We open in twenty twenty seven and so do they', ['english' => 'We open in 2027 and so do they'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('We open in twenty twenty seven', ['english' => 'We open in 2028'], ['english'], 'ur'))->toBe(['english'])
        // Roman Urdu between English words stays Roman Urdu: three lakh, not one.
        ->and(TranscriptViews::failures('meeting ka budget teen lakh', ['english' => 'Meeting budget 100,000'], ['english'], 'ur'))->toBe(['english'])
        ->and(TranscriptViews::failures('final budget teen lakh', ['english' => 'Final budget: 1 lakh'], ['english'], 'ur'))->toBe(['english'])
        ->and(TranscriptViews::failures('final budget teen lakh', ['english' => 'Final budget: 3 lakh'], ['english'], 'ur'))->toBe([])
        // Urdu letters with English words between them.
        ->and(TranscriptViews::failures('بجٹ fifteen thousand روپے ہے', ['english' => 'The budget is 15,000 rupees'], ['english'], 'ur'))->toBe([])
        ->and(TranscriptViews::failures('بجٹ fifteen thousand روپے ہے', ['english' => 'The budget is 50,000 rupees'], ['english'], 'ur'))->toBe(['english']);
});

it('finds a wrong number in Roman Urdu, and checks no language it does not read', function () {
    $doubts = TranscriptViews::factDoubts('قیمت پندرہ ہزار روپے ہے', 'qeemat pachas hazar rupay hai', 'roman', 'ur');
    expect($doubts)->toHaveCount(1)
        ->and([$doubts[0]->kind, $doubts[0]->first?->value, $doubts[0]->second?->value])->toEqual(['amount', 15000, 50000])
        ->and(TranscriptViews::factDoubts('قیمت پندرہ ہزار روپے ہے', 'qeemat pandrah hazar rupay hai', 'roman', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('Le prix est 15 000 euros', 'The price is 50,000 euros', 'english', 'fr'))->toBe([])
        ->and(TranscriptViews::factDoubts('قیمت پندرہ ہزار روپے ہے', '', 'english', 'ur'))->toBe([])
        // A line without numbers has nothing to check.
        ->and(TranscriptViews::factDoubts('آپ کیسے ہیں', 'How are you', 'english', 'ur'))->toBe([]);
});

it('keeps the translation with the fewest wrong facts, says what to check and where, and never keeps a failing one', function () {
    $urdu = 'قیمت پندرہ ہزار روپے ہے';
    // The second answer is still wrong: kept, with the heard and shown words and their place in UTF-16 units.
    [$text, $check] = TranscriptViews::checkedTranslation($urdu, ['The price is 50,000 rupees', 'Price: 50,000 rupees'], 'english', 'ur');
    expect($text)->toBe('The price is 50,000 rupees')
        ->and($check)->toBe([['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupees', 'at' => [13, 26]]]);

    // The first answer was right where the second is not: the right one wins.
    [$text, $check] = TranscriptViews::checkedTranslation($urdu, ['The price is 50,000 rupees', 'The price is 15,000 rupees'], 'english', 'ur');
    expect($text)->toBe('The price is 15,000 rupees')->and($check)->toBe([]);

    // An amount left out entirely: nothing to point at in the view.
    [, $check] = TranscriptViews::checkedTranslation($urdu, ['It costs a lot'], 'english', 'ur');
    expect($check)->toBe([['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => null, 'at' => null]]);

    // An empty answer or Hindi letters fail the other checks: the line falls back to its own words.
    expect(TranscriptViews::checkedTranslation($urdu, ['', null], 'english', 'ur'))->toBeNull()
        ->and(TranscriptViews::checkedTranslation($urdu, ['कीमत 50,000 रुपये'], 'urdu', 'en'))->toBeNull()
        ->and(TranscriptViews::checkedTranslation($urdu, ['qeemat pachas hazar'], 'roman', 'ur'))->toBeNull();
});

it('counts the place to check in the translation, not in the original line, also with combining marks and emoji', function () {
    $units = fn (string $text, array $at): string => mb_convert_encoding(substr(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'), 2 * $at[0], 2 * ($at[1] - $at[0])), 'UTF-8', 'UTF-16LE');

    // The heard line has marks on its letters; the translation has none: the marks move nothing.
    $arabic = 'المِيزانِيّة خَمسَتَعش ألف رِيال';
    [$text, $check] = TranscriptViews::checkedTranslation($arabic, ['The budget is 50,000 riyals'], 'english', 'ar');
    expect($check)->toBe([['kind' => 'amount', 'heard' => 'خَمسَتَعش ألف رِيال', 'shown' => '50,000 riyals', 'at' => [14, 27]]])
        ->and($units($text, $check[0]['at']))->toBe('50,000 riyals');

    // The translation has marks (each one unit) and an emoji (two units) before the amount, and marks inside it.
    [$text, $check] = TranscriptViews::checkedTranslation($arabic, ['👍 بَجٹ پَچاس ہزار رِیال ہے'], 'urdu', 'ar');
    expect($check[0]['at'])->toBe([8, 24])
        ->and($check[0]['shown'])->toBe('پَچاس ہزار رِیال')
        ->and($units($text, $check[0]['at']))->toBe($check[0]['shown']);

    // The same count holds in an Arabic line.
    $line = 'السِّعر خَمسين ألف رِيال';
    $fact = KeyFacts::read($line, 'ar')[0];
    expect($units($line, [Text::utf16($line, $fact->start), Text::utf16($line, $fact->end)]))->toBe('خَمسين ألف رِيال');
});

it('reads a number through the brackets of an unsure word', function (string $language, string $view, string $source, string $right, string $wrong) {
    expect(TranscriptViews::factDoubts($source, $right, $view, $language))->toBe([], $right)
        ->and(TranscriptViews::factDoubts($source, $wrong, $view, $language))->not->toBe([], $wrong);
})->with([
    ['ur', 'english', 'قیمت دو [?لاکھ] روپے ہے', 'The price is [?200,000] rupees', 'The price is [?100,000] rupees'],
    ['ur', 'english', 'قیمت دو [?لاکھ] روپے ہے', 'The price is two [?lakh] rupees', 'The price is two [?thousand] rupees'],
    ['ur', 'english', 'قیمت دو [?سو] پچاس روپے ہے', 'The price is [?250] rupees', 'The price is [?150] rupees'],
    ['ur', 'english', 'نو [?ہزار] روپے', '[?9,000] rupees', '[?1,000] rupees'],
    ['ur', 'english', 'teen [?lakh] rupay', '[?300,000] rupees', '[?100,000] rupees'],
    ['ur', 'english', 'قیمت [unclear: پندرہ ہزار] روپے ہے', 'The price is [unclear: 15,000] rupees', 'The price is [unclear: 50,000] rupees'],
    ['ur', 'english', 'پانچ [?جنوری] کو', 'On [?5 January]', 'On 5 [?June]'],
    // Another engine's version is no second number, in the line or copied into the view.
    ['ur', 'english', 'قیمت [?پچاس|پندرہ] ہزار ہے', 'The price is [?50|15] thousand', 'The price is [?15|50] thousand'],
    ['en', 'urdu', 'two [?million] dollars', '[?بیس] لاکھ ڈالر', '[?دس] لاکھ ڈالر'],
    ['ar', 'english', 'اثنين [?مليون] ريال', '[?2] million riyals', '[?1] million riyals'],
    ['ar', 'english', 'السعر ألفين [?وخمسمية] ريال', 'The price is [?2,500] riyals', 'The price is 2,000 [?500] riyals'],
]);

it('marks the whole marker, and says the words without its brackets', function (string $text, string $shown, string $marked) {
    [$kept, $check] = TranscriptViews::checkedTranslation('قیمت دو [?لاکھ] روپے ہے', [$text], 'english', 'ur');
    $units = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    [$start, $end] = $check[0]['at'];
    expect($kept)->toBe($text)
        ->and($check[0]['heard'])->toBe('دو لاکھ روپے')
        ->and($check[0]['shown'])->toBe($shown)
        ->and(mb_convert_encoding(substr($units, 2 * $start, 2 * ($end - $start)), 'UTF-8', 'UTF-16LE'))->toBe($marked);
})->with([
    ['👍 The price is [?100,000] rupees', '100,000 rupees', '[?100,000] rupees'],
    ['The price is 100 [?thousand] rupees now', '100 thousand rupees', '100 [?thousand] rupees'],
]);

it('checks the numbers of the Roman Urdu and اردو views of an Urdu call', function (string $view, string $source, string $right, string $wrong) {
    // Only the key facts tell the two apart: by its sound a number word may become any digits.
    expect(TranscriptViews::failures($source, [$view => $right], [$view], 'ur'))->toBe([], $right)
        ->and(TranscriptViews::failures($source, [$view => $wrong], [$view], 'ur', facts: false))->toBe([], $wrong)
        ->and(TranscriptViews::failures($source, [$view => $wrong], [$view], 'ur'))->toBe([$view], $wrong);
})->with([
    ['roman', 'قیمت پندرہ ہزار روپے ہے', 'qeemat pandrah hazar rupay hai', 'qeemat 50,000 rupay hai'],
    ['roman', 'قیمت پندرہ ہزار روپے ہے', 'qeemat 15,000 rupay hai', 'qeemat 50,000 rupay hai'],
    ['roman', 'پچاس فیصد ایڈوانس', '50% advance', '15% advance'],
    ['roman', 'سات بجے آئیں', '7 baje aayein', '9 baje aayein'],
    ['roman', 'ساٹھ ہزار دیں', 'saath hazar dein', 'saat hazar dein'],
    ['roman', 'ڈیڑھ لاکھ دیں', '1.5 lakh dein', '1 lakh dein'],
    ['urdu', 'قیمت پندرہ ہزار روپے ہے', 'قیمت 15,000 روپے ہے', 'قیمت 50,000 روپے ہے'],
    // A spelling the reader does not know is not a missing number.
    ['roman', 'پندرہ دن لگیں گے', 'pndrh din lagein ge', '50 din lagein ge'],
]);

it('checks a month without a day', function () {
    expect(TranscriptViews::factDoubts('معاہدہ جون میں شروع ہوگا', 'The contract starts in June', 'english', 'ur'))->toBe([])
        ->and(TranscriptViews::factDoubts('معاہدہ جون میں شروع ہوگا', 'The contract starts in July', 'english', 'ur'))->not->toBe([])
        ->and(TranscriptViews::factDoubts('The contract starts in March', 'معاہدہ مئی میں شروع ہوگا', 'urdu', 'en'))->not->toBe([]);
});

it('reads no date where a part is not a whole number', function () {
    foreach (['the date is 1/2:3/4 ok', 'price 15.5/2/3'] as $line) {
        expect(array_filter(KeyFacts::read($line, 'en'), fn ($fact): bool => $fact->kind === 'date'))->toBe([], $line);
    }
    expect(KeyFacts::read('on 15/3/2026', 'en')[0]->value)->toBe('15-3');
});

// With something to check: tests/Feature/Madad/CheckAmountTest.php, for the page gets it in the reader's words.
it('gives the page nothing to check when there is nothing', function () {
    expect(TranscriptPlayerEntry::views(['status' => 'ready', 'model' => 'x', 'check' => (object) []]))->toBe(['status' => 'ready']);
});

it('keeps a number in doubt that both texts have, written as nobody says it', function () {
    $line = 'We need six to three chairs';
    $made = 'ہمیں چھ سے تین کرسیاں چاہئیں';
    expect(TranscriptViews::failures($line, ['urdu' => $made], ['urdu'], 'en'))->toBe(['urdu'])
        ->and(TranscriptViews::checkedTranslation($line, [$made], 'urdu', 'en')[1])->not->toBe([])
        ->and(TranscriptViews::failures('We need three to six chairs', ['urdu' => 'ہمیں تین سے چھ کرسیاں چاہئیں'], ['urdu'], 'en'))->toBe([]);
});

it('takes the answer that keeps the "not", and marks numbers only', function () {
    $answers = ['I agree, the price is 5,000 riyals', 'I do not agree, the price is 5,000 riyals'];
    expect(TranscriptViews::failures('أنا مو موافق، السعر خمسة آلاف ريال', ['english' => $answers[0]], ['english'], 'ar'))->toBe(['english'])
        ->and(TranscriptViews::checkedTranslation('أنا مو موافق، السعر خمسة آلاف ريال', $answers, 'english', 'ar'))->toBe([$answers[1], []])
        ->and(TranscriptViews::checkedTranslation('أنا مو موافق', ['I agree'], 'english', 'ar'))->toBe(['I agree', []]);
});

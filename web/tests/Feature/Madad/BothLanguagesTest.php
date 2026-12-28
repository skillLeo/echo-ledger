<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\HeOrShe;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Agreed\Draft\WritesAgain;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageCard;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckSheet;
use App\Services\Madad\Checking\OwnerWork;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Shown\ValueWords;
use App\Services\Madad\SpeakTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/check_world.php';
require_once __DIR__.'/Support/other_words.php';

/*
| Two languages that say the same (AG-04): the owner changes one of them on "Check" and both change, a line whose languages differ or
| that speaks to a man or a woman waits for its owner, and the other person gets the words of the page and nothing else. The models
| are stand-ins. Nothing is sent to anybody.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    $this->other = new PretendOtherWords;
    app()->instance(OtherWords::class, $this->other);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** A page in two languages with one task: the photos, today. */
function twoLanguagesWorld(array $task = [], string $languages = 'en,ar', array $more = []): array
{
    return checkWorld([checkTask('l1', ['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], 'value' => ['date' => '2027-01-05'], ...$task]), ...$more], row: ['languages' => $languages]);
}

/** @return array<string, mixed> the first line of the page that comes out */
function twoLanguagesMade(array $w): array
{
    checkNext($w)->assertStatus(303);

    return checkMade($w)['points'][0];
}

function twoLanguagesCheck(array $w): CheckPage
{
    return CheckPage::of($w['session']->id, $w['user'], (int) $w['client']->workspace_id) ?? throw new RuntimeException('no page');
}

/** What stays of a text without the signs that keep a value together. */
function withoutIsolates(string $text): string
{
    return str_replace(["\u{2068}", "\u{2069}"], '', $text);
}

// ---- The owner changes one language -----------------------------------------------------------------------------------------

it('changes today to Friday in both languages', function (array $typed) {
    $w = twoLanguagesWorld();
    checkOpen($w, '?see=en')->assertSee('Tuesday 5 January 2027');
    checkPress($w, 'edit', 'l1', ['why' => 'said', ...$typed])->assertStatus(303);

    checkOpen($w, '?see=en')->assertSee('Friday 8 January 2027')->assertDontSee('Tuesday 5 January 2027 ');
    checkOpen($w, '?see=ar')->assertSee('الجمعة 8 يناير 2027')->assertSee('إرسال الصور');
    expect(twoLanguagesMade($w))->toMatchArray(['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], 'value' => ['date' => '2027-01-08']])->and($this->other->asked)->toBe(0);
})->with([
    'in English words' => [['text' => ['en' => 'Sends the photos on Friday', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05']],
    'in Arabic words' => [['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور يوم الجمعة'], 'date' => '2027-01-05']],
    'in both' => [['text' => ['en' => 'Sends the photos on Friday', 'ar' => 'إرسال الصور يوم الجمعة'], 'date' => '2027-01-05']],
    'in the field of the day' => [['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], 'date' => '2027-01-08']],
]);

it('asks for the day when nobody can tell which Friday was meant', function () {
    $w = twoLanguagesWorld();
    $this->travelTo('2027-01-12 10:00:00');
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends the photos on Friday', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05'])->assertStatus(422)->assertSee('Please pick a day.');

    expect(checkDid($w)['lines'] ?? [])->toBe([]);
});

it('writes the other language anew and pays for one question', function () {
    $w = twoLanguagesWorld();
    $this->other->says = ['Sends 12 photos of the shop, only the front' => ['إرسال 12 صورة للمحل، الواجهة فقط']];
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop, only the front', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05'])->assertStatus(303);

    expect(twoLanguagesMade($w)['text'])->toEqual(['en' => 'Sends 12 photos of the shop, only the front', 'ar' => 'إرسال 12 صورة للمحل، الواجهة فقط'])
        ->and($this->other->asked)->toBe(1)->and(draftPaid($w))->toBe(['client_page_write' => 1]);
});

it('needs no question for a line that code knows, also when the owner puts back what was there', function () {
    $w = twoLanguagesWorld();
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends the logo', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05'])->assertStatus(303);
    checkOpen($w, '?see=ar')->assertSee('إرسال الشعار');
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الشعار'], 'date' => '2027-01-05'])->assertStatus(303);

    expect(twoLanguagesMade($w)['text'])->toEqual(['en' => 'Sends the photos', 'ar' => 'إرسال الصور'])->and($this->other->asked)->toBe(0);
});

it('lets only the words of the owner stand when the other language says something else twice, or nobody answers', function (array $says, array $fails, int $asked) {
    $w = twoLanguagesWorld();
    $this->other->says = ['Sends 12 photos of the shop' => $says];
    $this->other->fails = $fails;
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05'])->assertStatus(303);

    expect(twoLanguagesMade($w)['text'])->toBe(['en' => 'Sends 12 photos of the shop'])->and($this->other->asked)->toBe($asked);
})->with([
    'another number, two times' => [['إرسال 20 صورة للمحل', 'إرسال 2 صورة للمحل'], [], 2],
    'nobody answers' => [[], [new NotRead('busy', later: true)], 1],
]);

it('asks one question at a time for a page, and writes the other language when the line is saved once more', function () {
    $w = twoLanguagesWorld();
    $this->other->says = ['Sends 12 photos of the shop' => ['إرسال 12 صورة للمحل']];
    $save = fn () => checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop', 'ar' => ''], 'date' => '2027-01-05'])->assertStatus(303);
    $turn = Cache::lock('madad-page-words:'.$w['draft']->id, 60);
    expect($turn->get())->toBeTrue(); // another tab waits for its answer
    $save();
    expect($this->other->asked)->toBe(0)->and(checkDid($w)['lines']['l1']['text'])->toBe(['en' => 'Sends 12 photos of the shop']);

    $turn->release();
    $save();
    expect($this->other->asked)->toBe(1)->and(checkDid($w)['lines']['l1']['text'])->toEqual(['en' => 'Sends 12 photos of the shop', 'ar' => 'إرسال 12 صورة للمحل'])
        ->and(Cache::lock('madad-page-words:'.$w['draft']->id, 1)->get())->toBeTrue(); // it is free again
});

it('writes a line that the owner adds in both languages', function () {
    $w = twoLanguagesWorld(['asks' => ['ask the words are not sure']]);
    $this->other->says = ['Shows the first design' => ['عرض التصميم الأول']];
    checkPress($w, 'add', 'new', ['group' => 'tasks', 'who' => 'me', 'words' => ['en' => 'Shows the first design on Friday', 'ar' => '']])->assertStatus(303);

    expect(twoLanguagesMade($w))->toMatchArray(['text' => ['en' => 'Shows the first design', 'ar' => 'عرض التصميم الأول'], 'value' => ['date' => '2027-01-08']]);
});

it('pays nothing for a change that cannot be saved, for one language, and while the AI notes are off', function (array $typed, string $languages, bool $aiNotes, int $status) {
    $w = twoLanguagesWorld($languages === 'en' ? ['text' => ['en' => 'Sends the photos']] : [], $languages);
    $w['client']->forceFill(['ai_notes' => $aiNotes])->save();
    checkPress($w, 'edit', 'l1', $typed + ['date' => '2027-01-05'])->assertStatus($status);

    expect($this->other->asked)->toBe(0)->and(draftPaid($w))->toBe([]);
})->with([
    'nobody said why' => [['text' => ['en' => 'Sends 12 photos']], 'en,ar', true, 422],
    'words that no page takes' => [['why' => 'said', 'text' => ['en' => 'A legally binding contract']], 'en,ar', true, 422],
    'another price beside the field of it' => [['why' => 'said', 'text' => ['en' => 'Sends the photos for 7,000 SAR']], 'en,ar', true, 422],
    'one language' => [['why' => 'said', 'text' => ['en' => 'Sends 12 photos']], 'en', true, 303],
    'the AI notes are off' => [['why' => 'said', 'text' => ['en' => 'Sends 12 photos']], 'en,ar', false, 303],
]);

it('changes nothing of a page that is out, and asks nobody for it', function () {
    $w = twoLanguagesWorld();
    checkNext($w)->assertStatus(303);
    ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->press(checkDid($w)['page']['id'], fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop']])->assertStatus(422);

    expect($this->other->asked)->toBe(0);
});

it('is not there while the pages are off', function () {
    $w = twoLanguagesWorld();
    madadFlag([InterfaceFlags::MD_PAGE], false);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop']])->assertNotFound();
    checkPress($w, 'speak', '', ['as' => 'her'])->assertNotFound();

    expect($this->other->asked)->toBe(0)->and($w['client']->refresh()->spoken_to_as)->toBeNull();
});

// ---- What waits for its owner ----------------------------------------------------------------------------------------------

it('keeps a line off the page while its two languages differ, and shows both to its owner', function (string $ar) {
    $w = twoLanguagesWorld(['text' => ['en' => 'Sends 12 photos', 'ar' => $ar]], more: [checkTask('l2', ['text' => ['en' => 'Sends the logo', 'ar' => 'إرسال الشعار']])]);
    checkOpen($w)->assertSee('This line cannot go on the page like this. Please write it again.')->assertSee('1 line');
    checkOpen($w, '?edit=l1')->assertSee('Sends 12 photos')->assertSee($ar);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l2'])
        // The other door to the page has the same gate.
        ->and(array_column(app(PageDrafts::class)->body($w['session'], $w['user'], ['l1', 'l2'])['points'], 'id'))->toBe(['l2']);

    // Saved as it was, it still waits. With the right words it goes on.
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos', 'ar' => $ar], 'date' => '2027-01-05'])->assertStatus(422)->assertSee('The two languages do not say the same.');
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة'], 'date' => '2027-01-05'])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    // One language was put right: the other one was right already, stays as it is and costs nothing.
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1', 'l2'])->and(checkMade($w)['points'][0]['text'])->toEqual(['en' => 'Sends 12 photos', 'ar' => 'إرسال 12 صورة'])
        ->and($this->other->asked)->toBe(0);
})->with(['another number' => 'إرسال 20 صورة', 'a "not"' => 'عدم إرسال 12 صورة', 'a day' => 'إرسال 12 صورة يوم الخميس']);

it('leaves the question about the price open when the owner writes other words', function (array $line, string $ask) {
    $w = checkWorld([checkLine('l1', ['label' => ['en' => '8 pages', 'ar' => '80 صفحة'], ...$line])], row: ['languages' => 'en,ar']);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => '8 pages', 'ar' => '8 صفحات']])->assertStatus(303);

    expect(twoLanguagesCheck($w)->line('l1')['open'])->toBe([$ask])->and(twoLanguagesCheck($w)->page())->toBeNull();
})->with([
    'two readings of the amount' => [['asks' => ['ask two readings of the amount'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 550000, 'unit' => 'SAR']]], 'ask two readings of the amount'],
    'two days' => [['asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07'], ['date' => '2027-01-14']]], 'ask two days are possible'],
]);

it('holds a part of a price back while its price has a question', function () {
    $lines = [checkLine('price', ['asks' => ['ask which money was meant']]), checkLine('part', ['label' => ['en' => 'First payment'], 'value' => ['percent' => 50, 'of' => 'price']]), checkLine('later', ['label' => ['en' => 'Later'], 'value' => ['percent' => 10, 'of' => 'part']]), checkTask('task')];
    $w = checkWorld($lines);
    $on = fn (array $lookedAt): array => array_column(app(PageDrafts::class)->body($w['session'], $w['user'], $lookedAt)['points'], 'id');
    expect($on(['price', 'part', 'later', 'task']))->toBe(['task']);

    $lines[0]['asks'] = [];
    $w['draft']->forceFill(['body' => [...$w['draft']->body, 'lines' => $lines]])->save();
    expect($on(['price', 'part', 'task']))->toBe(['price', 'part', 'task'])
        ->and($on(['part', 'task']))->toBe(['task']); // nobody looked at its price
});

it('has a line written once more when its two languages differ', function () {
    app()->forgetInstance(PageWriter::class);

    expect(app(PageWriter::class))->toBeInstanceOf(WritesAgain::class);
});

// ---- A woman, a man --------------------------------------------------------------------------------------------------------

it('asks once how to speak to a person, keeps it for them, and holds a line that speaks in another way', function () {
    $line = ['text' => ['en' => 'You send the photos', 'ur' => 'آپ تصاویر بھیجیں گی'], 'who' => 'them'];
    $w = twoLanguagesWorld($line, 'en,ur');
    expect(twoLanguagesCheck($w)->asksHowToSpeak())->toBeTrue()->and(SpeakTo::of($w['client'], 'James Miller'))->toBeNull();
    checkOpen($w)->assertSee('This line cannot go on the page like this. Please write it again.');

    checkPress($w, 'speak', '', ['as' => HeOrShe::HIM])->assertStatus(303);
    expect(twoLanguagesCheck($w)->asksHowToSpeak())->toBeFalse()->and(twoLanguagesCheck($w)->page())->toBeNull(); // it still speaks to a woman
    $before = $w['client']->refresh()->updated_at;
    checkPress($w, 'speak', '', ['as' => HeOrShe::HER])->assertStatus(303);
    expect(twoLanguagesMade($w)['text']['ur'])->toBe('آپ تصاویر بھیجیں گی')->and($w['client']->refresh()->updated_at)->toEqual($before);

    // The next call with the same person asks nothing. Another person's file knows nothing of it.
    $next = [...$w, 'session' => readJobCall($w, DRAFT_CALL, ['caller_name' => 'James Miller', 'caller_source' => 'phone'])['session']];
    $next['draft'] = $w['draft']->replicate()->forceFill(['capture_session_id' => $next['session']->id, 'work' => null]);
    $next['draft']->save();
    expect(twoLanguagesCheck($next)->asksHowToSpeak())->toBeFalse()->and(twoLanguagesCheck($next)->page())->not->toBeNull()
        ->and($w['client']->spoken_to_as)->toBe(['james miller' => 'her']);
    // Somebody else in the same file is asked about by themselves, and so is a person of another file.
    $next['session']->forceFill(['caller_name' => 'Sara Khan'])->save();
    expect(twoLanguagesCheck($next)->asksHowToSpeak())->toBeTrue()->and(twoLanguagesCheck($next)->page())->toBeNull();
    $another = twoLanguagesWorld($line, 'en,ur');
    $this->actingAs($another['user']);
    expect(twoLanguagesCheck($another)->asksHowToSpeak())->toBeTrue();
});

it('speaks as to the one person of a file after a call that shows only a number, when its owner chose the file', function () {
    $line = ['text' => ['en' => 'You send the photos', 'ur' => 'آپ تصاویر بھیجیں گی'], 'who' => 'them'];
    $w = twoLanguagesWorld($line, 'en,ur');
    $w['client']->contacts()->delete();
    $w['client']->contacts()->create(['name' => 'Sara Khan']);
    SpeakTo::say($w['client'], 'Sara Khan', 'her');
    $asks = static function (?string $name, string $source, string $by, array $work = []) use ($w): bool {
        $w['session']->forceFill(['caller_name' => $name, 'caller_source' => $source, 'filed_by' => $by])->save();
        OwnerWork::change($w['draft']->id, static fn (): array => $work);

        return twoLanguagesCheck($w)->asksHowToSpeak();
    };
    [$own, $rule, $contact] = [CaptureSession::FILED_BY_USER, CaptureSession::FILED_BY_RULE, CaptureSession::FILED_BY_CONTACT];
    $number = '+00 000 000 0000';

    expect($asks($number, 'phone', $own))->toBeFalse()->and(twoLanguagesCheck($w)->page())->not->toBeNull()
        // A rule or a match put the call there: nobody said whose it is.
        ->and($asks($number, 'phone', $rule))->toBeTrue()->and(twoLanguagesCheck($w)->page())->toBeNull()
        ->and($asks($number, 'phone', $contact))->toBeTrue()
        // Somebody else called, or the owner says that it was not the contact.
        ->and($asks('Omar Khan', 'phone', $own))->toBeTrue()
        ->and($asks('Weekly sync', 'window_title', $own, ['them' => 'Weekly sync']))->toBeTrue()
        ->and($asks('Weekly sync', 'window_title', $own, ['them' => 'Sara Khan']))->toBeFalse();

    // What is said after such a call is said of that person, and of a number only where nobody chose the file.
    $asks($number, 'phone', $own);
    checkPress($w, 'speak', '', ['as' => 'him'])->assertStatus(303);
    expect($w['client']->refresh()->spoken_to_as)->toBe(['sara khan' => 'him']);
    $asks($number, 'phone', $rule);
    checkPress($w, 'speak', '', ['as' => 'her'])->assertStatus(303);
    expect($w['client']->refresh()->spoken_to_as)->toBe(['sara khan' => 'him', $number => 'her']);
});

it('keeps the first language when the owner writes the missing one beside it', function () {
    $w = twoLanguagesWorld();
    $this->other->says = ['إرسال 12 صورة للمحل' => ['Sending 12 pictures for the store']];
    $save = fn (string $en, string $ar) => checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => $en, 'ar' => $ar], 'date' => '2027-01-05']);
    $this->other->fails = [new NotRead('busy', later: true)];
    $save('Sends 12 photos of the shop', 'إرسال الصور')->assertStatus(303);
    expect(checkDid($w)['lines']['l1']['text'])->toBe(['en' => 'Sends 12 photos of the shop']);

    // Another number is not taken, and nothing of the owner's is lost for it.
    $save('Sends 12 photos of the shop', 'إرسال 20 صورة للمحل')->assertStatus(422)->assertSee('The two languages do not say the same.');
    expect(checkDid($w)['lines']['l1']['text'])->toBe(['en' => 'Sends 12 photos of the shop']);
    $save('Sends 12 photos of the shop', 'إرسال 12 صورة للمحل')->assertStatus(303);
    expect(checkDid($w)['lines']['l1']['text'])->toEqual(['en' => 'Sends 12 photos of the shop', 'ar' => 'إرسال 12 صورة للمحل'])->and(checkDid($w)['lines']['l1'])->not->toHaveKey('written')
        ->and($this->other->asked)->toBe(1);
});

it('still asks how to speak to the person when the owner put only the other language right', function () {
    $w = twoLanguagesWorld(['text' => ['en' => 'You send 20 photos', 'ur' => 'آپ 12 تصاویر بھیجیں گی'], 'who' => 'them'], 'en,ur');
    $save = fn () => checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'You send 12 photos', 'ur' => 'آپ 12 تصاویر بھیجیں گی'], 'date' => '2027-01-05']);
    $save()->assertStatus(422);
    expect(twoLanguagesCheck($w)->page())->toBeNull();

    checkPress($w, 'speak', '', ['as' => HeOrShe::HER])->assertStatus(303);
    $save()->assertStatus(303);
    expect(checkDid($w)['lines']['l1']['written'])->toBe(['text' => 'ur'])->and(twoLanguagesCheck($w)->page())->not->toBeNull()->and($this->other->asked)->toBe(0);
});

it('asks again when words that were written for one person are to go to another one', function () {
    $w = twoLanguagesWorld(['text' => ['en' => 'You send the photos', 'ur' => 'تصاویر آپ کی طرف سے'], 'who' => 'them'], 'en,ur');
    checkPress($w, 'speak', '', ['as' => HeOrShe::HER])->assertStatus(303);
    $this->other->says = ['You send 12 photos' => ['آپ 12 تصاویر بھیجیں گی']];
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'You send 12 photos', 'ur' => 'تصاویر آپ کی طرف سے'], 'date' => '2027-01-05'])->assertStatus(303);
    expect(checkDid($w)['lines']['l1']['written'])->toBe(['text' => 'ur'])->and(twoLanguagesCheck($w)->page())->not->toBeNull();

    checkPress($w, 'person', '', ['name' => 'Omar Said'])->assertStatus(303);
    expect(twoLanguagesCheck($w)->asksHowToSpeak())->toBeTrue()->and(twoLanguagesCheck($w)->page())->toBeNull();
    // What the owner types is theirs, for whomever.
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => '', 'ur' => 'آپ 12 تصویریں بھیجیں گے'], 'date' => '2027-01-05'])->assertStatus(303);
    expect(twoLanguagesCheck($w)->page())->not->toBeNull();
});

it('does not ask when the words fit both, and never again after "both"', function () {
    $w = twoLanguagesWorld();
    expect(twoLanguagesCheck($w)->asksHowToSpeak())->toBeFalse();
    checkPress($w, 'speak', '', ['as' => SpeakTo::BOTH])->assertStatus(303);

    expect(SpeakTo::of($w['client']->refresh(), 'James Miller'))->toBeNull()->and($w['client']->spoken_to_as)->toBe(['james miller' => 'both']);
});

it('takes the owner\'s own words for the person, and tells the writer the form', function () {
    $w = twoLanguagesWorld(['text' => ['en' => 'Sends the photos', 'ur' => 'تصاویر بھیجنا'], 'who' => 'them'], 'en,ur');
    checkPress($w, 'speak', '', ['as' => HeOrShe::HER])->assertStatus(303);
    $this->other->says = ['You send 12 photos' => ['آپ 12 تصاویر بھیجیں گی']];
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'You send 12 photos', 'ur' => 'تصاویر بھیجنا'], 'date' => '2027-01-05'])->assertStatus(303);

    expect(twoLanguagesMade($w)['text'])->toEqual(['en' => 'You send 12 photos', 'ur' => 'آپ 12 تصاویر بھیجیں گی'])->and($this->other->sent)->toContain('"her"');
});

it('takes no other answer, and none from somebody else', function () {
    $w = twoLanguagesWorld();
    checkPress($w, 'speak', '', ['as' => 'it'])->assertStatus(422);
    checkPress($w, 'speak', '', [])->assertStatus(422);
    $stranger = checkWorld([checkTask('l1')]);
    checkPress([...$w, 'user' => $stranger['user']], 'speak', '', ['as' => 'her'])->assertNotFound();

    expect(Client::acrossPeople()->whereNotNull('spoken_to_as')->count())->toBe(0);
});

// ---- What the other person reads -------------------------------------------------------------------------------------------

it('writes 5, 80 and 5,000 riyals right wherever a page shows them, and keeps each value together', function (int $riyals, string $ar) {
    $w = checkWorld([checkLine('l1', ['label' => ['en' => 'Website', 'ar' => 'Website'], 'value' => ['money' => $riyals * 100, 'unit' => 'SAR', 'date' => '2027-01-08', 'time' => '16:00']])], row: ['languages' => 'en,ar']);
    $check = twoLanguagesCheck($w);
    $page = $check->page();
    [$money, $day] = ["\u{2068}{$ar}\u{2069}", "\u{2068}الجمعة 8 يناير 2027\u{2069}"];

    $onPage = json_encode(new PageLook($page, 'them', 'ar')->groups(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $onCard = PageCard::of($page->body(), 'me')['ar']['points'][0][1];
    $inPaper = json_encode((array) PaperText::of($page, 'Asia/Riyadh'), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    expect($onPage)->toContain($money)->toContain("\u{2068}4:00 ")
        ->and($onCard)->toBe("{$money} · {$day}، \u{2068}16:00\u{2069}")
        ->and($inPaper)->toContain($ar)
        ->and(new CheckSheet($check, 'ar')->answer(['money' => $riyals * 100, 'unit' => 'SAR'], 'ar'))->toBe($money)
        ->and(ValueWords::text(['kind' => 'amount', 'value' => $riyals, 'unit' => 'SAR'], 'ar'))->toBe($ar)
        // From left to right nothing is needed for it.
        ->and(PageCard::of($page->body(), 'me')['en']['points'][0][1])->toBe(number_format($riyals).' SAR · Friday 8 January 2027, 16:00');
})->with([[5, '5 ريالات'], [80, '80 ريالًا'], [5000, '5,000 ريال']]);

it('gives the other person the words of the page in both languages and nothing of how it was made', function () {
    $w = checkWorld([
        checkLine('l1', ['label' => ['en' => 'Website', 'ar' => 'الموقع'], 'asks' => ['ask they said maybe'], 'options' => [['money' => 987600, 'unit' => 'SAR']], 'fact' => 'SECRETQUOTE']),
        checkTask('l2', ['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور'], 'value' => ['date' => '2027-01-05']]),
        checkTask('l3', ['text' => ['en' => 'Sends 7766 photos', 'ar' => 'إرسال 6677 صورة']]), // two languages that differ
        checkTask('l4', ['text' => ['en' => 'Sends 8899 photos', 'ar' => 'ترسلين 8899 صورة']]), // speaks to a woman, and nobody said so
    ], ['left_out' => [['ref' => 's8', 'words' => 'SECRETPRIVATE not below four thousand', 'side' => 'me', 'start_ms' => 1000, 'why' => 'stop this price is private', 'fact' => 'SECRETPRIVATE']],
        'not_said' => [['id' => 'hosting', 'en' => 'SECRETLEFTOUT who pays for the hosting?', 'ar' => 'SECRETLEFTOUT', 'ur' => 'SECRETLEFTOUT']]], ['languages' => 'en,ar']);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe'])->assertStatus(303);
    $this->other->says = ['Sends 12 photos of the shop' => ['إرسال SECRETQUOTE 20 صورة', 'إرسال 12 صورة للمحل']];
    checkPress($w, 'edit', 'l2', ['why' => 'said', 'text' => ['en' => 'Sends 12 photos of the shop on Friday', 'ar' => 'إرسال الصور'], 'date' => '2027-01-05'])->assertStatus(303);
    checkNext($w)->assertStatus(303);

    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $id = checkDid($w)['page']['id'];
    $door->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $token = basename(app(PageLinks::class)->make($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, 'them', '4711')['url']);
    $page = $door->page($id);
    $all = [
        'the page' => (string) pageGet($token, '?lang=en')->assertOk()->getContent(),
        'the page in Arabic' => (string) pageGet($token, '?lang=ar')->assertOk()->getContent(),
        'the copy to keep' => (string) pageGet($token, '/copy')->assertOk()->getContent(),
        'the PDF' => json_encode((array) PaperText::of($page, 'Asia/Riyadh'), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        'the page as it is kept' => json_encode([$page->body(), PageCard::of($page->body(), 'me')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
    expect($page->kind)->toBe(Kind::Confirm);
    // The code of a form, the fingerprint (whole, and its first 16 signs) and the address are chance: one run in forty holds "8899" in one of
    // them. Only these are left out, each whole and at its own place, never digits alone.
    $chance = [$page->fingerprint(), substr($page->fingerprint(), 0, 16), $token];
    $all = array_map(static fn (string $text): string => str_replace($chance, '(chance)', (string) preg_replace('/ name="code" value="\K[0-9a-f]{32}\.\d{10}\.[0-9a-f]{64}(?=")/', '(chance)', $text)), $all);
    foreach ($all as $where => $text) {
        foreach ([...CHECK_SECRETS, '987600', '9,876', '7766', '6677', '8899', 'client_page', 'spoken_to', 'the owner looks', 'write it again', 'the same way', 'ask_', 'maybe', 'not sure', 'recording_id'] as $secret) {
            expect(str_contains($text, $secret))->toBeFalse("{$secret} stands in {$where}");
        }
        expect(withoutIsolates($text))->toContain($where === 'the page' ? 'Sends 12 photos of the shop' : 'إرسال 12 صورة للمحل');
    }
});

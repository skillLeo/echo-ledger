<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\ClientAgreement;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\FactModel;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

require_once __DIR__.'/Support/check_world.php';
require_once __DIR__.'/Support/other_words.php';
require_once __DIR__.'/Support/page_pdf.php';
require_once __DIR__.'/Support/page_world.php';

/*
| "What now?" and "Check" of a page after a call (AG-05): from the recording to "Send", one question at a time, everything saved with
| each press, and nothing but the words of the page on the page. The models are stand-ins. Nothing is sent to anybody.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    app()->instance(OtherWords::class, new PretendOtherWords);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

// ---- The way -------------------------------------------------------------------------------------------------------------

it('leads from a recording to Send in three presses', function () {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    filament()->setCurrentPanel('app');
    $this->actingAs($w['user']);

    // 1. "Send a summary" on the recording.
    Livewire::test(ViewCaptureSession::class, ['record' => $w['session']->id])->callAction('sendSummary')->assertRedirect($w['at']);
    // 2. "Summary to confirm".
    $now = $this->get($w['at'])->assertOk()->assertSee('What now?')->assertSee('Best for this call');
    expect((string) $now->getContent())->toContain('href="'.$w['at'].'/check"');
    // 3. "Next: send".
    $sent = checkNext($w);
    $id = ClientAgreement::query()->withoutGlobalScopes()->sole()->id;
    $sent->assertStatus(303)->assertRedirect("/madad/pages/{$id}/send");
});

it('goes with a real call through the pretend models', function () {
    $w = draftCall(call: ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    $w['at'] = '/madad/calls/'.$w['session']->id.'/page';
    $this->actingAs($w['user'])->post($w['at'].'/want')->assertRedirect($w['at']);
    $this->get($w['at'])->assertOk()->assertSee('You can leave. The page waits here.');
    draftRun();
    $w['draft'] = draftRow($w);
    [$price, $photos] = draftSeen($w)['page']['lines'];

    checkOpen($w)->assertOk()->assertSee('1 of 2')->assertSee('Which money did you mean?')->assertDontSee('Which day did you mean?');
    checkPress($w, 'pick', $price['id'], ['ask' => 'ask which money was meant', 'n' => '0'])->assertStatus(303);
    checkOpen($w)->assertSee('2 of 2')->assertSee('Which day did you mean?')->assertSee('Thursday 7 January 2027')->assertSee('Another day')->assertSee('No day');
    checkPress($w, 'pick', $photos['id'], ['ask' => 'ask two days are possible', 'n' => '0'])->assertStatus(303);
    checkOpen($w)->assertDontSee('Which day did you mean?');
    checkNext($w)->assertStatus(303);

    expect(array_column(checkMade($w)['points'], 'value'))->toBe([['money' => 500000, 'unit' => 'SAR'], ['date' => '2027-01-07']]);
});

it('says what is grey and why, and marks only what was recommended', function (array $now, bool $isMarked) {
    $w = checkWorld([checkLine('l1')], ['now' => $now]);
    $page = $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Agreement to sign')->assertSee('Not ready yet');

    expect(substr_count((string) $page->getContent(), 'Best for this call'))->toBe($isMarked ? 1 : 0);
})->with([
    'a price' => [['confirm', 'price or date'], true],
    'keep it' => [['keep', 'private subject'], true],
    'to sign, which is not there' => [['agreement', 'you talked about signing'], false],
    'look at each line' => [['look', 'only one side was recorded'], false],
    'nothing to confirm' => [['none', 'no price, date or task'], false],
]);

it('shows what was heard while the page is made, and asks which voice is theirs', function () {
    $w = checkWorld([], row: ['state' => 'waiting', 'body' => null]);
    factsFact($w, ['quote' => 'The website is five thousand riyals', 'status' => 'offered', 'kind' => 'price', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'start_ms' => 61_000]);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('The website is five thousand riyals')->assertSee('1:01')->assertSee('data-again', false);
    checkOpen($w)->assertRedirect($w['at']);
});

it('says why it could not be made, and tries again when asked', function () {
    $w = checkWorld([], row: ['state' => 'failed', 'reason' => 'busy', 'body' => null]);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Try again');
    $this->post($w['at'].'/want')->assertRedirect($w['at']);
    expect(draftRow($w)->state)->toBe('waiting');
});

// ---- One question at a time -------------------------------------------------------------------------------------------------

it('opens a page that is there also when the AI notes are off by now', function () {
    $w = checkWorld([checkLine('l1')]);
    $w['client']->forceFill(['ai_notes' => false])->save();
    $this->actingAs($w['user'])->post($w['at'].'/want')->assertRedirect($w['at']);
    $this->get($w['at'])->assertOk()->assertSee('Summary to confirm');
    $w['draft']->forceFill(['state' => 'failed', 'body' => null])->save();
    $this->post($w['at'].'/want')->assertStatus(422)->assertSee('AI notes may be off for this project');
});

it('asks one question at a time and takes a tap for each kind', function (array $line, string $asks, array $press, array $value, ?string $who) {
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App'], 'value' => ['money' => 300000, 'unit' => 'SAR']]), $line]);
    checkOpen($w)->assertOk()->assertSee($asks);
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l0']); // with its question open it stays here
    [$do, $with] = $press;
    checkPress($w, $do, 'l1', ['ask' => $line['asks'][0], ...$with])->assertStatus(303)->assertSessionHasNoErrors();
    checkOpen($w)->assertDontSee($asks);
    checkNext($w)->assertStatus(303);
    $made = array_column(checkMade($w)['points'], null, 'id')['l1'];

    expect($made['value'] ?? [])->toEqual($value)->and($made['who'] ?? null)->toBe($who)->and($made)->not->toHaveKey('tag');
})->with([
    'two readings' => [checkLine('l1', ['asks' => ['ask two readings of the amount'], 'options' => [['money' => 1250000, 'unit' => 'KWD'], ['money' => 12500, 'unit' => 'KWD']]]), 'This amount can be read in two ways', ['pick', ['n' => '1']], ['money' => 12500, 'unit' => 'KWD'], null],
    'which money' => [checkLine('l1', ['asks' => ['ask which money was meant'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'USD']]]), 'Which money did you mean?', ['pick', ['n' => '1']], ['money' => 500000, 'unit' => 'USD'], null],
    'a day' => [checkTask('l1', ['asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07'], ['date' => '2027-01-14']]]), 'Which day did you mean?', ['pick', ['n' => '1']], ['date' => '2027-01-14'], 'me'],
    'another day' => [checkTask('l1', ['asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07']]]), 'Which day did you mean?', ['day', ['date' => '2027-01-20']], ['date' => '2027-01-20'], 'me'],
    'no day' => [checkTask('l1', ['asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07']]]), 'Which day did you mean?', ['no_day', []], [], 'me'],
    'who' => [checkTask('l1', ['who' => null, 'asks' => ['ask who does it']]), 'Who does this?', ['who', ['who' => 'them']], [], 'them'],
    'maybe' => [checkLine('l1', ['asks' => ['ask they said maybe']]), 'Somebody said “maybe”', ['yes', []], ['money' => 500000, 'unit' => 'SAR'], null],
    'only one side' => [checkLine('l1', ['asks' => ['ask only one side said it']]), 'Only one of you said this', ['yes', []], ['money' => 500000, 'unit' => 'SAR'], null],
    'a part of which price' => [checkLine('l1', ['label' => ['en' => 'First part'], 'value' => ['percent' => 50], 'asks' => ['ask a part of which price'], 'options' => [['percent' => 50, 'of' => 'l0']]]), 'A part of which price?', ['pick', ['n' => '0']], ['percent' => 50, 'of' => 'l0', 'money' => 150000, 'unit' => 'SAR'], null],
]);

it('has the name of a gift alone on the page until its owner taps that it is in the price', function (string $lang, string $name, string $said, string $later, string $onlyYou, string $inPrice, string $button, string $back) {
    $w = checkWorld([checkLine('l0', ['label' => [$lang => 'App']]), checkLine('l1', ['label' => [$lang => $name], 'text' => [$lang => ''], 'value' => [], 'gift' => true, 'only_you' => [$said, $later]])], row: ['languages' => $lang]);
    $look = fn (): TestResponse => checkOpen($w, '?lang='.$lang);
    $made = function () use ($w): array {
        checkNext($w)->assertStatus(303);

        return array_diff_key(array_column(checkMade($w)['points'], null, 'id')['l1'], ['id' => 0, 'group' => 0]);
    };
    $seen = fn (): string => Str::match('/value="(?:in_price|as_said)">.*?name="is" value="([0-9a-f]+)"/s', (string) $look()->getContent());

    // Looking at it and sending it says nothing about the price. What was said stands there for our user alone.
    $look()->assertOk()->assertSeeInOrder(['<span class="v">'.$name.'</span>', 'class="yours"', $onlyYou, $said, $later, $button], false)->assertDontSee($inPrice.'</span>', false);
    expect((string) $look()->getContent())->not->toMatch('/<section[^>]* data-question/');
    expect($made())->toBe(['label' => [$lang => $name]]);

    checkPress($w, 'in_price', 'l1', ['is' => $seen()])->assertStatus(303);
    $look()->assertSeeInOrder([$name, $inPrice.'</span>', 'class="yours"', $said, $later, $back], false)->assertDontSee($button);
    expect($made())->toBe(['label' => [$lang => $name], 'text' => [$lang => $inPrice]]);

    checkPress($w, 'as_said', 'l1', ['is' => $seen()])->assertStatus(303);
    $look()->assertSee($button)->assertDontSee($inPrice.'</span>', false);
    expect($made())->toBe(['label' => [$lang => $name]]);
})->with([
    'English' => ['en', 'Delivery', '“The delivery is free.”', '“But my boss says no.”', 'Only you see this', 'in the price', 'It is in the price', 'Undo'],
    'Arabic' => ['ar', 'التوصيل', '«التوصيل مجاني.»', '«بس لازم أسأل المدير.»', 'لا يراها غيرك', 'ضمن السعر', 'هذا ضمن السعر', 'تراجع'],
    'Urdu' => ['ur', 'ڈلیوری', '“ڈلیوری مفت ہے۔”', '“لیکن مجھے باس سے پوچھنا ہے۔”', 'صرف آپ دیکھ سکتے ہیں', 'قیمت میں شامل', 'یہ قیمت میں شامل ہے', 'واپس کریں'],
]);

it('says in the question about a gift that only its name goes out, not that more was said', function (string $lang, string $name, string $asks) {
    $w = checkWorld([checkLine('l0', ['label' => [$lang => 'App']]), checkLine('l1', ['label' => [$lang => $name], 'text' => [$lang => ''], 'value' => [], 'gift' => true, 'only_you' => ['“…”'], 'asks' => [Problem::MoreSaid->value]])], row: ['languages' => $lang]);

    checkOpen($w, '?lang='.$lang)->assertOk()->assertSee($asks)->assertDontSee(Problem::MoreSaid->words()[$lang]);
})->with([['en', 'Delivery', 'Only the name goes on the page. Is it right like this?'], ['ar', 'التوصيل', 'لن يظهر في الصفحة إلا الاسم. هل هو صحيح هكذا؟'], ['ur', 'ڈلیوری', 'صفحے پر صرف نام جائے گا۔ کیا یہ ایسے ٹھیک ہے؟']]);

it('asks about every gift first, then offers the tap, and sends the name alone when nobody taps', function (bool $isTapped) {
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => ['en' => 'Delivery'], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => ['“The delivery is free.”'], 'asks' => [Problem::MoreSaid->value]])]);
    checkOpen($w)->assertOk()->assertSee('“The delivery is free.”')->assertDontSee('It is in the price');
    checkPress($w, 'in_price', 'l1', [])->assertStatus(422);

    checkPress($w, 'yes', 'l1', ['ask' => Problem::MoreSaid->value])->assertStatus(303)->assertSessionHasNoErrors();
    $page = (string) checkOpen($w)->assertOk()->assertSee('It is in the price')->getContent();
    $isTapped && checkPress($w, 'in_price', 'l1', ['is' => Str::match('/value="in_price">.*?name="is" value="([0-9a-f]+)"/s', $page)])->assertStatus(303)->assertSessionHasNoErrors();
    checkNext($w)->assertStatus(303);

    expect(array_diff_key(array_column(checkMade($w)['points'], null, 'id')['l1'], ['id' => 0, 'group' => 0]))->toBe(['label' => ['en' => 'Delivery'], ...($isTapped ? ['text' => ['en' => 'in the price']] : [])]);
})->with(['tapped' => true, 'not tapped' => false]);

it('takes the tap on a page in any language or two, and puts it in all of them', function (string $languages) {
    $all = explode(',', $languages);
    $in = static fn (array $words): array => array_intersect_key($words, array_flip($all));
    $w = checkWorld([checkLine('l0', ['label' => $in(['en' => 'App', 'ar' => 'التطبيق', 'ur' => 'ایپ'])]), checkLine('l1', ['label' => $in(['en' => 'Delivery', 'ar' => 'التوصيل', 'ur' => 'ڈلیوری']), 'text' => array_fill_keys($all, ''), 'value' => [], 'gift' => true, 'only_you' => ['“The delivery is free.”']])], row: ['languages' => $languages]);
    $is = static fn (string $do): string => Str::match('/value="'.$do.'">.*?name="is" value="([0-9a-f]+)"/s', (string) checkOpen($w)->assertOk()->getContent());
    checkPress($w, 'in_price', 'l1', ['is' => $is('in_price')])->assertStatus(303)->assertSessionHasNoErrors();
    $back = $is('as_said');
    expect((string) checkOpen($w)->getContent())->not->toMatch('/<section[^>]* data-question/');
    checkNext($w)->assertStatus(303);

    expect($back)->not->toBe('')->and(array_column(checkMade($w)['points'], null, 'id')['l1']['text'])->toEqual($in(['en' => 'in the price', 'ar' => 'ضمن السعر', 'ur' => 'قیمت میں شامل']));
})->with(['en', 'ar', 'ur', 'en,ar', 'ar,en', 'en,ur', 'ur,en', 'ar,ur', 'ur,ar']);

it('takes no tap for "in the price" that its owner could not have seen', function (array $line, array $with) {
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['value' => [], 'text' => ['en' => ''], 'only_you' => ['“The delivery is free.”'], ...$line])]);
    $page = (string) checkOpen($w)->assertOk()->getContent();
    checkPress($w, 'in_price', 'l1', $with);
    checkPress($w, 'as_said', 'l1', $with);

    expect(checkDid($w)['lines'] ?? [])->toBe([])->and(str_contains($page, 'It is in the price'))->toBe($line === ['gift' => true]);
})->with([
    'an old page' => [['gift' => true], ['is' => 'ffffffffffffffff']], 'a tap that does not say what it saw' => [['gift' => true], []],
    'a line that is no gift' => [[], []], 'a price in its words' => [['gift' => false], []], 'a gift without a name' => [['gift' => true, 'label' => []], []],
    'a gift with a question' => [['gift' => true, 'asks' => ['ask the words are not sure']], []],
    'a gift with a price' => [['gift' => true, 'value' => ['money' => 5000, 'unit' => 'SAR']], []],
]);

it('sends the other person the name of the gift and no word that was said', function (bool $isTapped) {
    $mine = ['“The delivery is free, my lowest is OWNWORDS twenty six.”', '“But LATERWORDS my boss says no.”'];
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => ['en' => 'Delivery'], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => $mine])]);
    $page = (string) checkOpen($w)->assertOk()->assertSee($mine[0], false)->assertSee($mine[1], false)->getContent();
    $isTapped && checkPress($w, 'in_price', 'l1', ['is' => Str::match('/value="in_price">.*?name="is" value="([0-9a-f]+)"/s', $page)])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $id = checkDid($w)['page']['id'];
    $get = fn (string $end): string => (string) $this->actingAs($w['user'], 'web')->get("/madad/pages/{$id}{$end}")->assertOk()->getContent();
    $word = static function (string $bytes): string {
        file_put_contents($file = tempnam(sys_get_temp_dir(), 'page'), $bytes);
        $zip = new ZipArchive;
        $zip->open($file);
        $all = implode(' ', array_map(static fn (int $n): string => (string) $zip->getFromIndex($n), range(0, $zip->numFiles - 1)));
        unlink($file);

        return $all;
    };
    $goesOut = ['the page' => json_encode($door->page($id)->body(), JSON_UNESCAPED_UNICODE), 'the PDF' => pdfReads($get('/file/pdf')), 'the Word file' => $word($get('/file/word')), '"Send", with its message' => $get('/send')];

    $them = array_find(array_column($door->page($id)->body()['people'], 'id'), static fn (string $one): bool => $one !== 'me');
    $door->press($id, static fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $token = basename(app(PageLinks::class)->make($id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, $them, null)['url']);
    app('auth')->forgetGuards();
    $goesOut += ['the link' => (string) pageGet($token)->assertOk()->getContent(), 'the text to copy' => (string) pageGet($token, '/copy')->assertOk()->getContent(),
        'the PDF at the link' => pdfReads((string) pageGet($token, '/pdf')->assertOk()->getContent())];
    pagePress($token, ['answer' => 'yes', 'name' => 'Invented'])->assertOk();
    $goesOut += ['the agreed PDF' => pdfReads(PaperPdf::make(PaperText::of($door->page($id), 'UTC'))), 'the agreed Word file' => $word((string) pageGet($token, '/word')->assertOk()->getContent()),
        'the page after the yes' => (string) pageGet($token)->assertOk()->getContent()];

    foreach ($goesOut as $where => $words) {
        expect($words)->not->toMatch('/LATERWORDS|OWNWORDS|only_you|twenty six|says no|is free/i', $where);
    }
    foreach (['the page', 'the PDF', 'the Word file', 'the link', 'the text to copy', 'the PDF at the link', 'the agreed PDF', 'the agreed Word file', 'the page after the yes'] as $where) {
        expect($goesOut[$where])->toContain('Delivery')->and(str_contains($goesOut[$where], 'in the price'))->toBe($isTapped);
    }
})->with(['its name alone' => [false], 'after the tap' => [true]]);

it('counts a tap only for the words that stood there for our user', function () {
    $lines = [checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => ['en' => 'Delivery'], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => ['“The delivery is free.”']])];
    $w = checkWorld($lines);
    $is = Str::match('/value="in_price">.*?name="is" value="([0-9a-f]+)"/s', (string) checkOpen($w)->getContent());
    $lines[1]['only_you'][] = '“But my boss says no.”';
    $w['draft']->forceFill(['body' => ['lines' => $lines] + $w['draft']->body])->save();
    checkPress($w, 'in_price', 'l1', ['is' => $is]);

    expect(checkDid($w)['lines'] ?? [])->toBe([]);
});

it('lets its owner give a gift another name, or their own words, and asks for no words where the name says enough', function () {
    $gift = ['label' => ['en' => 'Delivery', 'ar' => 'التوصيل'], 'text' => ['en' => '', 'ar' => ''], 'value' => [], 'gift' => true, 'only_you' => ['“The delivery is free.”']];
    $w = checkWorld([checkLine('l1', $gift), checkLine('l2', $gift)], row: ['languages' => 'en,ar']);
    $names = ['en' => 'Bringing it', 'ar' => 'الإحضار'];
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => $names, 'text' => ['en' => null, 'ar' => null]])->assertStatus(303)->assertSessionHasNoErrors();
    checkPress($w, 'edit', 'l2', ['why' => 'said', 'label' => $gift['label'], 'text' => ['en' => 'to the door', 'ar' => 'حتى الباب']])->assertStatus(303)->assertSessionHasNoErrors();

    // The one with another name is still a gift that can be tapped. The other one says what its owner wrote.
    expect(checkDid($w)['lines']['l1']['label'])->toBe($names)->and(checkDid($w)['lines']['l1'])->not->toHaveKey('text')
        ->and(substr_count((string) checkOpen($w, '?see=en')->assertSee('Bringing it')->assertSee('to the door')->getContent(), 'It is in the price'))->toBe(1);
    checkNext($w)->assertStatus(303);
    expect(array_map(static fn (array $line): array => array_diff_key($line, ['id' => 0, 'group' => 0]), checkMade($w)['points']))->toEqual([['label' => $names], ['label' => $gift['label'], 'text' => ['en' => 'to the door', 'ar' => 'حتى الباب']]]);
});

it('holds a gift without a name back until its owner wrote the words, and takes no yes to nothing', function (bool $isWritten) {
    $ask = 'ask what else was said with it';
    $w = checkWorld([checkLine('l0', ['label' => ['en' => 'App']]), checkLine('l1', ['label' => [], 'text' => ['en' => ''], 'value' => [], 'gift' => true, 'only_you' => ['“It is free.”'], 'asks' => [$ask]])]);
    $page = fn (): string => (string) checkOpen($w)->assertOk()->assertSee('“It is free.”', false)->assertDontSee('It is in the price')->getContent();
    $yes = fn (): TestResponse => checkPress($w, 'yes', 'l1', ['ask' => $ask, 'is' => Str::match('/name="is" value="([0-9a-f]+)"/', $page())]);
    $yes();
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => null]]);
    expect(checkDid($w)['lines'] ?? [])->toBe([]);
    if ($isWritten) {
        checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'The delivery']])->assertStatus(303);
        $yes()->assertStatus(303);
    }
    checkNext($w);

    expect(array_map(static fn (array $line): string => $line['label']['en'] ?? $line['text']['en'], checkMade($w)['points']))->toBe($isWritten ? ['App', 'The delivery'] : ['App']);
})->with(['nothing written' => [false], 'written' => [true]]);

it('never offers "Yes" for a question that Yes does not answer', function (string $ask) {
    // Questions that a newer reader of calls may bring along: from when, what goes with it, which of two calls.
    $w = checkWorld([checkLine('l1', ['asks' => [$ask]]), checkLine('l2', ['label' => ['en' => 'App']])]);
    checkOpen($w)->assertOk()->assertDontSee('Yes, that is right')->assertSee('It is right like this')->assertSee('Change it');
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l2']);

    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Website, each month'], 'money' => '5,000', 'unit' => 'SAR'])->assertStatus(303);
    checkOpen($w)->assertSee('Website, each month')->assertSee('It is right like this'); // other words alone may be a corrected letter
    checkPress($w, 'yes', 'l1', ['ask' => $ask])->assertStatus(303);
    checkOpen($w)->assertDontSee('It is right like this');
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1', 'l2']);
})->with(['ask from when and for how long', 'ask what else was said with it', 'ask another call says something else']);

it('has one open question, and the next one opens by itself', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe', 'ask only one side said it']]), checkTask('l2', ['who' => null, 'asks' => ['ask who does it']])]);
    $open = fn (): array => [preg_match_all('/<section[^>]* data-question/', (string) checkOpen($w)->getContent()), Str::match('/(\d of \d)/', (string) checkOpen($w)->getContent())];

    expect($open())->toBe([1, '1 of 3']);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    expect($open())->toBe([1, '2 of 3']);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask only one side said it']);
    expect($open())->toBe([1, '3 of 3']);
    checkPress($w, 'who', 'l2', ['ask' => 'ask who does it', 'who' => 'me']);
    expect($open())->toBe([0, '']);
});

it('asks for each line where nobody can be sure of any', function () {
    $w = checkWorld([checkLine('l1'), checkTask('l2')], ['now' => ['look', 'only one side was recorded']]);
    checkNext($w)->assertStatus(422);
    expect(checkPages())->toBe(0);
    checkPress($w, 'yes', 'l2', ['ask' => 'look']);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l2']);
});

it('asks again about a line whose words in the call were changed since', function () {
    $w = checkWorld([checkLine('l1'), checkTask('l2')], ['changed' => ['l1']]);
    checkOpen($w)->assertSee('The words of the call were changed here');
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l2']);
});

it('asks who the other person is when the call does not say it', function () {
    $w = checkWorld([checkLine('l1')], call: []);
    $w['client']->contacts()->createMany([['name' => 'James Miller'], ['name' => 'Helen Ward']]);
    checkOpen($w)->assertSee('Who did you talk to?')->assertSee('Helen Ward');
    checkNext($w)->assertStatus(422);
    checkPress($w, 'person', '', ['name' => 'Helen Ward'])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['people'], 'name', 'id')['them'])->toBe(['en' => 'Helen Ward']);
});

it('takes no name from a window or a calendar by itself, unless it is a contact of the file', function (string $source, string $name, array $contacts, ?string $asks) {
    $w = checkWorld([checkLine('l1')], call: ['caller_name' => $name, 'caller_source' => $source, 'source_app' => 'whatsapp']);
    foreach ($contacts as $one) {
        $w['client']->contacts()->create(['name' => $one]);
    }
    if ($asks === null) {
        checkOpen($w)->assertOk()->assertDontSee('Who did you talk to?')->assertSee($contacts[0]);

        return;
    }
    $page = checkOpen($w)->assertOk()->assertSee('Who did you talk to?');
    foreach ([...$contacts, $asks] as $button) {
        $page->assertSee('<input type="hidden" name="name" value="'.$button.'">', false);
    }
    checkNext($w)->assertStatus(422);
    expect(checkPages())->toBe(0);
    checkPress($w, 'person', '', ['name' => $asks])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['people'], 'name', 'id')['them'])->toBe(['en' => $asks]);
})->with([
    'the window of a chat with somebody else' => ['window_title', 'Helen Ward', ['James Miller'], 'Helen Ward'],
    'a calendar with somebody else' => ['calendar', 'Helen Ward', ['James Miller'], 'Helen Ward'],
    'a window that names nobody we know' => ['window_title', '(3) WhatsApp', [], '(3) WhatsApp'],
    'the contact itself' => ['window_title', 'james miller', ['James Miller', 'Helen Ward'], null],
]);

// ---- Its lines ---------------------------------------------------------------------------------------------------------------

it('keeps a percent and its price together: both go or none', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe']]), checkLine('l2', ['label' => ['en' => 'First part'], 'value' => ['percent' => 50, 'of' => 'l1']]), checkTask('l3')]);
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l3']);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1', 'l2', 'l3']);
    checkPress($w, 'out', 'l1');
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l3']);
    checkPress($w, 'back', 'l1');
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1', 'l2', 'l3']);
});

it('asks about a line that no page may say, and never holds the others back for it', function () {
    // A draft can be older than a rule of the page.
    $w = checkWorld([checkLine('l1'), checkLine('l2', ['label' => ['en' => 'Hosting for 7,000 SAR']]), checkLine('l3', ['label' => ['en' => 'First payment'], 'value' => ['percent' => 50, 'of' => 'l2']])]);
    checkOpen($w)->assertOk()->assertSee('This line cannot go on the page like this')->assertSee('1 of 1')->assertSee('2 lines still have a question');
    checkPress($w, 'yes', 'l2', ['ask' => 'broken'])->assertStatus(422);
    checkPress($w, 'edit', 'l2', ['why' => 'said', 'label' => ['en' => 'Hosting for 8,000 SAR'], 'money' => '5,000', 'unit' => 'SAR'])->assertStatus(422);
    expect(checkDid($w)['lines'] ?? [])->toBe([]);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1']);

    checkPress($w, 'edit', 'l2', ['why' => 'said', 'label' => ['en' => 'Hosting'], 'money' => '5,000', 'unit' => 'SAR'])->assertStatus(303);
    checkOpen($w)->assertDontSee('This line cannot go on the page like this');
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l1', 'l2', 'l3']);
});

it('changes a line, and says beside it when nobody said that in the call', function () {
    $w = checkWorld([checkLine('l1')]);
    $typed = ['label' => ['en' => 'Website'], 'money' => '6,000', 'unit' => 'SAR'];
    checkPress($w, 'edit', 'l1', $typed)->assertStatus(422)->assertSee('6,000'); // what was typed stays
    checkPress($w, 'edit', 'l1', [...$typed, 'why' => 'want'])->assertStatus(303);
    checkNext($w);
    expect(checkMade($w)['points'][0])->toMatchArray(['value' => ['money' => 600000, 'unit' => 'SAR'], 'tag' => 'added after the call']);
    checkPress($w, 'edit', 'l1', ['label' => ['en' => 'Website'], 'money' => '5,500', 'unit' => 'SAR', 'why' => 'said'])->assertStatus(303);
    checkNext($w);
    expect(checkMade($w)['points'][0])->toMatchArray(['value' => ['money' => 550000, 'unit' => 'SAR']])->not->toHaveKey('tag');
});

it('closes only the question that the typed value answers', function (array $asks, array $options, array $typed, array $stillAsked) {
    $w = checkWorld([checkLine('l1', ['asks' => $asks, 'options' => $options]), checkLine('l2', ['label' => ['en' => 'App']])]);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '5,000', 'unit' => 'SAR', 'date' => '', 'time' => '', ...$typed])->assertStatus(303);
    $line = CheckPage::of($w['session']->id, $w['user'], (int) $w['client']->workspace_id)->line('l1');
    expect($line['open'])->toBe($stillAsked);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe($stillAsked === [] ? ['l1', 'l2'] : ['l2']);
})->with(function (): array {
    [$money, $day, $two, $red] = ['ask which money was meant', 'ask two days are possible', 'ask two answers in the call', 'ask the words are not sure'];
    $both = [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'USD'], ['date' => '2027-01-07'], ['date' => '2027-01-14']];
    $amounts = [['money' => 500000, 'unit' => 'SAR'], ['money' => 600000, 'unit' => 'SAR']];

    return [
        'a day, and the money stays asked' => [[$money, $day], $both, ['date' => '2027-01-14'], [$money]],
        'the money, and the day stays asked' => [[$money, $day], $both, ['unit' => 'USD'], [$day]],
        'a time is no day' => [[$money, $day], $both, ['time' => '14:00'], [$money, $day]],
        'both' => [[$money, $day], $both, ['unit' => 'USD', 'date' => '2027-01-14'], []],
        'a day says nothing about two amounts' => [[$two], $amounts, ['date' => '2027-01-14'], [$two]],
        'one of two amounts' => [[$two], $amounts, ['money' => '6,000'], []],
        'a day says nothing about a sound that was not clear' => [[$red], [], ['date' => '2027-01-14'], [$red]],
    ];
});

it('keeps what the owner settled when one of two answers is tapped after it', function (array $value, array $asks, array $options, ?array $first, string $pick, array $made) {
    $w = checkWorld([checkLine('l1', ['value' => $value, 'asks' => $asks, 'options' => $options])]);
    $first === null ?: checkPress($w, $first[0], 'l1', $first[1])->assertStatus(303);
    checkPress($w, 'pick', 'l1', ['ask' => 'ask two answers in the call', 'n' => $pick])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(checkMade($w)['points'][0]['value'])->toEqual($made);
})->with(function (): array {
    [$two, $day] = ['ask two answers in the call', 'ask two days are possible'];
    [$five, $six] = [['money' => 500000, 'unit' => 'SAR'], ['money' => 600000, 'unit' => 'SAR']];
    $typed = fn (array $with): array => ['edit', ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '5,000', 'unit' => 'SAR', 'date' => '', 'time' => '', ...$with]];

    return [
        'a typed day' => [$five, [$two], [$five, $six], $typed(['date' => '2027-01-14']), '1', [...$six, 'date' => '2027-01-14']],
        'a typed day and time' => [$five, [$two], [$five, $six], $typed(['date' => '2027-01-14', 'time' => '14:00']), '1', [...$six, 'date' => '2027-01-14', 'time' => '14:00']],
        'a day that nobody disputes' => [[...$five, 'date' => '2027-01-07'], [$two], [$five, $six], null, '1', [...$six, 'date' => '2027-01-07']],
        'the day of the other answer goes with it' => [[...$five, 'date' => '2027-01-07'], [$two], [[...$five, 'date' => '2027-01-07'], $six], null, '1', $six],
        'a day that was tapped before' => [[...$five, 'date' => '2027-01-07'], [$day, $two], [[...$five, 'date' => '2027-01-07'], $six], ['pick', ['ask' => $day, 'n' => '0']], '1', [...$six, 'date' => '2027-01-07']],
        'a typed day where the answers have days' => [[...$five, 'date' => '2027-01-07'], [$two], [[...$five, 'date' => '2027-01-07'], $six], $typed(['date' => '2027-01-14']), '1', [...$six, 'date' => '2027-01-14']],
    ];
});

it('offers what the owner said as an answer too, and each amount in their currency', function (array $value, array $asks, array $options, array $first, array $shown, string $pick, array $made) {
    $w = checkWorld([checkLine('l1', ['value' => $value, 'asks' => $asks, 'options' => $options])]);
    checkPress($w, $first[0], 'l1', $first[1])->assertStatus(303);
    $check = CheckPage::of($w['session']->id, $w['user'], (int) $w['client']->workspace_id);
    expect($check->question()['options'])->toEqual($shown);
    checkPress($w, 'pick', 'l1', ['ask' => 'ask two answers in the call', 'n' => $pick])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(checkMade($w)['points'][0]['value'])->toEqual($made);
})->with(function (): array {
    [$two, $day, $money] = ['ask two answers in the call', 'ask two days are possible', 'ask which money was meant'];
    [$five, $six] = [['money' => 500000, 'unit' => 'SAR'], ['money' => 600000, 'unit' => 'SAR']];
    $dollars = fn (int $coins): array => ['money' => $coins, 'unit' => 'USD'];
    $typed = fn (array $with): array => ['edit', ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '5,000', 'unit' => 'SAR', 'date' => '', 'time' => '', ...$with]];

    return [
        'the currency they typed' => [$five, [$money, $two], [$five, $six], $typed(['unit' => 'USD']), [$dollars(500000), $dollars(600000)], '0', $dollars(500000)],
        'the currency they typed, and the other amount' => [$five, [$money, $two], [$five, $six], $typed(['unit' => 'USD']), [$dollars(500000), $dollars(600000)], '1', $dollars(600000)],
        'a currency with other coins' => [$five, [$two], [$five, $six], $typed(['unit' => 'KWD']), [['money' => 5000000, 'unit' => 'KWD'], ['money' => 6000000, 'unit' => 'KWD']], '1', ['money' => 6000000, 'unit' => 'KWD']],
        'a third day' => [['date' => '2027-01-07'], [$day, $two], [['date' => '2027-01-07'], ['date' => '2027-01-08']], ['day', ['ask' => $day, 'date' => '2027-01-20']], [['date' => '2027-01-07'], ['date' => '2027-01-08'], ['date' => '2027-01-20']], '2', ['date' => '2027-01-20']],
    ];
});

it('takes no tap for an answer that says something else by now', function () {
    $options = [['money' => 500000, 'unit' => 'SAR'], ['money' => 600000, 'unit' => 'SAR']];
    $w = checkWorld([checkLine('l1', ['asks' => ['ask two answers in the call'], 'options' => $options])]);
    $old = (string) checkOpen($w)->getContent();
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '5,000', 'unit' => 'USD', 'date' => '', 'time' => ''])->assertStatus(303);
    preg_match_all('/name="is" value="([0-9a-f]+)"/', $old, $is);
    expect($is[1])->toHaveCount(2);
    checkPress($w, 'pick', 'l1', ['ask' => 'ask two answers in the call', 'n' => '1', 'is' => $is[1][1]])->assertStatus(422)->assertSee('Please look once more');
    checkNext($w)->assertStatus(422);
});

it('takes no second answer to a question from a page that was opened before', function () {
    [$five, $six] = [['money' => 500000, 'unit' => 'SAR', 'date' => '2027-01-07'], ['money' => 600000, 'unit' => 'SAR']];
    $ask = 'ask two answers in the call';
    $w = checkWorld([checkLine('l1', ['value' => $six, 'asks' => [$ask], 'options' => [$five, $six]])]);
    preg_match_all('/name="is" value="([0-9a-f]+)"/', (string) checkOpen($w)->getContent(), $is);
    checkPress($w, 'pick', 'l1', ['ask' => $ask, 'n' => '0', 'is' => $is[1][0]])->assertStatus(303);
    checkPress($w, 'pick', 'l1', ['ask' => $ask, 'n' => '1', 'is' => $is[1][1]])->assertStatus(422)->assertSee('Please look once more');
    checkNext($w)->assertStatus(303);
    expect(checkMade($w)['points'][0]['value'])->toEqual($five);
});

it('asks for the currency where nobody is sure of it, and takes no guess for a typed amount', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask which money was meant'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'USD']]])]);
    $typed = ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '6,000', 'date' => '', 'time' => ''];
    checkOpen($w, '?edit=l1')->assertOk()->assertDontSee('value="SAR" selected', false)->assertSee('<option value="" selected', false);
    checkPress($w, 'edit', 'l1', [...$typed, 'unit' => ''])->assertStatus(422)->assertSee('Which currency?')->assertSee('6,000');
    checkPress($w, 'edit', 'l1', [...$typed, 'money' => '5,000', 'unit' => '', 'date' => '2027-01-14'])->assertStatus(303); // the amount was not touched
    checkOpen($w)->assertSee('Which money did you mean?');
    checkPress($w, 'edit', 'l1', [...$typed, 'unit' => 'USD', 'date' => '2027-01-14'])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(checkMade($w)['points'][0]['value'])->toEqual(['money' => 600000, 'unit' => 'USD', 'date' => '2027-01-14']);
});

it('keeps the time that was typed when a day is tapped after it', function () {
    $w = checkWorld([checkTask('l1', ['value' => ['date' => '2027-01-07', 'time' => '09:00'], 'asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07', 'time' => '09:00'], ['date' => '2027-01-14']]])]);
    $day = ['ask' => 'ask two days are possible', 'n' => '1'];
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends the photos'], 'date' => '2027-01-07', 'time' => '14:00'])->assertStatus(303);
    checkPress($w, 'pick', 'l1', $day)->assertStatus(303);
    checkNext($w);
    expect(checkMade($w)['points'][0]['value'])->toBe(['date' => '2027-01-14', 'time' => '14:00']);
});

it('offers the money that was heard where the amount is typed', function () {
    $w = checkWorld([checkLine('l1', ['value' => [], 'asks' => ['ask two readings of the amount'], 'options' => [['money' => 1250000, 'unit' => 'KWD'], ['money' => 12500, 'unit' => 'KWD']]])]);
    checkOpen($w, '?edit=l1')->assertOk()->assertSee('<option value="KWD" selected', false);
});

it('shows no amount as sure in What now while something about it is asked', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask which money was meant'], 'options' => [['money' => 500000, 'unit' => 'SAR'], ['money' => 500000, 'unit' => 'USD']]])]);
    $this->actingAs($w['user'])->get($w['at'])->assertOk()->assertSee('Website')->assertSee('Madad has a question here')->assertDontSee('5,000');
    checkPress($w, 'pick', 'l1', ['ask' => 'ask which money was meant', 'n' => '1']);
    $this->get($w['at'])->assertSee(PageMoney::write(500000, 'USD', 'en'))->assertDontSee('Madad has a question here');
});

it('refuses what no page may say, and changes nothing then', function (array $typed) {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Website'], 'money' => '5,000', 'unit' => 'SAR', ...$typed])->assertStatus(422);
    expect(checkDid($w)['lines'] ?? [])->toBe([]);
})->with([
    'an amount that is none' => [['money' => '5,0']],
    'a day that is none' => [['date' => '2027-02-30']],
    'another amount in the words' => [['label' => ['en' => 'Website for 7,000 SAR']]],
    'that it binds' => [['label' => ['en' => 'Legally binding contract']]],
    'a word without an end' => [['label' => ['en' => str_repeat('a', 600)]]],
]);

it('keeps only the language that was written when nobody can write the other one', function () {
    $w = checkWorld([checkTask('l1', ['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور']])], row: ['languages' => 'en,ar']);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends the logo in two sizes', 'ar' => 'إرسال الصور']])->assertStatus(303);
    checkNext($w);
    expect(checkMade($w)['points'][0]['text'])->toBe(['en' => 'Sends the logo in two sizes']);
});

it('puts "Added after the call" on everything that the owner adds', function () {
    $w = checkWorld([checkLine('l1')], ['not_said' => [['id' => 'hosting', 'en' => 'Who pays for the hosting?', 'ar' => 'من يدفع الاستضافة؟', 'ur' => 'ہوسٹنگ کا خرچ کون دے گا؟']],
        'left_out' => [['ref' => 's9', 'words' => 'SECRETLEFTOUT the first design on Sunday', 'side' => 'me', 'start_ms' => 422_000, 'why' => 'stop it was not clear enough', 'fact' => null],
            ['ref' => 's8', 'words' => 'SECRETPRIVATE not below four thousand', 'side' => 'me', 'start_ms' => 1000, 'why' => 'stop this price is private', 'fact' => null]]]);
    $page = checkOpen($w)->assertSee('Who pays for the hosting?')->assertSee('SECRETLEFTOUT')->assertSee('7:02')->assertDontSee('SECRETPRIVATE');
    $row = Str::match('/add=(r[0-9a-f]{16})/', (string) $page->getContent());
    checkOpen($w, '?add='.$row)->assertSee('SECRETLEFTOUT');

    checkPress($w, 'ask', 'not_said:hosting')->assertStatus(303);
    checkPress($w, 'add', $row, ['group' => 'tasks', 'who' => 'me', 'words' => ['en' => 'Shows the first design'], 'date' => '2027-01-10'])->assertStatus(303);
    checkOpen($w)->assertDontSee('SECRETLEFTOUT')->assertSee('Added by you');
    checkNext($w);
    $added = array_values(array_filter(checkMade($w)['points'], static fn (array $line): bool => $line['id'] !== 'l1'));

    expect(array_column($added, 'tag'))->toBe(['added after the call', 'added after the call'])
        ->and($added[0])->toMatchArray(['group' => 'open', 'asks' => 'them', 'text' => ['en' => 'Who pays for the hosting?']])
        ->and($added[1])->toMatchArray(['group' => 'tasks', 'who' => 'me', 'text' => ['en' => 'Shows the first design'], 'value' => ['date' => '2027-01-10']]);
});

// ---- What leaves, and what stays ----------------------------------------------------------------------------------------------

it('gives the page no quote, no minute, no private number and no question of ours', function () {
    $w = checkWorld([
        checkLine('l1', ['asks' => ['ask they said maybe', 'ask only one side said it'], 'options' => [['money' => 987600, 'unit' => 'SAR']], 'fact' => 'SECRETQUOTE', 'score' => 'SECRETQUOTE', 'value' => ['money' => 500000, 'unit' => 'SAR', 'heard' => 'SECRETQUOTE']]),
        checkTask('l2', ['asks' => ['ask two days are possible'], 'options' => [['date' => '2027-01-07'], ['date' => '2027-01-14']]]),
        checkTask('l3', ['asks' => ['ask the words are not sure'], 'text' => ['en' => 'SECRETLEFTOUT open line']]),
    ], ['left_out' => [['ref' => 's8', 'words' => 'SECRETPRIVATE not below four thousand', 'side' => 'me', 'start_ms' => 1000, 'why' => 'stop this price is private', 'fact' => 'SECRETPRIVATE']], 'now' => ['confirm', 'price or date']]);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask only one side said it']);
    checkPress($w, 'pick', 'l2', ['ask' => 'ask two days are possible', 'n' => '0']);
    checkPress($w, 'typed', 'l3', ['what' => 'l3', 'text' => ['en' => 'SECRETQUOTE half typed']]);
    checkNext($w)->assertStatus(303);

    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $page = $door->page(checkDid($w)['page']['id']);
    $row = ClientAgreement::query()->withoutGlobalScopes()->sole();
    $all = json_encode([$page->body(), $page->versions(), $row->toArray()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    foreach ([...CHECK_SECRETS, '2027-01-14', '987600'] as $secret) {
        expect($all)->not->toContain($secret);
    }
    // Every field that leaves is one we know.
    $fields = array_unique(array_merge(...array_map(array_keys(...), $page->body()['points'])));
    expect(array_diff($fields, ['id', 'group', 'who', 'topic', 'label', 'text', 'value', 'note', 'asks', 'tag']))->toBe([])
        ->and(array_keys($page->body()))->toEqualCanonicalizing(['call', 'people', 'points']);
});

it('changes nothing when it is only opened', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe']])], ['not_said' => [['id' => 'hosting', 'en' => 'Who pays?', 'ar' => 'من يدفع؟', 'ur' => 'کون دے گا؟']]]);
    checkOpen($w); // the session's own rows are there now
    $jobs = count(Queue::pushedJobs());
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        preg_match('/^\s*(insert|update|delete|replace)\b.*\b(client_|capture_|transcripts)/i', $query->sql) === 1 ? $writes[] = $query->sql : null;
    });
    $this->get($w['at'])->assertOk();
    checkOpen($w)->assertOk();
    checkOpen($w, '?edit=l1')->assertOk();
    checkOpen($w, '?add=new')->assertOk();

    expect($writes)->toBe([])->and(checkPages())->toBe(0)->and(count(Queue::pushedJobs()))->toBe($jobs);
});

it('loses nothing when the tab is closed: taps, added lines and half a sentence', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe']]), checkTask('l2')]);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    checkPress($w, 'typed', 'l2', ['what' => 'l2', 'text' => ['en' => 'Sends the ph']])->assertNoContent();

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    checkOpen($w)->assertOk()->assertDontSee('Somebody said')->assertSee('Sends the ph"', false);
    // The words from the call are made again meanwhile: the answers stay, and so does what was typed.
    app(PageDrafts::class)->want($w['session']->refresh(), $w['user'], ['en', 'ar']);
    expect(checkDid($w))->toHaveKeys(['lines', 'open'])->and($w['draft']->refresh()->body)->toBeNull();
    checkPress($w, 'close');
    expect(checkDid($w)['open'] ?? null)->toBeNull();
});

it('does not take an old tap for a line that says something else by now', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe']])]);
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    $w['draft']->refresh()->update(['body' => [...$w['draft']->body, 'lines' => [checkLine('l1', ['asks' => ['ask they said maybe'], 'value' => ['money' => 900000, 'unit' => 'SAR']])]]]);

    checkOpen($w)->assertSee('Somebody said');
    checkNext($w)->assertStatus(422);
});

it('makes one page however often Next is pressed, and none of what was not shown', function () {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) checkOpen($w)->getContent());
    $first = checkNext($w, $seen)->headers->get('Location');
    expect(checkNext($w, $seen)->headers->get('Location'))->toBe($first)->and(checkPages())->toBe(1);

    checkPress($w, 'out', 'l2'); // in another tab
    checkNext($w, $seen)->assertStatus(422)->assertSee('The page is not the same any more');
    expect(checkPages())->toBe(1);
});

it('is only to read after it was sent', function () {
    $w = checkWorld([checkLine('l1'), checkTask('l2')]);
    checkNext($w);
    $id = checkDid($w)['page']['id'];
    ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));

    checkOpen($w)->assertOk()->assertSee('/madad/pages/'.$id.'/send', false)->assertDontSee('name="seen"', false);
    checkPress($w, 'out', 'l2')->assertStatus(422);
    checkNext($w, str_repeat('0', 64))->assertStatus(422);
});

// ---- For whom ------------------------------------------------------------------------------------------------------------------

it('is there for nobody else, and for nobody while the pages are off', function () {
    $w = checkWorld([checkLine('l1')]);
    $ways = [['get', ''], ['get', '/check'], ['post', '/want'], ['post', '/change'], ['post', '/next']];
    $this->actingAs(User::factory()->create());
    foreach ($ways as [$method, $end]) {
        $this->{$method}($w['at'].$end)->assertNotFound();
    }
    madadFlag(InterfaceFlags::MD_PAGE, false);
    $this->actingAs($w['user']);
    foreach ($ways as [$method, $end]) {
        $this->{$method}($w['at'].$end)->assertNotFound();
    }
    expect($w['draft']->refresh()->updated_at->equalTo($w['draft']->created_at))->toBeTrue();
});

it('has every word in three languages, and says nowhere that a page binds', function () {
    $words = require resource_path('views/madad/check/words.php');
    foreach (CheckWords::LANGUAGES as $language) {
        expect(array_keys($words[$language]))->toBe(array_keys($words['en']));
        foreach ($words[$language] as $key => $text) {
            preg_match_all('/:[a-z]+/', $text, $has);
            preg_match_all('/:[a-z]+/', $words['en'][$key], $needs);
            expect(array_unique($has[0]))->toEqualCanonicalizing(array_unique($needs[0]), "{$language}.{$key}")
                ->and(PageWords::forbidden($text))->toBe([], "{$language}.{$key}");
        }
    }
});

it('reads in Arabic and Urdu from right to left, with the page in the other person\'s language', function (string $language, string $title) {
    $w = checkWorld([checkTask('l1', ['text' => ['en' => 'Sends the photos', 'ar' => 'إرسال الصور', 'ur' => 'تصاویر بھیجنا']])], row: ['languages' => $language.',en']);
    checkOpen($w, '?lang='.$language)->assertOk()->assertSee('dir="rtl"', false)->assertSee($title)->assertSee('Sends the photos')->assertSee('/page/next?lang='.$language, false);
    checkOpen($w, '?lang='.$language.'&see='.$language)->assertOk()->assertDontSee('Sends the photos');
})->with([['ar', 'راجعه مرة واحدة'], ['ur', 'ایک بار دیکھ لیں']]);

it('reads in the language of the account', function () {
    $w = checkWorld([checkTask('l1')]);
    $w['user']->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    checkOpen($w)->assertOk()->assertSee('dir="rtl"', false)->assertSee('ایک بار دیکھ لیں');
});

it('asks about one old promise of the other person, and only when nothing else is asked', function () {
    $w = checkWorld([checkLine('l1', ['asks' => ['ask they said maybe']])]);
    $old = readJobCall($w, call: ['caller_name' => 'James Miller', 'caller_source' => 'phone', 'started_at' => now()->subDays(20), 'ended_at' => now()->subDays(20)->addMinutes(5)]);
    $topic = factsTopic($w, 'logo-payment', 'payment', 'Logo');
    factsFact($old, ['kind' => 'promise', 'status' => 'said', 'said_by' => 'them', 'speaker' => 'Client', 'topic_id' => $topic->id, 'value' => null, 'answer' => null, 'segment_index' => 1, 'start_ms' => 10_000, 'end_ms' => 14_000,
        'quote' => 'Okay, agreed.', 'quote_start' => 0, 'quote_end' => 13, 'happened_at' => now()->subDays(20)]);
    checkOpen($w)->assertDontSee('is still open');
    checkPress($w, 'yes', 'l1', ['ask' => 'ask they said maybe']);
    $page = checkOpen($w)->assertSee('is still open')->assertSee('Logo')->assertSee('/app/sessions/'.$old['session']->id.'?t=10000', false); // its proof opens
    $this->get($w['at'])->assertSee('/app/sessions/'.$old['session']->id.'?t=10000', false)->assertSee('You have not checked it yet');
    // A program read it out of an older call: that stands beside it until its owner has looked at it.
    $page->assertSee('You have not checked it yet');
    $id = Str::match('/value="(promise:[0-9a-z]+)"/', (string) $page->getContent());
    readJobDoor($w)->confirm(Str::after($id, 'promise:'));
    checkOpen($w)->assertSee('is still open')->assertDontSee('You have not checked it yet');
    checkPress($w, 'ask', $id)->assertStatus(303);
    checkOpen($w)->assertDontSee('is still open');
    checkNext($w);
    expect(checkMade($w)['points'][1])->toMatchArray(['group' => 'open', 'asks' => 'them', 'label' => ['en' => 'Logo'], 'text' => ['en' => 'On which day?'], 'tag' => 'added after the call'])
        ->and(json_encode(checkMade($w)))->not->toContain('Okay, agreed');
});

it('never puts the promise of one person to another', function (array $caller, array $contacts, bool $isAsked) {
    $w = checkWorld([checkLine('l1')]);
    foreach ($contacts as $name) {
        $w['client']->contacts()->create(['name' => $name]);
    }
    $old = readJobCall($w, call: [...$caller, 'started_at' => now()->subDays(20), 'ended_at' => now()->subDays(20)->addMinutes(5)]);
    $topic = factsTopic($w, 'logo-payment', 'payment', 'Logo');
    factsFact($old, ['kind' => 'promise', 'status' => 'said', 'said_by' => 'them', 'speaker' => 'Client', 'topic_id' => $topic->id, 'value' => null, 'answer' => null, 'segment_index' => 1, 'start_ms' => 10_000, 'end_ms' => 14_000,
        'quote' => 'Okay, agreed.', 'quote_start' => 0, 'quote_end' => 13, 'happened_at' => now()->subDays(20)]);
    foreach ([checkOpen($w), $this->get($w['at'])] as $page) {
        $isAsked ? $page->assertOk()->assertSee('Okay, agreed.') : $page->assertOk()->assertDontSee('Okay, agreed.');
    }
})->with([
    'the same person' => [['caller_name' => 'james miller ', 'caller_source' => 'phone'], ['James Miller', 'Helen Ward'], true],
    'another one of the file' => [['caller_name' => 'Helen Ward', 'caller_source' => 'phone'], ['James Miller', 'Helen Ward'], false],
    'nobody knows who, and the file has two' => [['caller_name' => null, 'caller_source' => null], ['James Miller', 'Helen Ward'], false],
    'nobody knows who, and the file has none' => [['caller_name' => null, 'caller_source' => null], [], false],
    'the only person of the file' => [['caller_name' => null, 'caller_source' => null], ['James Miller'], true],
    'another name in the window, and the file has one' => [['caller_name' => 'Helen Ward', 'caller_source' => 'window_title', 'source_app' => 'whatsapp'], ['James Miller'], false],
    'a meeting with a title, and the file has one' => [['caller_name' => 'Website weekly', 'caller_source' => 'calendar'], ['James Miller'], false],
]);

it('lets whoever may only look at the workspace press nothing', function () {
    $w = checkWorld([checkLine('l1')]);
    $owner = User::factory()->create();
    $workspace = app(Workspaces::class)->current($owner);
    app(Workspaces::class)->addMember($workspace, $w['user'], WorkspaceRole::Viewer);
    $w['user']->forceFill(['current_workspace_id' => $workspace->id])->save();
    foreach (['session' => 'capture_sessions', 'draft' => 'client_page_drafts', 'client' => 'clients'] as $of => $table) {
        DB::table($table)->where('id', $w[$of]->id)->update(['workspace_id' => $workspace->id]);
    }
    $this->actingAs($w['user']->refresh());
    $this->get($w['at'].'/check')->assertOk()->assertDontSee('Next: send');
    foreach (['/want', '/change', '/next'] as $end) {
        $this->post($w['at'].$end)->assertForbidden();
    }
    expect(checkDid($w))->toBe([]);
});

<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\PageLinks;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
| What the other person sees of a page after a call (docs/MADAD_API.md, AG-07): the page to read, one last look before a yes, a no
| with its reason, and the page everybody said yes to. What a press means and what is saved is in PageAfterCallTest. Invented
| people and words only.
*/

require_once __DIR__.'/Support/page_world.php';

beforeEach(function (): void {
    Livewire::flushState();
    Mail::fake();
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    $this->travelTo('2027-01-05 08:16:00');
});

/** What a person reads of [$answer] from top to bottom, without what is only drawn behind a sheet and without unseen signs. */
function pageRead(TestResponse $answer): string
{
    $html = (string) preg_replace(['~<(style|script)\b.*?</\1>~s', '~<div class="behind".*?<!-- /behind -->~s'], '', (string) $answer->getContent());

    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5)));
}

/** The address behind the button [$step] of an opened page, as a browser without a script sends it. */
function pageStep(TestResponse $page, string $step, array $with = []): string
{
    $html = (string) $page->getContent();
    expect($html)->toContain('name="step" value="'.$step.'"');
    preg_match_all('/<input type="hidden" form="go" name="([^"]+)" value="([^"]*)">/', $html, $hidden);

    return '?'.http_build_query([...array_combine($hidden[1], $hidden[2]), ...$with, 'step' => $step]);
}

/** The owner sends another version of the page of [$w]. */
function pageNext(array $w, Closure $change): void
{
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->sendNewVersion($change($page->body()), $page->standing(), $at));
}

/**
 * A page with [$points] that was sent to James.
 *
 * @param  list<array<string, mixed>>  $points
 */
function pageOf(array $points, array $with = []): array
{
    $w = factsWorld();
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $w['page'] = $w['door']->addPage([...pageBody(), 'points' => $points, ...$with], 'khalid', ['james'], recordingId: $w['session']->id);
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));

    return $w;
}

const PAGE_SAYS_YES = ['answer' => 'yes', 'name' => 'James Carter'];

// ---- The page to read --------------------------------------------------------------------------------------------------

it('shows from whom it is, the call in the reader\'s own time, and every line in its group', function () {
    $w = pageWorld();
    $token = pageLink($w);

    expect(pageRead(pageGet($token)->assertOk()))->toContain('From Khalid Al Amri')
        ->toContain('Is this right, James Carter?')->toContain('New website for Harbor Foods')
        ->toContain('Our call on Tuesday 5 January 2027, 8:00 AM in London')
        ->toContain('Price and dates Needs your yes Website, 8 pages 5,000 SAR James Carter · First payment, 50% 2,500 SAR, Tuesday 5 January 2027 Go live Thursday 14 January 2027')
        ->toContain('Who does what')->toContain('Khalid Al Amri · Sends the price for the mobile app, Tuesday 5 January 2027')->toContain('James Carter · Sends the first payment, Tuesday 5 January 2027')
        ->toContain('Still open Logo, 800 SAR. Which day will you pay?')
        ->toContain('Not in this price The mobile app. It has its own price.')
        ->toContain('Yes, this is right Change something No');
    expect(pageRead(pageGet($token, '?lang=ar')->assertOk()->assertSee('lang="ar" dir="rtl"', false)))->toContain('من خالد العمري')
        ->toContain('هل هذا صحيح يا جيمس كارتر؟')->toContain('مكالمتنا يوم الثلاثاء 5 يناير 2027، 8:00 ص في لندن')
        ->toContain('الموقع، 8 صفحات 5,000 ريال')->toContain('ما زال مفتوحًا الشعار، 800 ريال. في أي يوم ستدفع؟')->toContain('غير مشمول في السعر التطبيق، وله سعر منفصل.')
        ->not->toContain('SAR');
});

it('leaves out no part of a line: who, name, words, note, amount, percent, day and time', function (string $group) {
    $points = [['id' => 'price', 'group' => 'price_dates', 'label' => ['en' => 'Website'], 'value' => ['money' => 500000, 'unit' => 'SAR']]];
    $parts = ['who' => 'james', 'label' => ['en' => 'NAMEOF'], 'text' => ['en' => 'WORDSOF'], 'note' => ['en' => 'NOTEOF'], 'tag' => 'added after the call'];
    $values = [[], ['money' => 12300, 'unit' => 'SAR'], ['percent' => 10], ['date' => '2027-02-03'], ['date' => '2027-02-03', 'time' => '16:05'], ['time' => '16:05'], ['money' => 12300, 'unit' => 'SAR', 'date' => '2027-02-03']];
    $seen = ['who' => 'James Carter · ', 'label' => 'NAMEOF', 'text' => 'WORDSOF', 'note' => 'NOTEOF', 'tag' => 'Added after the call', 'money' => '123 SAR', 'percent' => '10%', 'date' => 'Wednesday 3 February 2027', 'time' => '4:05 PM'];
    $expected = [];
    foreach (range(0, 31) as $bits) {
        $has = array_filter($parts, static fn (string $part): bool => ($bits >> (int) array_search($part, array_keys($parts), true) & 1) === 1, ARRAY_FILTER_USE_KEY);
        if (! isset($has['label']) && ! isset($has['text'])) {
            continue;
        }
        foreach ($values as $n => $value) {
            $id = "l{$bits}x{$n}";
            $words = array_map(static fn (mixed $is): mixed => is_array($is) ? ['en' => $is['en'].$id] : $is, $has);
            $points[] = ['id' => $id, 'group' => $group, ...$words, ...($value === [] ? [] : ['value' => $value])];
            $expected[$id] = array_intersect_key($seen, $has + $value);
        }
    }
    $w = pageOf($points, ['title' => ['en' => 'All kinds of lines']]);
    $html = (string) pageGet(pageLink($w))->assertOk()->getContent();
    preg_match_all('~<li id="line-([^"]+)".*?</li>~s', $html, $lines);
    $shown = array_combine($lines[1], array_map(static fn (string $line): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $line)), ENT_QUOTES))), $lines[0]));

    expect(array_keys($shown))->toEqualCanonicalizing(['price', ...array_keys($expected)]);
    foreach ($expected as $id => $all) {
        foreach ($all as $part => $text) {
            expect($shown[$id])->toContain(in_array($part, ['label', 'text', 'note'], true) ? $text.$id : $text);
        }
    }
})->with(['price_dates', 'tasks', 'not_included', 'open', 'terms']);

it('opens in the language its owner chose, and the other one is one press away', function () {
    $w = pageWorld();
    $link = fn (?string $language): string => basename(app(PageLinks::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, 'james', '4711', language: $language)['url']);

    $token = $link('ar');
    $this->get("/m/a/{$token}", ['Accept-Language' => 'en-GB'])->assertOk()->assertSee('lang="ar" dir="rtl"', false)->assertSee('hreflang="en"', false);
    $this->get("/m/a/{$token}?lang=en", ['Accept-Language' => 'ar'])->assertSee('lang="en" dir="ltr"', false);
    // Chosen in a language this page does not have: the browser's, as before.
    $this->get('/m/a/'.$link('ur'), ['Accept-Language' => 'ar'])->assertSee('lang="ar" dir="rtl"', false);
    $this->get('/m/a/'.$link(null), ['Accept-Language' => 'ar'])->assertSee('lang="ar" dir="rtl"', false);
});

it('speaks Urdu from right to left, with the times and amounts code wrote', function () {
    $people = [['id' => 'khalid', 'name' => ['ur' => 'سارہ']], ['id' => 'james', 'name' => ['ur' => 'عثمان']]];
    $w = pageOf([
        ['id' => 'shop', 'group' => 'price_dates', 'label' => ['ur' => 'آن لائن دکان'], 'value' => ['money' => 18000000, 'unit' => 'PKR']],
        ['id' => 'demo', 'group' => 'price_dates', 'label' => ['ur' => 'پہلا ڈیمو'], 'value' => ['date' => '2027-01-11']],
        ['id' => 'app', 'group' => 'not_included', 'text' => ['ur' => 'موبائل ایپ اور اشتہار۔']],
    ], ['title' => ['ur' => 'آن لائن دکان'], 'people' => $people, 'call' => ['day' => '2027-01-05', 'time' => '15:00', 'zone' => 'Asia/Karachi']]);

    $page = pageGet(pageLink($w))->assertOk()->assertSee('lang="ur" dir="rtl"', false)->assertDontSee('class="langs"', false);
    expect(pageRead($page))->toContain('سارہ کی طرف سے')->toContain('کیا یہ درست ہے، عثمان؟')->toContain('منگل 5 جنوری 2027')->toContain('3:00 PM')->toContain('کراچی')
        ->toContain('180,000')->toContain('پیر 11 جنوری 2027')->toContain('اس قیمت میں شامل نہیں موبائل ایپ اور اشتہار۔');
});

it('is whole without a script, small, and asks no other website for anything', function () {
    $points = pageBody()['points'];
    foreach (range(1, 60) as $n) {
        $points[] = ['id' => "more{$n}", 'group' => ['price_dates', 'tasks', 'not_included'][$n % 3], 'label' => ['en' => "Line {$n}", 'ar' => "سطر {$n}"], 'text' => ['en' => str_repeat('some words ', 8), 'ar' => str_repeat('بعض الكلمات ', 8)]];
    }
    $w = pageOf($points);
    $token = pageLink($w);
    $page = pageGet($token);
    foreach (['', '?step=no', '?step=change', pageStep($page, 'yes'), '?lang=ar'] as $rest) {
        $html = (string) pageGet($token, $rest)->assertOk()->getContent();
        expect(strlen($html))->toBeLessThan(120_000)
            ->and(preg_match('~<(?:link|script|img|iframe|source)[^>]+(?:src|href)="(?!data:,")~', $html))->toBe(0)
            ->and(array_filter(Str::matchAll('~(?:src|href|action)="(https?://[^"]+)"~', $html)->all(), static fn (string $to): bool => ! str_starts_with($to, url('/'))))->toBe([])
            ->and($html)->not->toContain('@import')->not->toContain('http-equiv="refresh"');
    }
    expect(pageRead($page))->toContain('Line 60');
});

// ---- Yes ---------------------------------------------------------------------------------------------------------------

it('asks for the name on one last look at the big points, and saves nothing before it is confirmed', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $before = pagePresses($w);
    $look = pageGet($token, pageStep(pageGet($token), 'yes'))->assertOk();

    expect(pageRead($look))->toContain('One last look')->toContain('You say yes to this:')->toContain('Website, 8 pages 5,000 SAR')->toContain('Go live Thursday 14 January 2027')
        ->toContain('And to everything else on this page.')->toContain('Your name')->toContain('Yes, I confirm')->toContain('Go back')
        ->not->toContain('Confirms the VAT')
        ->and(pagePresses($w))->toBe($before);
    pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => ''])->assertStatus(422)->assertSee('One last look')->assertSee('Please write your name.')->assertSee('aria-invalid="true"', false);
    pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => str_repeat('a', 121)])->assertStatus(422)->assertSee('at most 120 letters');
    expect(pagePresses($w))->toBe($before);

    expect(pageRead(pagePost($token, [...pageForm($look), ...PAGE_SAYS_YES])->assertOk()))->toContain('Agreed')->toContain('Both of you said yes.')->toContain('Tuesday 5 January 2027, 8:16 AM in London');
    expect($w['door']->page($w['page'])->state())->toBe(State::Agreed);
});

it('never shows a last look at a page they did not read: another version came meanwhile', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $read = pageGet($token);
    $yes = pageStep($read, 'yes');
    preg_match('~href="[^"]*?(\?[^"]*lang=ar[^"]*)"~', (string) $read->getContent(), $arabic);
    pageNext($w, function (array $body): array {
        $body['points'][4]['text'] = ['en' => 'Asks James to pay the VAT', 'ar' => 'يطلب من جيمس دفع الضريبة'];

        return $body;
    });

    // No price and no day is another one: the big points alone would not have told them.
    foreach ([$yes, pageStep($read, 'no'), pageStep($read, 'change')] as $step) {
        pageGet($token, $step)->assertOk()->assertSee('This has changed since you opened it')->assertSee('Asks James to pay the VAT')->assertDontSee('name="name"', false)->assertDontSee('name="reason"', false);
    }
    pageGet($token, html_entity_decode($arabic[1]))->assertOk()->assertSee('تغيّر هذا منذ أن فتحته')->assertSee('يطلب من جيمس دفع الضريبة');
    // An address without what they read is no yes either.
    pageGet($token, '?step=yes')->assertOk()->assertSee('Is this right,')->assertDontSee('name="name"', false);
    expect(pageRead(pageGet($token, pageStep(pageGet($token), 'yes'))->assertOk()))->toContain('One last look')->not->toContain('This has changed');
});

it('lets them read the new page first when their press failed for another reason too', function (array $press) {
    $w = pageWorld();
    $token = pageLink($w, last4: null);
    $form = pageForm(pageGet($token, pageStep(pageGet($token), 'yes')));
    $phone = pageKept(pagePost($token, ['answer' => 'opened', 'code' => $form['code']])->assertNoContent());
    pageNext($w, function (array $body): array {
        $body['points'][4]['text'] = ['en' => 'Asks James to pay the VAT', 'ar' => 'يطلب من جيمس دفع الضريبة'];

        return $body;
    });
    $this->travel(25)->hours();

    // The code of the opened page is too old, or a field is empty: the sheet must not come back with a text they never saw.
    $answer = pagePost($token, [...$form, ...$press], $phone)->assertStatus(409)->assertSee('This has changed since you opened it')->assertSee('Asks James to pay the VAT')
        ->assertDontSee('One last look')->assertDontSee('name="name"', false)->assertDontSee('name="words"', false);
    expect(pageForm($answer)['fingerprint'])->not->toBe($form['fingerprint'])->and($w['door']->page($w['page'])->answerOf('james'))->toBeNull();
})->with([
    'yes' => [PAGE_SAYS_YES],
    'yes without a name' => [['answer' => 'yes', 'name' => '']],
    'no' => [['answer' => 'no', 'step' => 'no', 'reason' => 'more time']],
    'no without a reason' => [['answer' => 'no', 'step' => 'no']],
    'not what we said' => [['answer' => 'no', 'step' => 'no', 'reason' => 'not what we said']],
    'different, without words' => [['answer' => 'no', 'step' => 'change', 'reason' => 'not what we said', 'words' => ' ']],
]);

it('takes a yes once, and an old one that comes again after a new version is told so', function () {
    $w = pageWorld('two', ['james', 'helen']);
    $token = pageLink($w);
    $form = pageForm(pageGet($token));
    pagePost($token, [...$form, ...PAGE_SAYS_YES])->assertOk()->assertSee('has your yes')->assertSee('It is agreed when everybody has said yes.');
    pagePost($token, [...$form, ...PAGE_SAYS_YES])->assertOk()->assertSee('has your yes');
    expect(pagePresses($w))->toBe(['sent', 'yes']);

    pageNext($w, function (array $body): array {
        $body['points'][0]['value']['money'] = 900000;

        return $body;
    });
    pagePost($token, [...$form, ...PAGE_SAYS_YES])->assertStatus(409)->assertSee('This has changed since you opened it')->assertSee('9,000 SAR')->assertDontSee('has your yes');
    expect($w['door']->page($w['page'])->answerOf('james'))->toBeNull();
});

it('keeps what they typed when a page stood open too long, and takes it at the second press', function () {
    $w = pageWorld();
    $token = pageLink($w, last4: null);
    $form = pageForm($look = pageGet($token, pageStep(pageGet($token), 'yes')));
    $phone = pageKept(pagePost($token, ['answer' => 'opened', 'code' => $form['code']])->assertNoContent());
    $this->travel(25)->hours();

    $again = pagePost($token, [...$form, ...PAGE_SAYS_YES], $phone)->assertStatus(422)->assertSee('Your answer was not saved')->assertSee('value="James Carter"', false)->assertSee('One last look');
    pagePost($token, [...pageForm($again), ...PAGE_SAYS_YES], $phone)->assertOk()->assertSee('Agreed');
    expect(pageRead($look))->toContain('One last look');
});

it('offers no yes that would be refused: after 30 days, to a reader, and to a page that needs a signature', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $this->travel(30 * 24 + 1)->hours();
    $phone = pageKept(pagePost($token, ['answer' => 'digits', 'digits' => '4711'])->assertOk());
    $late = pageGet($token, cookies: $phone)->assertOk()->assertSee('more than 30 days ago')->assertDontSee('value="yes"', false)->assertSee('name="step" value="no"', false);
    pageGet($token, '?'.http_build_query(['step' => 'yes', 'seen' => Str::match('/name="seen" value="([^"]+)"/', (string) $late->getContent())]), $phone)->assertOk()->assertSee('more than 30 days ago')->assertDontSee('name="name"', false);

    $two = pageWorld('two', ['james']);
    pageGet(pageLink($two, 'helen'))->assertOk()->assertSee('You can read this page. Nobody waits for your answer here.')->assertSee('5,000 SAR')->assertDontSee('name="step"', false);
    pageGet(pageLink($two, 'helen'), '?step=no')->assertOk()->assertDontSee('name="reason"', false);

    $sign = factsWorld();
    $door = ProjectFacts::of($sign['client']->id, (int) $sign['client']->workspace_id, (int) $sign['user']->id);
    $page = $door->addPage(pageBody(), 'khalid', ['james'], Kind::Agreement, $sign['session']->id);
    $door->press($page, fn (Page $now, int $at) => $now->sign('khalid', $now->fingerprint(), 'Khalid Al Amri', 'k1', $at, true));
    $door->press($page, fn (Page $now, int $at) => $now->send($now->fingerprint(), $at));
    pageGet(pageLink([...$sign, 'page' => $page]))->assertOk()->assertSee('5,000 SAR')->assertDontSee('value="yes"', false)->assertSee('name="step" value="no"', false);
});

it('takes the day they pick among the offered ones with their yes', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $page = pageGet($token)->assertSee('Pick a day')->assertSee('Friday 8 January 2027')->assertSee('name="pick[logo]" value="0"', false);
    $look = pageGet($token, pageStep($page, 'yes', ['pick' => ['logo' => '0']]))->assertOk();
    expect(pageRead($look))->toContain('Logo · Which day will you pay? 800 SAR, Friday 8 January 2027');
    $picks = html_entity_decode(Str::match('/name="picks" value="([^"]*)"/', (string) $look->getContent()));

    pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => '', 'picks' => $picks])->assertStatus(422)->assertSee('Friday 8 January 2027');
    expect(pageRead(pagePost($token, [...pageForm($look), ...PAGE_SAYS_YES, 'picks' => $picks])->assertOk()))->toContain('Your next steps')->toContain('Logo, 800 SAR Friday 8 January 2027');
    expect($w['door']->page($w['page'])->agreedBody()['points'][7]['value'])->toEqual(['date' => '2027-01-08', 'money' => 80000, 'unit' => 'SAR']);
    // The copy to keep has their day too, and no open question any more.
    pageGet($token, '/copy')->assertOk()->assertSee('Friday 8 January 2027')->assertDontSee('Still open')->assertSee('8:00 AM in London');
});

it('keeps the picked day when they go back, change the language or forget their name', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $look = pageGet($token, pageStep(pageGet($token), 'yes', ['pick' => ['logo' => '0']]));
    $picks = html_entity_decode(Str::match('/name="picks" value="([^"]*)"/', (string) $look->getContent()));
    $noName = pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => '', 'picks' => $picks])->assertStatus(422);
    foreach ([$look, $noName] as $sheet) {
        preg_match('~<a class="btn" href="[^"?]*(\?[^"]*)"~', (string) $sheet->getContent(), $back);
        // Back on the page the question stands where it stood, with their answer in it, and the next yes takes it along.
        $page = pageGet($token, html_entity_decode($back[1]))->assertOk()->assertSee('Still open');
        expect((string) $page->getContent())->toMatch('/name="pick\[logo\]" value="0"\s+checked/')->not->toMatch('/name="pick\[logo\]" value=""\s+checked/');
        preg_match('~href="[^"?]*(\?[^"]*lang=ar[^"]*)"~', (string) $page->getContent(), $arabic);
        expect((string) pageGet($token, html_entity_decode($arabic[1]))->getContent())->toMatch('/name="pick\[logo\]" value="0"\s+checked/');
        expect(pageRead(pageGet($token, pageStep($page, 'yes', ['pick' => ['logo' => '0']]))))->toContain('800 SAR, Friday 8 January 2027');
    }
});

it('reads no field that is far too long, and shows no answer that this page does not offer', function (string $picks) {
    $w = pageWorld();
    $token = pageLink($w);
    $sent = [...pageForm(pageGet($token, pageStep(pageGet($token), 'yes'))), ...PAGE_SAYS_YES, 'picks' => $picks];
    foreach ([[], ['name' => '']] as $with) {
        $answer = pagePost($token, [...$sent, ...$with])->assertStatus(422)->assertDontSee('Friday 8 January 2027, ')->assertDontSee('800 SAR, ');
        expect((string) $answer->getContent())->not->toMatch('/name="picks" value="[^"]*2027/');
    }
    expect($w['door']->page($w['page'])->answerOf('james'))->toBeNull();
})->with(['70 KB of spaces' => ['{"logo":{"date":"2027-01-08"}'.str_repeat(' ', 70 * 1024).'}'], 'another day' => ['{"logo":{"date":"2027-01-09"}}']]);

it('leaves a question open that nobody answered, and takes no answer that was not offered', function (mixed $pick) {
    $w = pageWorld();
    $token = pageLink($w);
    $look = pageGet($token, pageStep(pageGet($token), 'yes', ['pick' => $pick]))->assertOk()->assertSee('One last look');
    expect((string) $look->getContent())->toContain('name="picks" value="[]"')->and(pageRead($look))->not->toContain('Logo');
    pagePost($token, [...pageForm($look), ...PAGE_SAYS_YES, 'picks' => '[]'])->assertOk();
    expect($w['door']->page($w['page'])->agreedBody()['points'][7]['group'])->toBe('open');
})->with(['nothing' => [['logo' => '']], 'one that is not there' => [['logo' => '7']], 'another line' => [['price' => '0']], 'no number' => [['logo' => '0x0']], 'a list in it' => [['logo' => ['0']]], 'no list' => ['logo']]);

// ---- No ----------------------------------------------------------------------------------------------------------------

it('takes a no with four reasons and a few words, says that nothing is agreed, and gives it back', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $why = pageGet($token, pageStep(pageGet($token), 'no'))->assertOk();
    expect(pageRead($why))->toContain('Why not?')->toContain('gets your answer. Nothing is agreed.')
        ->toContain('This is not what we said I need more time I want to talk first I do not want this any more')->toContain('Add a few words, if you like');

    pagePost($token, [...pageForm($why), 'answer' => 'no', 'step' => 'no', 'words' => 'MYWORDS'])->assertStatus(422)->assertSee('Please choose why.')->assertSee('MYWORDS');
    $done = pagePost($token, [...pageForm($why), 'answer' => 'no', 'step' => 'no', 'reason' => 'talk first', 'words' => 'MYWORDS'])->assertOk();
    expect(pageRead($done))->toContain('Khalid Al Amri has your answer')->toContain('Nothing is agreed. You can still open this page and say yes, or change it.')->toContain('Your answer: I want to talk first')->toContain('Take my answer back');

    expect(pageRead(pageGet($token)))->toContain('Your answer: I want to talk first')->toContain('Yes, this is right Change something No');
    pagePost($token, [...pageForm($done), 'answer' => 'back'])->assertOk()->assertDontSee('Your answer: I want to talk first')->assertSee('Is this right,');
    pagePress($token, PAGE_SAYS_YES)->assertOk()->assertSee('Agreed');
});

it('leads "This is not what we said" and "Change something" to the lines, to tap what is different', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $page = pageGet($token);
    $list = pagePost($token, [...pageForm($page), 'answer' => 'no', 'step' => 'no', 'reason' => 'not what we said', 'words' => ' '])->assertOk()->assertSee('What is different?')->assertSee('Tap the line that is different.')->assertDontSee('role="alert"', false);
    expect(pagePresses($w))->toBe(['sent'])
        ->and(pageRead(pageGet($token, pageStep($page, 'change'))->assertOk()))->toContain('What is different?')->toContain('5,000 SAR')->toContain('Add a line')->toContain('I only have a question');
    $sheet = pagePost($token, [...pageForm($list), 'do' => 'line:0'])->assertOk();
    expect(pageRead($sheet))->toContain('Website, 8 pages: 5,000 SAR')->toContain('What should it say?')->and(pagePresses($w))->toBe(['sent']);

    // With their words it is a no, as before: nothing is agreed, and no line of the page changes from it.
    pagePost($token, [...pageForm($page), 'answer' => 'no', 'step' => 'no', 'reason' => 'not what we said', 'words' => str_repeat('b', 501)])->assertStatus(422)->assertSee('at most 500 letters')->assertSee('Why not?');
    pagePost($token, [...pageForm($page), 'answer' => 'no', 'step' => 'no', 'reason' => 'not what we said', 'words' => 'The price was 4,500'])->assertOk()->assertSee('has your answer');
    expect($w['door']->page($w['page'])->answerOf('james')['data'])->toBe(['reason' => 'not what we said', 'words' => 'The price was 4,500'])->and(pagePresses($w))->toBe(['sent', 'no']);
});

// ---- Agreed ------------------------------------------------------------------------------------------------------------

it('shows after the yes only what this person does next, and what everybody waits for', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    pagePress($james, PAGE_SAYS_YES)->assertOk()->assertDontSee('Your next steps')->assertDontSee('as=calendar', false);
    // The other person's yes changes what stands here, and nothing says that it was Helen.
    $hers = pageRead(pagePress($helen, ['answer' => 'yes', 'name' => 'HELENSNAME'])->assertOk());
    expect($hers)->toContain('Agreed')->toContain('Everybody said yes.')->not->toContain('James Carter')->not->toContain('Your next steps');

    $his = pageRead(pageGet($james, '?step=done')->assertOk()->assertDontSee('HELENSNAME'));
    expect($his)->toContain('Agreed')->toContain('Your next steps First payment, 2,500 SAR Tuesday 5 January 2027 Sends the first payment Tuesday 5 January 2027')->not->toContain('Confirms the VAT')
        ->toContain('Add to calendar')->toContain('Do you also make deals on calls? Try Madad free');
    expect(pageRead(pageGet($james)->assertOk()->assertDontSee('name="step"', false)))->toContain('Everybody said yes to this page.')->toContain('Show what comes next')->not->toContain('Needs your yes');
});

it('names the version once there was more than one', function () {
    $w = pageWorld();
    $token = pageLink($w);
    pageNext($w, function (array $body): array {
        $body['points'][0]['value']['money'] = 600000;

        return $body;
    });
    pagePress($token, PAGE_SAYS_YES)->assertOk()->assertSee('Both of you said yes to version 2.');
    pageGet($token, '?lang=ar&step=done')->assertOk()->assertSee('اتفقنا')->assertSee('النسخة 2');
});

it('gives their days as a calendar file that every calendar reads, and nothing before it is agreed', function () {
    $w = pageOf([
        ['id' => 'first', 'group' => 'price_dates', 'who' => 'james', 'label' => ['en' => 'First payment; half, now', 'ar' => 'الدفعة الأولى'], 'value' => ['money' => 250000, 'unit' => 'SAR', 'date' => '2027-01-08']],
        ['id' => 'live', 'group' => 'price_dates', 'label' => ['en' => 'Go live', 'ar' => str_repeat('الإطلاق ', 12)], 'value' => ['date' => '2027-12-31']],
        ['id' => 'visit', 'group' => 'price_dates', 'label' => ['en' => 'Visit', 'ar' => 'الزيارة'], 'value' => ['date' => '2027-01-09', 'time' => '16:00']],
        ['id' => 'his', 'group' => 'tasks', 'who' => 'khalid', 'text' => ['en' => 'KHALIDSTASK', 'ar' => 'مهمة خالد'], 'value' => ['date' => '2027-01-10']],
        ['id' => 'none', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => 'NODAY', 'ar' => 'بلا يوم']],
    ]);
    $token = pageLink($w);
    pageGet($token, '/copy?as=calendar')->assertOk()->assertHeaderMissing('Content-Disposition')->assertSee('Is this right,');
    pagePress($token, PAGE_SAYS_YES)->assertOk();

    $file = pageGet($token, '/copy?as=calendar')->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->assertHeader('Content-Disposition', 'attachment; filename="dates.ics"');
    $text = (string) $file->getContent();
    $lines = explode("\r\n", str_replace("\r\n ", '', $text));
    expect(substr_count($text, "\n"))->toBe(substr_count($text, "\r\n"))->and(max(array_map(strlen(...), explode("\r\n", $text))))->toBeLessThanOrEqual(75)
        ->and($lines[0])->toBe('BEGIN:VCALENDAR')->and($text)->toEndWith("END:VCALENDAR\r\n")->and(substr_count($text, 'BEGIN:VEVENT'))->toBe(3)
        ->and($lines)->toContain('SUMMARY:First payment\; half\, now\, 2\,500 SAR', 'DTSTART;VALUE=DATE:20270108', 'DTEND;VALUE=DATE:20270109')
        // The last day of a year ends on the first of the next, whatever the time zone of the phone.
        ->toContain('SUMMARY:Go live', 'DTSTART;VALUE=DATE:20271231', 'DTEND;VALUE=DATE:20280101')
        // The call was between two countries, and a line does not say in which one four o'clock is: the words keep it.
        ->toContain('SUMMARY:Visit\, 4:00 PM (Riyadh or London time?)', 'DTSTART;VALUE=DATE:20270109')
        ->and($text)->not->toContain('KHALIDSTASK')->not->toContain('NODAY')->not->toContain($token)->not->toContain($w['page'])->not->toContain('VALARM');
    // The same file each time, so nothing stands in a calendar twice.
    $this->travel(2)->hours();
    expect((string) pageGet($token, '/copy?as=calendar')->getContent())->toBe($text);
    foreach (explode("\r\n", (string) pageGet($token, '/copy?as=calendar&lang=ar')->assertOk()->getContent()) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75)->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }
});

it('never puts an amount to a task: which one is meant, only the reader knows', function (array $second) {
    $w = pageOf([
        ['id' => 'one', 'group' => 'price_dates', 'topic' => 'pay', 'who' => 'james', 'label' => ['en' => 'First part', 'ar' => 'الجزء الأول'], 'value' => ['money' => 100000, 'unit' => 'SAR']],
        ...($second === [] ? [] : [['id' => 'two', 'label' => ['en' => 'Second part', 'ar' => 'الجزء الثاني'], 'value' => ['money' => 400000, 'unit' => 'SAR'], ...$second]]),
        ['id' => 'pays', 'group' => 'tasks', 'topic' => 'pay', 'who' => 'james', 'text' => ['en' => 'Pays the second part', 'ar' => 'يدفع الجزء الثاني'], 'value' => ['date' => '2027-02-01']],
    ]);
    $token = pageLink($w);
    expect(pageRead(pagePress($token, PAGE_SAYS_YES)->assertOk()))->toContain('Pays the second part Monday 1 February 2027')->toContain('First part, 1,000 SAR')->not->toContain('Pays the second part, ');
    $file = (string) pageGet($token, '/copy?as=calendar')->getContent();
    expect($file)->toContain("SUMMARY:Pays the second part\r\n")->and(substr_count($file, 'BEGIN:VEVENT'))->toBe(1);
})->with([
    'both theirs' => [['group' => 'price_dates', 'topic' => 'pay', 'who' => 'james']], 'one of nobody' => [['group' => 'price_dates', 'topic' => 'pay']], 'one of the other side' => [['group' => 'price_dates', 'topic' => 'pay', 'who' => 'khalid']],
    'one still open' => [['group' => 'open', 'topic' => 'pay', 'asks' => 'james', 'text' => ['en' => 'Which day?', 'ar' => 'أي يوم؟']]], 'one without a topic' => [['group' => 'price_dates']], 'one that is not in the price' => [['group' => 'not_included', 'topic' => 'pay']],
    'only one on the page' => [[]],
]);

it('writes a picked answer into the calendar by its name, without the question', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $look = pageGet($token, pageStep(pageGet($token), 'yes', ['pick' => ['logo' => '0']]));
    pagePost($token, [...pageForm($look), ...PAGE_SAYS_YES, 'picks' => html_entity_decode(Str::match('/name="picks" value="([^"]*)"/', (string) $look->getContent()))])->assertOk();
    $file = str_replace("\r\n ", '', (string) pageGet($token, '/copy?as=calendar')->getContent());
    expect($file)->toContain("SUMMARY:Logo\, 800 SAR\r\n")->not->toContain('Which day will you pay');
});

it('says that a time can be of two places when the page does not know it', function () {
    $points = [
        ['id' => 'video', 'group' => 'price_dates', 'label' => ['en' => 'Video call', 'ar' => 'مكالمة فيديو', 'ur' => 'ویڈیو کال'], 'value' => ['date' => '2027-01-09', 'time' => '16:00']],
        ['id' => 'ring', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => 'Rings the office', 'ar' => 'يتصل بالمكتب', 'ur' => 'دفتر فون کریں گے'], 'value' => ['time' => '09:30']],
    ];
    $token = pageLink($w = pageOf($points));
    $page = pageGet($token);
    foreach ([$page, pageGet($token, pageStep($page, 'yes'))] as $answer) {
        expect(pageRead($answer))->toContain('4:00 PM (Riyadh or London time?)');
    }
    expect(pageRead($page))->toContain('9:30 AM (Riyadh or London time?)')->toContain('8:00 AM in London')
        ->and(pageRead(pageGet($token, '?lang=ar')))->toContain('(بتوقيت الرياض أم لندن؟)')
        ->and(pageRead(pageGet($token, '/copy')))->toContain('16:00 (Riyadh or London time?)')->toContain('16:00 (بتوقيت الرياض أم لندن؟)');
    expect(pageRead(pagePress($token, PAGE_SAYS_YES)->assertOk()))->toContain('9:30 AM (Riyadh or London time?)');

    // The same clock in both places, or one place only: nothing to ask, and a real time in the calendar.
    foreach ([['other_zone' => 'Asia/Kuwait'], []] as $other) {
        $token = pageLink(pageOf($points, ['call' => ['day' => '2027-01-05', 'time' => '11:00', 'zone' => 'Asia/Riyadh', ...$other]]));
        $page = pageGet($token);
        expect(pageRead($page))->toContain('4:00 PM')->not->toContain('time?')->and(pageRead(pageGet($token, '/copy')))->not->toContain('time?');
        pagePress($token, PAGE_SAYS_YES)->assertOk();
        expect((string) pageGet($token, '/copy?as=calendar')->getContent())->toContain("DTSTART:20270109T130000Z\r\n");
    }
});

it('tells somebody who only reads that the others said yes, never that they did', function () {
    $w = pageWorld('two', ['james']);
    [$james, $helen] = [pageLink($w), pageLink($w, 'helen')];
    pagePress($james, PAGE_SAYS_YES)->assertOk()->assertSee('Both of you said yes.');
    foreach (['?step=done', '', '/copy'] as $rest) {
        pageGet($helen, $rest)->assertOk()->assertSee('Everybody said yes')->assertDontSee('Both of you')->assertDontSee('Both said yes');
    }
});

it('puts a time into the calendar when everybody is in one place', function () {
    $w = pageOf([['id' => 'visit', 'group' => 'price_dates', 'label' => ['en' => 'Visit'], 'value' => ['date' => '2027-01-09', 'time' => '01:30']]],
        ['title' => ['en' => 'A visit'], 'call' => ['day' => '2027-01-05', 'time' => '11:00', 'zone' => 'Asia/Riyadh']]);
    $token = pageLink($w);
    pagePress($token, PAGE_SAYS_YES)->assertOk();

    expect((string) pageGet($token, '/copy?as=calendar')->getContent())->toContain("DTSTART:20270108T223000Z\r\n")->toContain("SUMMARY:Visit\r\n");
});

// ---- For everybody -----------------------------------------------------------------------------------------------------

it('is shut with its switch, the calendar and every step too', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $yes = pageStep(pageGet($token), 'yes');
    pagePress($token, PAGE_SAYS_YES)->assertOk();
    pageSwitch(false);
    foreach (['', $yes, '?step=no', '?step=change', '?step=done', '/copy', '/copy?as=calendar'] as $rest) {
        pageGet($token, $rest)->assertNotFound()->assertDontSee('Khalid')->assertDontSee('5,000');
    }
});

it('stays behind its lock with every step and the calendar', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $yes = pageStep(pageGet($token), 'yes');
    pagePress($token, PAGE_SAYS_YES)->assertOk();
    $this->travel(25)->hours();
    foreach (['', $yes, '?step=change', '?step=done', '/copy?as=calendar'] as $rest) {
        pageGet($token, $rest)->assertOk()->assertSee('name="digits"', false)->assertDontSee('5,000')->assertDontSee('James')->assertDontSee('Harbor')->assertDontSee('BEGIN:VCALENDAR');
    }
});

it('never says whether a page is binding, and none of the words nobody should read here', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $page = pageGet($token);
    $steps = ['', pageStep($page, 'yes'), pageStep($page, 'no'), pageStep($page, 'change')];
    $read = [];
    foreach (['en', 'ar'] as $language) {
        foreach ($steps as $step) {
            $read[] = pageRead(pageGet($token, ($step === '' ? '?' : $step.'&')."lang={$language}")->assertOk());
        }
    }
    pagePress($token, ['answer' => 'no', 'reason' => 'more time'])->assertOk();
    $read[] = pageRead(pageGet($token, '?step=done'));
    pagePress($token, PAGE_SAYS_YES)->assertOk();
    foreach (['en', 'ar'] as $language) {
        $read[] = pageRead(pageGet($token, "?step=done&lang={$language}"));
    }
    foreach ([...$read, implode(' ', (require resource_path('views/agreement/words.php'))['ur'])] as $text) {
        expect(PageWords::forbidden($text))->toBe([])->and(preg_match('/\b(?:AI|artificial|binding|part(?:y|ies)|reject(?:ed)?|accept the terms|hereby)\b/i', $text))->toBe(0);
    }
});

it('prints what people wrote as words only, in every step', function () {
    $evil = '<img src=x onerror=alert(1)>"\'><u>';
    $w = pageOf([
        ['id' => 'price', 'group' => 'price_dates', 'label' => ['en' => "Work {$evil}"], 'value' => ['money' => 500000, 'unit' => 'SAR'], 'note' => ['en' => "Note {$evil}"]],
        ['id' => 'task', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => "Task {$evil}"]],
        ['id' => 'ask', 'group' => 'open', 'asks' => 'james', 'goes_to' => 'tasks', 'label' => ['en' => "Ask {$evil}"], 'offered' => [['date' => '2027-01-08']]],
    ], ['title' => ['en' => "Title {$evil}"], 'people' => [['id' => 'khalid', 'name' => ['en' => "Khalid {$evil}"]], ['id' => 'james', 'name' => ['en' => "James {$evil}"]]]]);
    $token = pageLink($w);
    $page = pageGet($token);
    $look = pageGet($token, pageStep($page, 'yes', ['pick' => ['ask' => '0']]));
    $all = [$page, $look, pageGet($token, pageStep($page, 'no')), pagePost($token, [...pageForm($look), 'answer' => 'no', 'step' => 'no', 'reason' => $evil, 'words' => $evil]),
        pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => str_repeat($evil, 5)]), pagePost($token, [...pageForm($look), 'answer' => 'yes', 'name' => $evil, 'picks' => html_entity_decode(Str::match('/name="picks" value="([^"]*)"/', (string) $look->getContent()))]), pageGet($token), pageGet($token, '?step=done'), pageGet($token, '/copy')];
    foreach ($all as $answer) {
        expect((string) $answer->getContent())->not->toContain('<img')->not->toContain('<u>')->toContain('&lt;img');
    }
    $file = str_replace("\r\n ", '', (string) pageGet($token, '/copy?as=calendar')->getContent());
    expect(substr_count($file, 'BEGIN:VEVENT'))->toBe(1);
});

<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Answering\FairAnswer;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\ProjectFacts;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Unit\Madad\Agreed\Support\Story;

/*
| The owner answers a page after a call (docs/MADAD_API.md, AG-09): every story of the shared table that has the owner or the other
| side in it, pressed through the real pages of both, and what must never happen in between. Invented people and words only.
*/

require_once __DIR__.'/Support/answer_world.php';

beforeEach(function (): void {
    Livewire::flushState();
    Mail::fake();
    Queue::fake();
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    $this->travelTo('2027-01-05 08:16:00');
});

/** @return array<string, mixed> the story [$id] of the shared table */
function answerStory(string $id): array
{
    return array_find(Book::table('agreed_page')['stories'], static fn (array $story): bool => $story['id'] === $id);
}

dataset('stories', array_map(static fn (int $n): string => 'P'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), [...range(2, 13), ...range(18, 28)]));

it('lives every story of the shared table through the real pages', function (string $id) {
    $story = answerStory($id);
    $body = pageBody($story['page']);
    $w = pageWorld($story['page'], $story['others']);
    $start = now();
    $links = [];
    foreach ($story['others'] as $person) {
        $links[$person] = pageLink($w, $person);
    }
    $first = array_map(static fn (string $token): array => pageForm(pageGet($token)), $links);
    $lines = [];
    $presses = [];
    foreach (array_slice($story['steps'], 1) as [$what, $with, $want]) {
        $this->travelTo($start->copy()->addSeconds($with['at'] ?? 0));
        $person = $with['person'] ?? null;
        $token = $links[$person] ?? '';
        $name = $with['name'] ?? '';
        $before = $w['door']->page($w['page']);
        $isRefused = str_starts_with($want, 'refused');
        // After a day the page asks a phone it does not know for four digits first.
        $phone = $token !== '' && str_contains((string) pageGet($token)->getContent(), 'name="digits"') ? pageKept(pagePost($token, ['answer' => 'digits', 'digits' => '4711'])->assertOk()) : [];
        if ($what === 'opened') {
            pagePost($token, ['answer' => 'opened', 'code' => pageForm(pageGet($token))['code']])->assertStatus(204);
        } elseif ($what === 'yes') {
            $form = ($with['seen'] ?? 'now') === 'v1' ? $first[$person] : ($before->state()->isOut() ? pageForm(pageGet($token, cookies: $phone)) : $first[$person]);
            // The same press once more is the same opened page.
            $form = $presses[$with['press'].$person] ??= $form;
            pagePost($token, [...$form, 'answer' => 'yes', 'name' => $name, 'picks' => isset($with['picks']) ? json_encode($with['picks']) : ''], $phone);
        } elseif ($what === 'no') {
            pagePress($token, ['answer' => 'no', 'reason' => $with['reason'], 'words' => $with['words'] ?? '']);
        } elseif ($what === 'take_answer_back') {
            pagePress($token, ['answer' => 'back']);
        } elseif ($what === 'ask' && ! $isRefused) {
            answerAsks($token, $body, $with)->assertOk();
            foreach ($with['changes'] as $change) {
                $lines[answerLineOf($change)] = $change['id'];
            }
        } elseif ($what === 'ask') {
            // No sheet lets anybody write it: it comes from something that is no browser.
            pagePress($token, ['answer' => 'changes', 'name' => $name, 'changes' => json_encode($with['changes']), 'picks' => '']);
        } elseif ($what === 'reply') {
            $page = answerGet($w)->assertOk();
            $asked = array_merge(...array_map(static fn (string $one): array => $before->answerOf($one)['data']['changes'] ?? [], $story['others']));
            $typed = ['note' => $with['note'] ?? ''];
            foreach ($asked as $change) {
                $answer = $with['answers'][$lines[answerLineOf($change)]] ?? null;
                if ($answer !== null) {
                    $typed["a[{$change['id']}]"] = is_array($answer) ? 'offer' : $answer;
                }
                if (isset($answer['offer']['money'])) {
                    $typed["o[{$change['id']}][money]"] = PageFields::amount($answer['offer']['money'], 'SAR');
                }
            }
            answerPress($w, $page, 'reply', $typed)->assertStatus($isRefused ? 422 : 200);
        } elseif ($what === 'send_new_version') {
            $page = answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:2')->assertOk();
            $page = answerPress($w, $page, 'put:2', ['f[date]' => pageBody($with['body'])['points'][2]['value']['date']])->assertOk();
            answerPress($w, $page, 'send_new')->assertOk();
        } elseif ($what === 'close' || ($what === 'take_back' && ! $isRefused)) {
            answerPress($w, answerGet($w)->assertOk(), $what)->assertOk();
        } elseif ($what === 'take_back') {
            answerSend($w, ['do' => 'take_back', 'seen' => $before->standing()])->assertStatus(409);
        } else {
            throw new RuntimeException("The story {$id} has a press nobody can do here: {$what}.");
        }
        $after = $w['door']->page($w['page']);
        $isRefused ? expect($after->events())->toHaveCount(count($before->events()), "{$id}: {$what} was refused and wrote something") : expect($after->state()->value)->toBe($want, "{$id}: {$what}");
    }

    // The end of the table. A new line has an id of ours there, so it is asked for by its words.
    $now = $w['door']->page($w['page']);
    $asked = $story['end'];
    $isNew = static fn (string $line): bool => ! in_array($line, array_column($body['points'], 'id'), true);
    foreach (['date', 'money', 'text'] as $field) {
        foreach (array_filter(array_keys($asked[$field] ?? []), $isNew) as $line) {
            $found = array_find(($now->state()->isAgreed() ? $now->agreedBody() : $now->body())['points'], static fn (array $one): bool => str_starts_with($one['id'], 'l-'));
            expect($found['value'][$field] ?? null)->toBe($asked[$field][$line]);
            unset($asked[$field][$line]);
        }
    }
    $told = new Story(Book::table('agreed_page')['pages'], $story['page'], 'khalid', $story['others'], 'confirm');
    $told->page = $now;
    expect($told->end(array_filter($asked, static fn (mixed $want): bool => $want !== [])))->toEqual(array_filter($asked, static fn (mixed $want): bool => $want !== []));
    // What the owner sees at the end is what is true, and nothing else.
    $shown = pageText(answerGet($w)->assertOk());
    expect(str_contains($shown, 'Both said yes') || str_contains($shown, 'Everybody said yes'))->toBe($now->state()->isAgreed(), $id);
})->with('stories');

it('is not there while the switch is off, for a stranger, for another workspace, and for a page that was never sent', function () {
    $w = pageWorld();
    answerGet($w)->assertOk();
    $stranger = User::factory()->create();
    test()->actingAs($stranger)->get("/madad/pages/{$w['page']}/answer")->assertNotFound();
    test()->actingAs($stranger)->post("/madad/pages/{$w['page']}/answer", ['do' => 'close', 'seen' => $w['door']->page($w['page'])->standing()])->assertNotFound();
    $draft = $w['door']->addPage(pageBody('website'), 'khalid', ['james'], recordingId: null);
    test()->actingAs($w['user'])->get("/madad/pages/{$draft}/answer")->assertNotFound();
    test()->actingAs($w['user'])->get('/madad/pages/01999999-0000-7000-8000-000000000000/answer')->assertNotFound();

    pageSwitch(false);
    answerGet($w)->assertNotFound();
    answerSend($w, ['do' => 'close', 'seen' => $w['door']->page($w['page'])->standing()])->assertNotFound();
    expect(pagePresses($w))->toBe(['sent']);
});

/** The website page, where James wants the price, the last day and one more line; the first two only together. */
function answerThreeChanges(): array
{
    $w = pageWorld();
    $token = pageLink($w);
    $story = array_find(Book::table('agreed_page')['stories'], static fn (array $one): bool => count(array_find($one['steps'], static fn (array $step): bool => $step[0] === 'ask')[1]['changes'] ?? []) === 3);
    answerAsks($token, pageBody($story['page']), array_find($story['steps'], static fn (array $step): bool => $step[0] === 'ask')[1])->assertOk();

    return [$w, $token];
}

it('changes nothing by looking, and sends nothing until every change has its answer', function () {
    [$w] = answerThreeChanges();
    $before = $w['door']->page($w['page'])->events();
    foreach (['', '?show=change', '?lang=ur', '?lang=ar', '?do=close', '?do=reply'] as $query) {
        answerGet($w, $query)->assertOk();
    }
    $page = answerGet($w);
    $ids = answerIds($page);
    expect($ids)->toHaveCount(3)->and(pageDocument($page)->querySelectorAll('[checked]')->length)->toBe(0);
    answerPress($w, $page, 'reply')->assertStatus(422)->assertSee('Please answer every change first.');
    answerPress($w, $page, 'reply', ["a[{$ids[0]}]" => 'accept'])->assertStatus(422);
    expect($w['door']->page($w['page'])->events())->toEqual($before);
});

it('sends an answer once, also when it is pressed twice', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    $keep = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'keep');
    $sent = answerForm($page, 'reply', $keep);
    answerSend($w, $sent)->assertRedirect();
    $count = count(pagePresses($w));
    answerSend($w, $sent)->assertRedirect();
    expect(pagePresses($w))->toHaveCount($count)->and($w['door']->page($w['page'])->version())->toBe(2);
});

it('sends nothing when James took his changes back while the owner was reading them', function () {
    [$w, $token] = answerThreeChanges();
    $sent = answerForm(answerGet($w), 'reply', array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds(answerGet($w))), 'accept'));
    pagePress($token, ['answer' => 'back'])->assertOk();
    answerSend($w, $sent)->assertStatus(409)->assertSee('Nothing was sent');
    expect($w['door']->page($w['page'])->version())->toBe(1)->and($w['door']->page($w['page'])->state()->isAgreed())->toBeFalse();
});

it('lets nothing of the owner leave the account: no private rule, no minute, no quote, and no price of a rule in their own text', function () {
    [$w, $token] = answerThreeChanges();
    // One rule that no change touches, and one whose limit is exactly the new price.
    factsRule($w);
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'MARKRULE never below 4,500 riyals']);
    $page = answerGet($w)->assertOk()->assertSee('MARKRULE')->assertSee('This is exactly your limit')->assertDontSee('4,321');
    $keep = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'keep');
    foreach (['I can not go under 4,321 SAR.', 'My limit is 4321', 'حدي ٤٬٣٢١ ريال'] as $text) {
        answerPress($w, $page, 'reply', [...$keep, 'note' => $text])->assertStatus(422)->assertSee('from your private rules');
    }
    expect($w['door']->page($w['page'])->version())->toBe(1);
    // The call is there, for the owner: its words, the minute, and the way to listen.
    expect(pageText($page))->toContain('5,000 SAR was said at 0:00')->toContain('The website is five thousand riyals')->and((string) $page->getContent())->toContain("{$w['session']->id}?t=0");
    answerPress($w, $page, 'reply', [...$keep, 'note' => 'I would like to keep it as it is.'])->assertOk();
    pageGet($token)->assertOk()->assertSee('I would like to keep it as it is.');

    $said = [];
    foreach (['', '?lang=ar', '?lang=ur', '?step=yes&seen='.substr($w['door']->page($w['page'])->fingerprint(), 0, 12), '?step=change', '?step=no', '/copy'] as $rest) {
        $said[$rest] = (string) pageGet($token, $rest)->getContent();
    }
    foreach ($w['user']->notifications()->get() as $bell) {
        $said[] = json_encode($bell->data, JSON_UNESCAPED_UNICODE);
    }
    foreach ($said as $where => $text) {
        foreach (['4,321', '4321', '٤٬٣٢١', 'five thousand riyals', 'start_ms', 'MARKRULE', 'I looked', 'In the call', 'was said at', 'hearing was not sure', $w['session']->id] as $secret) {
            expect($text)->not->toContain($secret, "{$secret} in {$where}");
        }
    }
});

it('shows the other person only what is new since the version they saw, and a yes to it is two presses', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    $ids = answerIds($page);
    answerPress($w, $page, 'reply', [...array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", $ids), 'accept'), "a[{$ids[2]}]" => 'keep'])->assertOk();
    $now = $w['door']->page($w['page']);
    expect([$now->version(), $now->state()->isAgreed()])->toBe([2, false]);

    $second = pageGet($token)->assertOk();
    expect(pageText($second))->toContain('Khalid Al Amri answered')->toContain('Only the marked lines are new.')->toContain('Show the whole page')->toContain('Your answer Logo')->toContain('As you asked')->toContain('Not as you asked')->not->toContain('Answered now');
    expect(pageDocument($second)->querySelectorAll('.marks li')->length)->toBeGreaterThan(0)->toBeLessThan(count($now->body()['points']));
    $sheet = pageTap($token, $second, 'step', 'yes')->assertOk();
    expect(pageDocument($sheet)->querySelector('#name')?->getAttribute('value'))->toBe('James Carter');
    pageTap($token, $sheet, 'answer', 'yes')->assertOk();
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('compares with the last version the other person really saw, and shows the whole page to whoever saw none', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w, 'james'), pageLink($w, 'helen')];
    pagePost($james, ['answer' => 'opened', 'code' => pageForm(pageGet($james))['code']])->assertStatus(204);
    $change = function (string $line, array $typed) use ($w): void {
        $page = answerPress($w, answerGet($w, '?show=change')->assertOk(), "line:{$line}")->assertOk();
        answerPress($w, answerPress($w, $page, "put:{$line}", $typed)->assertOk(), 'send_new')->assertOk();
    };
    $change('0', ['f[money]' => '6,000']);
    $change('2', ['f[date]' => '2027-01-29']);
    expect($w['door']->page($w['page'])->version())->toBe(3);

    // The price of version 2 is news for James in version 3 too: he never saw it.
    pageGet($james)->assertOk()->assertSee('changed the page')->assertSee('6,000 SAR')->assertSee('29 January');
    expect(pageDocument(pageGet($james))->querySelector('.marks')?->textContent)->toContain('6,000')->toContain('29');
    pageGet($helen)->assertOk()->assertDontSee('Only the marked lines are new.')->assertSee('6,000 SAR');
});

it('rings with the answer, never with a name or a price, and leads to the answer', function () {
    [$w, $token] = answerThreeChanges();
    $bell = $w['user']->notifications()->get()->first(fn ($n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED);
    expect(ActivityFeed::localized($bell)['title'])->toBe('An answer to your page: 3 changes');
    $all = json_encode($bell->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect($all)->toContain("/madad/pages/{$w['page']}/answer")->not->toContain('SAR')->not->toContain('January')->not->toContain('James')->not->toContain('Harbor');
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first', 'words' => 'MARKWORDS'])->assertOk();
    expect($w['user']->notifications()->get()->map(fn ($n): string => ActivityFeed::localized($n)['title'])->all())->toContain('An answer to your page: no');
    expect(pageText(answerGet($w)->assertOk()))->toContain('James Carter wants to talk first')->toContain('MARKWORDS')->not->toContain('rejected');
    // Every bell as it is saved, read past the app.
    $saved = json_encode(DB::table('notifications')->get()->map(fn (object $row): mixed => json_decode($row->data, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect($saved)->toContain('An answer to your page: no');
    foreach (['James', 'Khalid', 'Harbor', 'MARKWORDS', 'talk first', '5,000'] as $word) {
        expect($saved)->not->toContain($word);
    }
});

it('looks at the whole page a yes would make, and not only at the change, before it leaves one of the owner\'s rules', function () {
    [$w] = answerThreeChanges();
    // James asks for 4,500. Then the first half is 2,250, and that is what the rule is about.
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 2400, 'unit' => 'SAR'], 'text' => 'MARKRULE never less than 2,400 first']);
    $page = answerGet($w)->assertOk()->assertSee('MARKRULE')->assertSee('This breaks your own rule');
    $all = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'accept');
    $again = answerPress($w, $page, 'reply', $all)->assertStatus(422)->assertSee('Look again, or send it anyway.');
    expect($w['door']->page($w['page'])->version())->toBe(1);
    // What they chose is still there, and one more press sends it.
    answerPress($w, $again, 'reply', ['sure' => answerSure($again)])->assertOk();
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('shows the owner every language of a line that somebody wrote past the page\'s own fields', function () {
    $w = pageWorld();
    pagePress(pageLink($w), ['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => json_encode([['id' => 'c1', 'kind' => 'add', 'why' => 'want',
        'line' => ['group' => 'tasks', 'text' => ['en' => 'HARMLESSWORDS', 'ar' => 'كلمات أخرى تمامًا'], 'who' => 'khalid']]])]);
    $page = answerGet($w, '?lang=en')->assertOk();
    expect($w['door']->page($w['page'])->state()->value)->toBe('changes')->and(answerIds($page))->toHaveCount(1);
    $page->assertSee('HARMLESSWORDS')->assertSee('كلمات أخرى تمامًا')->assertSee('In another language the page would say this.');
});

it('writes a fair answer from fixed sentences with the values of the page only, in each language', function (string $lang) {
    $words = (require resource_path('views/madad/answer/words.php'))[$lang];
    foreach (['change', 'add', 'remove'] as $kind) {
        $mark = ['id' => 'c', 'kind' => $kind, 'about' => 'ABOUT', 'old' => $kind === 'add' ? '' : 'OLDVALUE', 'new' => $kind === 'remove' ? '' : 'NEWVALUE'];
        $says = FairAnswer::sentences($mark, $lang);
        expect($says['accept'])->toContain($kind === 'remove' ? 'OLDVALUE' : 'NEWVALUE')->and($says['keep'])->toContain($kind === 'add' ? 'NEWVALUE' : 'OLDVALUE')->and($says['offer'])->toContain(':new');
        foreach ($says as $sentence) {
            // Not a number of its own, and never a word about the call: code does not know what a number in it was about.
            expect(preg_match('/\d|\bcall\b|المكالمة|کال/u', $sentence))->toBe(0);
        }
    }
    expect(array_keys($words))->toBe(array_keys((require resource_path('views/madad/answer/words.php'))['en']));
})->with(['en', 'ar', 'ur']);

/** @param  list<string>  $lines  what was said in the call instead */
function answerCall(array $w, array $lines): void
{
    $w['transcript']->update(['segments' => array_map(static fn (int $n, string $text): array => ['speaker' => 'Me', 'start_ms' => $n * 10_000, 'end_ms' => $n * 10_000 + 4_000, 'language' => 'en', 'text' => $text], array_keys($lines), $lines)]);
}

it('never writes for the other person that something was said in the call, whatever was said there', function (string $line) {
    [$w] = answerThreeChanges();
    answerCall($w, [$line]);
    $page = answerGet($w, '?lang=en')->assertOk();
    $ready = json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true)['to'];
    expect($ready)->toHaveCount(3)->and(json_encode($ready, JSON_UNESCAPED_UNICODE))->toContain('I would like to keep this')->not->toContain('the call');
    // The owner reads the words as they were said, and judges for themselves.
    expect(pageText($page))->toContain($line);
})->with(['The website is not five thousand riyals', 'No, I never said 5,000 riyals', 'The hosting is 5,000 riyals a year', 'The website is five thousand riyals']);

it('names only the part of a line that it looked for in the call', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $line = array_find($w['door']->page($w['page'])->body()['points'], static fn (array $line): bool => isset($line['value']['percent'], $line['value']['date']));
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => json_encode([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => $line['id'], 'value' => ['percent' => 40]]])])->assertOk();
    answerCall($w, ['You pay 50 percent on 12 January']);
    $secret = trim((string) preg_replace('/\s+/u', ' ', (string) pageDocument(answerGet($w, '?lang=en')->assertOk())->querySelector('.secret')?->textContent));
    expect(preg_replace('/[\x{2066}-\x{2069}]/u', '', $secret))->toContain('50% was said at 0:00')->toContain('You pay 50 percent on 12 January')->not->toContain('5 January 2027');
});

it('writes no text for two people who asked, because each of them would read what the other one wanted', function () {
    $w = pageWorld('two', ['james', 'helen']);
    foreach (['james' => '4,800', 'helen' => '4,700'] as $person => $money) {
        $token = pageLink($w, $person);
        $sheet = pageTap($token, pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk(), 'do', 'line:0')->assertOk();
        pageTap($token, pageTap($token, $sheet, 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => $money])->assertOk(), 'answer', 'changes', ['name' => $person === 'james' ? 'James Carter' : 'Helen Ward'])->assertOk();
    }
    $page = answerGet($w, '?lang=en')->assertOk();
    expect(json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true)['to'])->toBe([])
        ->and(pageText($page))->toContain('More than one person asked')->toContain('Helen Ward')->not->toContain('A fair answer you can send');

    // The owner's own words still go to both, and what one of them wanted is read by nobody else.
    $ids = answerIds($page);
    answerPress($w, $page, 'reply', [...array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", $ids), 'keep'), 'note' => 'MARKNOTE'])->assertOk();
    expect(pageText(pageGet(pageLink($w, 'james'))->assertOk()))->not->toContain('4,700');
});

it('empties the box when the answers changed while the owner was reading, so that nobody reads what somebody else wanted', function (bool $isTakenBack) {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w, 'james'), pageLink($w, 'helen')];
    $asks = static function (string $token, string $name, string $money): void {
        $sheet = pageTap($token, pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk(), 'do', 'line:0')->assertOk();
        pageTap($token, pageTap($token, $sheet, 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => $money])->assertOk(), 'answer', 'changes', ['name' => $name])->assertOk();
    };
    $asks($james, 'James Carter', '4,800');
    $page = answerGet($w, '?lang=en')->assertOk();
    // The text the app wrote about James's wish is in the box, and before it is sent Helen asks for something else.
    $sent = answerForm($page, 'reply', ['a['.answerIds($page)[0].']' => 'accept', 'note' => 'Website, 8 pages: 4,800 SAR is fine.']);
    if ($isTakenBack) {
        pagePress($james, ['answer' => 'back'])->assertOk();
    }
    $asks($helen, 'Helen Ward', '4,700');

    // An answer that is not complete says so first in some orders: the box is empty all the same.
    $half = array_diff_key($sent, ['a' => 0]);
    expect(trim((string) pageDocument(answerSend($w, $half))->querySelector('#note')?->textContent))->toBe('');
    $again = answerSend($w, $sent)->assertStatus(409)->assertSee('Nothing was sent');
    expect(trim((string) pageDocument($again)->querySelector('#note')?->textContent))->toBe('')->and($w['door']->page($w['page'])->version())->toBe(1);
})->with(['both ask now' => false, 'only Helen asks now' => true]);

it('keeps the words of the owner when only something in their answer was missing', function () {
    [$w] = answerThreeChanges();
    $page = answerPress($w, answerGet($w)->assertOk(), 'reply', ['note' => 'MARKNOTE'])->assertStatus(422);
    expect(pageDocument($page)->querySelector('#note')?->textContent)->toBe('MARKNOTE');
});

it('looks for the old percent when an amount is asked for instead of it', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $line = array_find($w['door']->page($w['page'])->body()['points'], static fn (array $line): bool => isset($line['value']['percent'], $line['value']['date']));
    pagePress($token, ['answer' => 'changes', 'name' => 'James Carter', 'picks' => '', 'changes' => json_encode([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => $line['id'], 'value' => ['money' => 200000, 'unit' => 'SAR']]])])->assertOk();
    answerCall($w, ['You pay 50 percent first']);
    expect(pageText(answerGet($w, '?lang=en')->assertOk()))->toContain('50% was said at 0:00')->not->toContain('I did not find this in the call');
});

/** James wants 4,000 instead of 5,000, and nothing else. */
function answerOneChange(string $money = '4,000'): array
{
    $w = pageWorld();
    $token = pageLink($w);
    $sheet = pageTap($token, pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk(), 'do', 'line:0')->assertOk();
    pageTap($token, pageTap($token, $sheet, 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => $money])->assertOk(), 'answer', 'changes', ['name' => 'James Carter'])->assertOk();

    return [$w, $token];
}

/** The sentences the app has ready, by change and answer, as the script puts them into the box. */
function answerReady(TestResponse $page): array
{
    return json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true)['to'];
}

/** The tick that says "I know", with the rules it was asked for. */
function answerSure(TestResponse $page): string
{
    return (string) pageDocument($page)->querySelector('[name="sure"]')?->getAttribute('value');
}

function answerNote(array $w): string
{
    $page = $w['door']->page($w['page']);

    return (string) (array_find($page->events(), static fn (array $event): bool => $event['what'] === 'replied') === null ? '' : $page->said(array_find($page->events(), static fn (array $event): bool => $event['what'] === 'replied')['n'])['data']['note']);
}

it('writes its own text again from the last choice, when a press was refused and the owner chose something else', function () {
    [$w, $token] = answerOneChange();
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Never below 4,500 riyals']);
    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    $says = answerReady($page)[$id];
    $asked = answerPress($w, $page, 'reply', ["a[{$id}]" => 'accept', 'note' => $says['accept']])->assertStatus(422);
    expect(pageDocument($asked)->querySelector('#note')?->textContent)->toBe($says['accept']);

    answerPress($w, $asked, 'reply', ["a[{$id}]" => 'keep'])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($says['keep']));
    expect(pageText(pageGet($token)->assertOk()))->toContain('I would like to keep this')->toContain('Not as you asked')->not->toContain('4,000 SAR is fine');
});

it('writes the offer that was typed last into its own text, and changes no text with words of the owner', function () {
    [$w] = answerOneChange();
    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    $says = static fn (string $money): string => str_replace(':new', "\u{2068}{$money}\u{2069}", answerReady($page)[$id]['offer']);
    $offer = ["a[{$id}]" => 'offer', "o[{$id}][money]" => '4800'];
    // Another number than the one that was typed, in a text with their own words: it is not sent, and nothing is put right behind their back.
    answerPress($w, $page, 'reply', [...$offer, 'note' => $says('4700 SAR').' Thank you!'])->assertStatus(422)->assertSee('something else than what you chose');
    expect($w['door']->page($w['page'])->version())->toBe(1);
    answerPress($w, $page, 'reply', [...$offer, 'note' => $says('4700 SAR')])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($says('4,800 SAR')));
});

/** What the box holds for these answers, as script.blade.php writes it: first what stays, then the offers, then what is fine. */
function answerBox(TestResponse $page, array $how): string
{
    $box = [];
    foreach (['keep', 'offer', 'accept'] as $kind) {
        foreach ($how as $id => [$is, $new]) {
            if ($is === $kind) {
                $box[] = str_replace(':new', "\u{2068}{$new}\u{2069}", answerReady($page)[$id][$kind]);
            }
        }
    }

    return implode(' ', $box);
}

/** James asks for all of these: what he types, by the number of the line. */
function answerAsksFor(array $w, string $token, array $all): TestResponse
{
    $list = pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk();
    foreach ($all as $line => $typed) {
        $list = pageTap($token, pageTap($token, $list, 'do', "line:{$line}")->assertOk(), 'do', "put:{$line}", ['f[why]' => 'want', ...$typed])->assertOk();
    }
    pageTap($token, $list, 'answer', 'changes', ['name' => 'James Carter'])->assertOk();

    return answerGet($w, '?lang=en')->assertOk();
}

it('sends the text to the letter when it says what was chosen, with more than one offer in it', function (string $own) {
    $w = pageWorld();
    $token = pageLink($w);
    $page = answerAsksFor($w, $token, [0 => ['f[money]' => '4,000'], 1 => ['f[percent]' => '40', 'f[money]' => ''], 5 => ['f[date]' => '2027-01-20']]);
    [$price, $first, $task] = answerIds($page);
    $box = answerBox($page, [$price => ['offer', '4,800 SAR'], $first => ['offer', '45%'], $task => ['offer', 'Tuesday 12 January 2027']]);
    answerPress($w, $page, 'reply', ["a[{$price}]" => 'offer', "o[{$price}][money]" => '4,800', "a[{$first}]" => 'offer', "o[{$first}][percent]" => '45', "o[{$first}][money]" => '',
        "a[{$task}]" => 'offer', "o[{$task}][date]" => '2027-01-12', 'note' => $box.$own])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($box.$own))->toContain('Website, 8 pages: I can offer 4,800 SAR.')->toContain('First payment: I can offer 45%.')->toContain('I can offer Tuesday 12 January 2027.')
        // Each offer says what it is about.
        ->not->toContain('. I can offer');
})->with(['nothing of their own' => '', 'a word of their own' => ' Thank you!']);

it('says in an offer only what is another one than on the page, and never the old percent beside a new amount', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $page = answerAsksFor($w, $token, [1 => ['f[date]' => '2027-01-20']]);
    [$id] = answerIds($page);
    // What the page has now stands beside each field, so the script knows what is new.
    $field = static fn (string $part): ?string => pageDocument($page)->querySelector("[name=\"o[{$id}][{$part}]\"]")?->getAttribute('data-now');
    expect([$field('percent'), $field('date')])->toBe(['50', '2027-01-05']);
    $sent = ["a[{$id}]" => 'offer', "o[{$id}][money]" => '٢٠٠٠', "o[{$id}][percent]" => '50', "o[{$id}][date]" => '2027-01-20'];
    $says = static fn (string $new): string => str_replace(':new', "\u{2068}{$new}\u{2069}", answerReady($page)[$id]['offer']);
    expect(PageText::typed($says('X')))->toBe('James Carter · First payment: I can offer X.');

    $wrong = $says('2000 SAR, 50%, Wednesday 20 January 2027');
    answerPress($w, $page, 'reply', [...$sent, 'note' => $wrong.' Thank you!'])->assertStatus(422)->assertSee('something else than what you chose');
    $right = $says('2000 SAR, Wednesday 20 January 2027').' Thank you!';
    answerPress($w, $page, 'reply', [...$sent, 'note' => $right])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($right));
});

it('writes a percent once, also when its sign was typed', function () {
    $w = pageWorld();
    $page = answerAsksFor($w, pageLink($w), [1 => ['f[percent]' => '40', 'f[money]' => '']]);
    [$id] = answerIds($page);
    $right = str_replace(':new', "\u{2068}45%\u{2069}", answerReady($page)[$id]['offer']).' Thank you!';
    answerPress($w, $page, 'reply', ["a[{$id}]" => 'offer', "o[{$id}][percent]" => '45 %', "o[{$id}][money]" => '', 'note' => $right])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($right));
});

it('does the same in Arabic, for who reads the page in Arabic', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $page = answerAsksFor($w, $token, [0 => ['f[money]' => '4,000'], 5 => ['f[date]' => '2027-01-20']]);
    ClientAgreementLink::acrossPeople()->where('agreement_id', $w['page'])->update(['language' => 'ar']);
    $page = answerGet($w, '?lang=ur')->assertOk();
    [$price, $task] = answerIds($page);
    $fair = json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true);
    $day = $fair['days']['ar']['weekdays'][1].' 12 '.$fair['days']['ar']['months'][0].' 2027';
    expect($fair['language'])->toBe('ar')->and($day)->toBe(PageDay::write('2027-01-12', 'ar'))->and(array_keys($fair['days']))->toBe(['ar', 'ur']);
    $box = answerBox($page, [$price => ['offer', '4800 SAR'], $task => ['offer', $day]]);
    $sent = ["a[{$price}]" => 'offer', "o[{$price}][money]" => '4800', "a[{$task}]" => 'offer', "o[{$task}][date]" => '2027-01-12'];
    answerPress($w, $page, 'reply', [...$sent, 'note' => $fair['to'][$price]['accept'].' شكرًا'])->assertStatus(422);
    answerPress($w, $page, 'reply', [...$sent, 'note' => $box.' شكرًا'])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($box.' شكرًا'));
});

it('keeps two payments apart, each with its own percent', function (string $how, string $own) {
    $w = factsWorld();
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $body = pageBody();
    $last = [...$body['points'][1], 'id' => 'last', 'topic' => 'last payment', 'label' => ['en' => 'Last payment', 'ar' => 'الدفعة الأخيرة']];
    array_splice($body['points'], 2, 0, [[...$last, 'value' => [...$last['value'], 'date' => '2027-01-28']]]);
    $w['page'] = $w['door']->addPage($body, 'khalid', ['james'], recordingId: $w['session']->id);
    $w['door']->press($w['page'], fn (Page $page, int $at): State => $page->send($page->fingerprint(), $at));
    $token = pageLink($w);
    $page = answerAsksFor($w, $token, [1 => ['f[percent]' => '30', 'f[money]' => ''], 2 => ['f[percent]' => '40', 'f[money]' => '']]);
    [$first, $second] = answerIds($page);
    $box = answerBox($page, [$first => [$how, '35%'], $second => ['offer', '45%']]);
    answerPress($w, $page, 'reply', ["a[{$first}]" => $how, "o[{$first}][percent]" => '35', "o[{$first}][money]" => '', "a[{$second}]" => 'offer', "o[{$second}][percent]" => '45', "o[{$second}][money]" => '', 'note' => $box.$own])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($box.$own))->toContain('Last payment: I can offer 45%.');
})->with(['offer', 'keep'])->with(['', ' Thank you!']);

it('tells the script when a page came back, so that an empty box stays empty', function () {
    [$w] = answerOneChange();
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Never below 4,500 riyals']);
    $back = static fn (TestResponse $page): mixed => json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true)['back'];
    $page = answerGet($w)->assertOk();
    $asked = answerPress($w, $page, 'reply', ['a['.answerIds($page)[0].']' => 'accept', 'note' => ''])->assertStatus(422);
    expect($back($page))->toBeFalse()->and($back($asked))->toBeTrue();
});

it('leaves out what the owner took out of the text, and lets the rest follow the choice', function () {
    [$w] = answerThreeChanges();
    $page = answerGet($w)->assertOk();
    $says = answerReady($page);
    [$first, $second, $third] = array_keys($says);
    $all = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", array_keys($says)), 'keep');
    answerPress($w, $page, 'reply', [...$all, 'note' => $says[$first]['accept'].' '.$says[$third]['keep']])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed($says[$first]['keep'].' '.$says[$third]['keep']))->not->toContain(PageText::typed($says[$second]['keep']));
});

it('sends no text of the owner in which one of its own sentences still says the other choice', function () {
    [$w] = answerOneChange();
    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    $says = answerReady($page)[$id];
    $asked = answerPress($w, $page, 'reply', ["a[{$id}]" => 'keep', 'note' => 'Dear James. '.$says['accept'].' Thank you!'])->assertStatus(422)->assertSee('something else than what you chose');
    expect($w['door']->page($w['page'])->version())->toBe(1)->and(pageDocument($asked)->querySelector('#note')?->textContent)->toContain('Dear James.');
    // Their own words beside the right sentence stay as they are, to the letter.
    answerPress($w, $asked, 'reply', ['note' => 'Dear James. '.$says['keep'].'  Thank you!'])->assertOk();
    expect(answerNote($w))->toBe(PageText::typed('Dear James. '.$says['keep'].'  Thank you!'));
});

it('asks "I know" only for the rules that the last choice breaks, names each of them, and asks again for a new one', function () {
    [$w] = answerOneChange('4,300');
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'RULEONE never below 4,500 riyals']);
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4200, 'unit' => 'SAR'], 'text' => 'RULETWO never below 4,200 riyals']);
    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    $names = static fn (TestResponse $page): string => (string) pageDocument($page)->querySelector('.asks')?->textContent;
    $first = answerPress($w, $page, 'reply', ["a[{$id}]" => 'accept'])->assertStatus(422);
    expect($names($first))->toContain('RULEONE')->not->toContain('RULETWO');

    // The tick was for the first rule. Now the offer breaks the second one too: both are named, and nothing was sent.
    $second = answerPress($w, $first, 'reply', ["a[{$id}]" => 'offer', "o[{$id}][money]" => '4,100', 'sure' => answerSure($first)])->assertStatus(422);
    expect($names($second))->toContain('RULEONE')->toContain('RULETWO')->and($w['door']->page($w['page'])->version())->toBe(1);
    // A tick made by hand is none.
    answerPress($w, $second, 'reply', ['sure' => '1'])->assertStatus(422);

    // Keep breaks none: it goes without the tick, and the browser does not ask for it either.
    expect(pageDocument($second)->querySelector('[name="sure"]')?->hasAttribute('required'))->toBeFalse();
    answerPress($w, $second, 'reply', ["a[{$id}]" => 'keep'])->assertOk();
    expect($w['door']->page($w['page'])->version())->toBe(2);
});

it('sends what breaks two rules when the owner knows both', function () {
    [$w] = answerOneChange('4,100');
    foreach ([4500, 4200] as $limit) {
        factsRule($w, ['value' => ['kind' => 'amount', 'value' => $limit, 'unit' => 'SAR'], 'text' => "Never below {$limit}"]);
    }
    $page = answerGet($w)->assertOk();
    $asked = answerPress($w, $page, 'reply', ['a['.answerIds($page)[0].']' => 'accept'])->assertStatus(422);
    answerPress($w, $asked, 'reply', ['sure' => answerSure($asked)])->assertOk();
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('takes only what a line has out of a press, and a press made by hand breaks nothing', function (array $sent) {
    [$w] = answerThreeChanges();
    $page = $w['door']->page($w['page']);
    $count = count($page->events());
    $answer = answerSend($w, ['seen' => $page->standing(), 'version' => '1', 'list' => '', ...$sent]);
    expect($answer->getStatusCode())->toBeIn([200, 404, 422])->and($w['door']->page($w['page'])->events())->toHaveCount($count);
})->with([
    'words for a list' => [['do' => 'put:0', 'f' => ['only_if' => 'c1', 'money' => '4,800']]],
    'a list for words' => [['do' => 'put:0', 'f' => ['money' => ['4,800']]]],
    'no line with this number' => [['do' => 'line:99']], 'no number at all' => [['do' => 'put:abc', 'f' => ['money' => '1']]], 'minus one' => [['do' => 'out:-1']],
    'answers that are no answers' => [['do' => 'reply', 'a' => 'accept', 'o' => 'x', 'note' => ['x']]],
    'an answer nobody knows' => [['do' => 'reply', 'a' => ['c1' => 'agreed']]],
    'a press nobody knows' => [['do' => 'agree']], 'no press' => [[]],
    'a list that is none' => [['do' => 'send_new', 'list' => '{"changes":[{"id":']],
    'a list with a line that is not there' => [['do' => 'send_new', 'list' => '[{"id":"c1","kind":"change","line":"nowhere","value":{"money":1,"unit":"SAR"},"why":"want"}]']],
]);

it('takes no press from somebody who may only look at things in this workspace', function () {
    [$w] = answerThreeChanges();
    $page = answerGet($w)->assertOk();
    DB::table('workspace_user')->where(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id])->update(['role' => WorkspaceRole::Viewer->value]);
    foreach (['close', 'reply', 'change', 'send_new'] as $do) {
        app()->forgetInstance(Workspaces::class);
        answerSend($w, ['do' => $do, 'seen' => $w['door']->page($w['page'])->standing(), 'version' => '1'])->assertForbidden();
    }
    expect(pagePresses($w))->toBe(['sent', 'changes']);
});

it('calls no answer to an open question the answer of somebody who did not give it', function () {
    $w = pageWorld();
    $james = pageLink($w);
    $logo = (string) array_find_key(pageBody()['points'], static fn (array $line): bool => isset($line['offered']));
    $sheet = pageTap($james, pageTap($james, pageGet($james)->assertOk(), 'step', 'change')->assertOk(), 'do', "line:{$logo}")->assertOk();
    $list = pageTap($james, $sheet, 'do', "put:{$logo}", ['f[why]' => 'want', 'f[offer]' => 'other', 'f[date]' => '2027-01-15'])->assertOk();
    pageTap($james, $list, 'answer', 'changes', ['name' => 'James Carter'])->assertOk();
    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    answerPress($w, $page, 'reply', ["a[{$id}]" => 'offer', "o[{$id}][date]" => '2027-01-22'])->assertOk();

    $marks = (string) pageDocument(pageGet($james)->assertOk())->querySelector('.marks')?->textContent;
    expect($marks)->toContain('22 January')->toContain('Not as you asked')->not->toContain('Your answer');
});

it('rings with the general words when the one who answers is signed in to an account of their own', function () {
    $w = pageWorld();
    $token = pageLink($w);
    $this->actingAs(User::factory()->create());
    pagePress($token, ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();

    $bells = $w['user']->notifications()->get()->filter(fn ($n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED);
    expect($bells)->toHaveCount(1)->and(ActivityFeed::localized($bells->first())['title'])->toBe('An answer came to your agreement')->and(pagePresses($w))->toBe(['sent', 'yes']);
});

it('lets the owner go on without closing the page when one says no and another one asks for changes', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w, 'james'), pageLink($w, 'helen')];
    $sheet = pageTap($helen, pageTap($helen, pageGet($helen)->assertOk(), 'step', 'change')->assertOk(), 'do', 'line:0')->assertOk();
    pageTap($helen, pageTap($helen, $sheet, 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => '4,700'])->assertOk(), 'answer', 'changes', ['name' => 'Helen Ward'])->assertOk();
    pagePress($james, ['answer' => 'no', 'reason' => 'talk first'])->assertOk();

    answerGet($w)->assertOk()->assertSee('wants to talk first')->assertSee('4,700 SAR')->assertSee('show=change', false);
    $list = answerPress($w, answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:0')->assertOk(), 'put:0', ['f[money]' => '4,700'])->assertOk();
    answerPress($w, $list, 'send_new')->assertOk()->assertSee('4,700 SAR');
    $page = $w['door']->page($w['page']);
    expect($page->version())->toBe(2)->and($page->state())->toBe(State::Sent)->and($page->state()->isAgreed())->toBeFalse();
});

it('asks once more before a change of the owner\'s own breaks one of their rules, and lets no rule out in its words', function () {
    $w = pageWorld();
    $token = pageLink($w);
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'MARKRULE never below 4,500 riyals']);
    $list = answerPress($w, answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:0')->assertOk(), 'put:0', ['f[money]' => '4,000'])->assertOk();
    $asked = answerPress($w, $list, 'send_new')->assertStatus(422)->assertSee('This breaks your own rule')->assertSee('MARKRULE');
    expect(pagePresses($w))->toBe(['sent']);
    // The list is still there, and every other button works without the tick.
    answerPress($w, $asked, 'line:2')->assertOk();
    answerPress($w, $asked, 'send_new', ['sure' => '1'])->assertStatus(422);
    answerPress($w, $asked, 'send_new', ['sure' => answerSure($asked)])->assertOk()->assertSee('4,000 SAR');
    expect($w['door']->page($w['page'])->version())->toBe(2);
    pageGet($token)->assertOk()->assertDontSee('MARKRULE');

    $new = answerPress($w, answerGet($w, '?show=change')->assertOk(), 'new')->assertOk();
    // Nor in a list that was made by hand, in a language the owner does not look at.
    $byHand = fn (string $words): TestResponse => answerSend($w, ['do' => 'send_new', 'seen' => $w['door']->page($w['page'])->standing(), 'version' => '2', 'sure' => '1',
        'list' => PageText::of([['id' => 'c1', 'kind' => 'add', 'why' => 'want', 'line' => ['id' => 'n1', 'group' => 'not_included', 'text' => ['en' => 'Only words', 'ar' => $words]]]])]);
    foreach (['Nothing below 4,500 SAR', 'Nothing below four thousand five hundred riyals'] as $words) {
        answerPress($w, $new, 'put:', ['f[group]' => 'not_included', 'f[text]' => $words])->assertStatus(422)->assertSee('Please write only words here.');
        $byHand($words)->assertStatus(422);
    }
    expect($w['door']->page($w['page'])->version())->toBe(2);
    // The list itself is a good one: with other words it goes.
    $byHand('Only words too')->assertRedirect();
    expect($w['door']->page($w['page'])->version())->toBe(3);
});

it('sends its own fair sentence also when the other side asked for exactly the limit of a rule', function () {
    $w = pageWorld();
    $token = pageLink($w);
    factsRule($w, ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Never below 4,500 riyals']);
    $new = pageTap($token, pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk(), 'do', 'new')->assertOk();
    $list = pageTap($token, $new, 'do', 'put:', ['f[why]' => 'want', 'f[group]' => 'price_dates', 'f[text]' => 'Second website', 'f[money]' => '4,500'])->assertOk();
    pageTap($token, $list, 'answer', 'changes', ['name' => 'James Carter'])->assertOk();

    $page = answerGet($w)->assertOk();
    [$id] = answerIds($page);
    $fair = json_decode((string) pageDocument($page)->querySelector('#fair')?->textContent, true)['to'][$id]['keep'];
    expect($fair)->toContain('4,500');
    // A word of their own with that number tells the rule all the same.
    answerPress($w, $page, 'reply', ["a[{$id}]" => 'keep', 'note' => $fair.' My limit is 4,500.'])->assertStatus(422)->assertSee('from your private rules');
    answerPress($w, $page, 'reply', ["a[{$id}]" => 'keep', 'note' => $fair])->assertOk();
    expect($w['door']->page($w['page'])->version())->toBe(2);
});

it('says in the second window that an answer was sent, and not that it was this one', function () {
    [$w] = answerThreeChanges();
    [$here, $there] = array_map(static fn (string $way): array => answerForm($page = answerGet($w), 'reply', array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), $way)), ['keep', 'accept']);
    answerSend($w, $here)->assertRedirect();
    answerSend($w, $there)->assertRedirect();
    answerGet($w)->assertOk()->assertSee('An answer was sent before this one')->assertDontSee('You sent this already');
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeFalse();
});

it('tells the other person what became of each wish, and reads it from the page', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    $ids = answerIds($page);
    // The price is kept, the day is as they asked, the new line is not taken.
    $offered = array_find($ids, static fn (string $id): bool => pageDocument($page)->querySelector("[name=\"o[{$id}][money]\"]") !== null);
    $new = array_last($ids);
    $ways = [];
    foreach ($ids as $id) {
        $ways["a[{$id}]"] = $id === $offered || $id === $new ? 'keep' : 'accept';
    }
    answerPress($w, $page, 'reply', [...$ways, 'note' => 'MARKNOTE <b>the work is the same</b>'])->assertOk();

    $second = pageGet($token)->assertOk()->assertSee('MARKNOTE <b>the work is the same</b>');
    $marks = [];
    foreach (pageDocument($second)->querySelectorAll('.marks li') as $line) {
        $marks[] = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', (string) $line->textContent)));
    }
    expect($marks)->toBe(['Not as you asked Website, 8 pages 5,000 SAR', 'As you asked Go live Before: − Thursday 14 January 2027 New: + Monday 18 January 2027',
        'Your answer Logo New: + 800 SAR, Friday 8 January 2027', 'Not as you asked Khalid Al Amri · Shows the first design, Sunday 10 January 2027 This line is not on the page.']);
    // In their other language the same, and whoever opens it again still reads it.
    pageGet($token, '?lang=ar')->assertOk()->assertSee('ليس كما طلبت')->assertSee('MARKNOTE');
    pagePost($token, ['answer' => 'opened', 'code' => pageForm($second)['code']]);
    pageGet($token)->assertOk()->assertSee('Not as you asked')->assertSee('MARKNOTE');
});

it('says "as you asked" only when the page says so now, also after one more version', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    $ids = answerIds($page);
    answerPress($w, $page, 'reply', [...array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", $ids), 'accept'), 'a['.array_last($ids).']' => 'keep', 'note' => 'MARKNOTE'])->assertOk();
    pageGet($token)->assertOk()->assertSee('MARKNOTE');
    // Before James answered, the owner changes the day that they had accepted.
    $list = answerPress($w, answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:2')->assertOk(), 'put:2', ['f[date]' => '2027-01-29'])->assertOk();
    answerPress($w, $list, 'send_new')->assertOk();

    $marks = pageText(pageGet($token)->assertOk());
    expect($w['door']->page($w['page'])->version())->toBe(3)->and($marks)->toContain('Not as you asked Go live')->toContain('29 January')->toContain('As you asked Website, 8 pages')
        // It was written about version 2. Over version 3 it could say what is not true any more.
        ->not->toContain('MARKNOTE');
});

it('tells nobody what somebody else asked for, nor what the owner wrote to them', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w, 'james'), pageLink($w, 'helen')];
    pagePress($james, ['answer' => 'yes', 'name' => 'James Carter'])->assertOk();
    $sheet = pageTap($helen, pageTap($helen, pageGet($helen)->assertOk(), 'step', 'change')->assertOk(), 'do', 'line:0')->assertOk();
    pageTap($helen, pageTap($helen, $sheet, 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => '4,700'])->assertOk(), 'answer', 'changes', ['name' => 'Helen Ward'])->assertOk();
    $page = answerGet($w)->assertOk();
    expect(pageText($page))->toContain('This text goes to Helen Ward.');
    [$id] = answerIds($page);
    answerPress($w, $page, 'reply', ["a[{$id}]" => 'keep', 'note' => 'MARKNOTE the price stays.'])->assertOk();

    expect(pageText(pageGet($helen)->assertOk()))->toContain('Khalid Al Amri answered')->toContain('Not as you asked')->toContain('MARKNOTE');
    foreach (['', '?lang=ar', '/copy'] as $rest) {
        pageGet($james, $rest)->assertOk()->assertDontSee('MARKNOTE')->assertDontSee('4,700')->assertDontSee('Not as you asked');
    }
    pageGet($james)->assertSee('It says the same as the one you saw.');
});

it('calls a day that only Helen picked "answered now" for James', function () {
    $w = pageWorld('two', ['james', 'helen']);
    [$james, $helen] = [pageLink($w, 'james'), pageLink($w, 'helen')];
    pagePost($james, ['answer' => 'opened', 'code' => pageForm(pageGet($james))['code']])->assertStatus(204);
    $list = pageTap($helen, pageGet($helen)->assertOk(), 'step', 'change')->assertOk();
    $list = pageTap($helen, pageTap($helen, $list, 'do', 'line:7')->assertOk(), 'do', 'put:7', ['f[offer]' => '0'])->assertOk();
    $list = pageTap($helen, pageTap($helen, $list, 'do', 'line:0')->assertOk(), 'do', 'put:0', ['f[why]' => 'want', 'f[money]' => '4,700'])->assertOk();
    pageTap($helen, $list, 'answer', 'changes', ['name' => 'Helen Ward'])->assertOk();
    $page = answerGet($w)->assertOk();
    answerPress($w, $page, 'reply', ['a['.answerIds($page)[0].']' => 'accept'])->assertOk();

    expect(pageText(pageGet($james)->assertOk()))->toContain('changed the page')->toContain('Answered now · Logo')->toContain('4,700 SAR')->not->toContain('Your answer')->not->toContain('As you asked');
    expect(pageText(pageGet($helen)->assertOk()))->toContain('Your answer Logo')->toContain('As you asked Website, 8 pages')->not->toContain('Answered now');
});

it('still opens for the other person when an old answer in the database is not the one that was saved', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    answerPress($w, $page, 'reply', [...array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'accept'), 'a['.answerIds($page)[2].']' => 'keep', 'note' => 'MARKNOTE'])->assertOk();
    // One version later nothing hangs on that answer any more, so the page itself stays open.
    $list = answerPress($w, answerPress($w, answerGet($w, '?show=change')->assertOk(), 'line:2')->assertOk(), 'put:2', ['f[date]' => '2027-01-29'])->assertOk();
    answerPress($w, $list, 'send_new')->assertOk();
    pageGet($token)->assertOk()->assertDontSee('MARKNOTE')->assertSee('As you asked');
    DB::table('client_agreement_events')->where(['agreement_id' => $w['page'], 'what' => 'changes'])->update(['event' => 'x']);

    $text = pageText(pageGet($token)->assertOk());
    expect($text)->toContain('4,500 SAR')->toContain('29 January')->not->toContain('s you asked')->not->toContain('MARKNOTE');
});

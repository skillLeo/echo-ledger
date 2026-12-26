<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\KeyFacts\Book;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
    expect($ids)->toHaveCount(3)->and((string) $page->getContent())->not->toContain('checked');
    answerPress($w, $page, 'reply')->assertStatus(422)->assertSee('Please answer every change first.');
    answerPress($w, $page, 'reply', ["a[{$ids[0]}]" => 'accept'])->assertStatus(422);
    expect($w['door']->page($w['page'])->events())->toEqual($before);
});

it('sends an answer once, also when it is pressed twice, and refuses one that was given to other words', function () {
    [$w, $token] = answerThreeChanges();
    $page = answerGet($w);
    $keep = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'keep');
    $sent = answerForm($page, 'reply', $keep);
    answerSend($w, $sent)->assertRedirect();
    $count = count(pagePresses($w));
    answerSend($w, $sent)->assertRedirect();
    expect(pagePresses($w))->toHaveCount($count)->and($w['door']->page($w['page'])->version())->toBe(2);

    // James takes his changes back while the owner reads them: the owner's answer was to something that is gone.
    [$w, $token] = answerThreeChanges();
    $sent = answerForm(answerGet($w), 'reply', array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds(answerGet($w))), 'accept'));
    pagePress($token, ['answer' => 'back'])->assertOk();
    answerSend($w, $sent)->assertStatus(409)->assertSee('Nothing was sent');
    expect($w['door']->page($w['page'])->version())->toBe(1)->and($w['door']->page($w['page'])->state()->isAgreed())->toBeFalse();
});

it('lets nothing of the owner leave the account: no private rule, no minute, no quote, and no price of a rule in their own text', function () {
    [$w, $token] = answerThreeChanges();
    factsRule($w);
    $page = answerGet($w)->assertOk()->assertSee('4,321');
    $keep = array_fill_keys(array_map(static fn (string $id): string => "a[{$id}]", answerIds($page)), 'keep');
    foreach (['I can not go under 4,321 SAR.', 'My limit is 4321', 'حدي ٤٬٣٢١ ريال'] as $text) {
        answerPress($w, $page, 'reply', [...$keep, 'note' => $text])->assertStatus(422)->assertSee('from your private rules');
    }
    expect($w['door']->page($w['page'])->version())->toBe(1);
    answerPress($w, $page, 'reply', [...$keep, 'note' => 'I would like to keep it as it is.'])->assertOk();

    $said = [];
    foreach (['', '?lang=ar', '?lang=ur', '?step=yes&seen='.substr($w['door']->page($w['page'])->fingerprint(), 0, 12), '?step=change', '?step=no', '/copy'] as $rest) {
        $said[$rest] = (string) pageGet($token, $rest)->getContent();
    }
    foreach ($w['user']->notifications()->get() as $bell) {
        $said[] = json_encode($bell->data, JSON_UNESCAPED_UNICODE);
    }
    foreach ($said as $where => $text) {
        foreach (['4,321', '4321', '٤٬٣٢١', 'five thousand riyals', 'start_ms', 'MARKRULE', 'I looked', 'In the call'] as $secret) {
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

    $second = pageGet($token)->assertOk()->assertSee('Khalid Al Amri answered')->assertSee('Only the marked lines are new.')->assertSee('Show the whole page');
    expect(pageDocument($second)->querySelectorAll('.marks li')->length)->toBeGreaterThan(0)->toBeLessThan(count($now->body()['points']));
    $sheet = pageTap($token, $second, 'step', 'yes')->assertOk();
    expect(pageDocument($sheet)->querySelector('#name')?->getAttribute('value'))->toBe('James Carter');
    pageTap($token, $sheet, 'answer', 'yes')->assertOk();
    expect($w['door']->page($w['page'])->state()->isAgreed())->toBeTrue();
});

it('compares with the last version the other person really saw, and shows the whole page to whoever saw none', function () {
    $w = pageWorld('website', ['james', 'helen']);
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

it('rings with the name and the answer, never with a price, and leads to the answer', function () {
    [$w, $token] = answerThreeChanges();
    $bell = $w['user']->notifications()->get()->first(fn ($n): bool => ActivityFeed::kindOf($n) === ActivityFeed::AGREEMENT_ANSWERED);
    expect(ActivityFeed::localized($bell)['title'])->toBe('James Carter asks for 3 changes');
    $all = json_encode($bell->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect($all)->toContain("/madad/pages/{$w['page']}/answer")->not->toContain('SAR')->not->toContain('January');
    pagePress($token, ['answer' => 'no', 'reason' => 'talk first', 'words' => 'MARKWORDS'])->assertOk();
    expect($w['user']->notifications()->get()->map(fn ($n): string => ActivityFeed::localized($n)['title'])->all())->toContain('James Carter said no');
    answerGet($w)->assertOk()->assertSee('James Carter wants to talk first')->assertSee('MARKWORDS')->assertDontSee('rejected');
});

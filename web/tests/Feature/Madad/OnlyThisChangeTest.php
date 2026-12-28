<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\OnlyThisChange;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageCard;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Pack\Known;
use App\Services\Workspaces\Workspaces;

require_once __DIR__.'/Support/agreed_world.php';

/*
| After a call with a new price "What now?" offers a page with only this change (AG-12, point 4): the page both said yes to stands
| until the other side says yes to a new one.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    test()->travelTo(packTime('2026-12-25 11:00'));
    pageSwitch(true);
    madadFlag(InterfaceFlags::MD_SIGN, true);
    $this->person = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $this->file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'James', 'kind' => 'client']);
    $this->website = packTopic($this->file, 'website', 'price', ['en' => 'Website']);
    $this->live = packTopic($this->file, 'go-live', 'date', ['en' => 'Go live']);
    $this->first = packTopic($this->file, 'first-payment', 'payment', ['en' => 'First payment']);
    $this->points = [
        agreedLine('price', $this->website, agreedMoney(5000)),
        agreedLine('first', $this->first, ['percent' => 50, 'of' => 'price'], 'First payment'),
        agreedLine('rest', packTopic($this->file, 'rest', 'payment', ['en' => 'Rest']), ['rest_of' => 'price'], 'Rest'),
        agreedLine('live', $this->live, ['date' => '2027-01-14'], 'Go live'),
        agreedLine('logo', null, [], 'Logo', ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => 'Sends the logo']]),
    ];
    $this->agree = fn (Kind $kind = Kind::Confirm): string => agreedYesPage($this->file, packCall($this->file, '2026-12-01 15:00'), $this->points, '2026-12-02 10:00', kind: $kind);
    $this->later = packCall($this->file, '2026-12-10 10:30');
    $this->ask = fn (array $more = [], ?CaptureSession $call = null) => packDeal($call ?? $this->later, $this->website, 60_000, 'Okay, then 4,500.', 4500, $more);
    $this->post = fn (string $page, mixed $fact, ?User $by = null) => $this->actingAs($by ?? $this->person)->post("/madad/pages/{$page}/only-change", ['fact' => $fact]);
    $this->pages = fn (): int => ClientAgreement::acrossPeople()->whereNull('root_id')->count();
});

it('offers and makes no agreement while signing is switched off: nobody could open it', function (?string $verdict) {
    $page = ($this->agree)(Kind::Agreement);
    $fact = ($this->ask)(['verdict' => $verdict]);
    madadFlag(InterfaceFlags::MD_SIGN, false);
    $before = ($this->pages)();
    expect(OnlyThisChange::offers($this->file, $this->later->id))->toBe([]);
    ($this->post)($page, $fact->id)->assertStatus(409);
    expect(($this->pages)())->toBe($before);
})->with(['right', null]);

it('makes a page with the new price and what is counted from it, and with nothing else', function (Kind $kind) {
    $page = ($this->agree)($kind);
    $fact = ($this->ask)();

    expect(OnlyThisChange::offers($this->file, $this->later->id))->toBe([[
        'page' => $page, 'version' => 1, 'line' => 'price', 'topic' => ['id' => 'website', 'names' => ['en' => 'Website']], 'fact' => $fact->id,
        'was' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'], 'now' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal'], 'looked' => true,
    ]])->and(($this->pages)())->toBe(1); // To offer it makes nothing.

    $made = OnlyThisChange::make($this->file, $page, $fact->id);
    $new = agreedDoor($this->file)->page($made);
    $shown = array_column(PageCard::of($new->body(), 'me')['en']['points'], 1, 0);
    expect($shown)->toBe(['Website' => '4,500 SAR', 'First payment' => '2,250 SAR · 50%', 'Rest' => '2,250 SAR'])
        ->and([$new->state(), $new->kind, $new->others, $new->body()['call']])->toBe([State::Draft, $kind, ['them'], ['day' => '2026-12-10', 'time' => '10:30', 'zone' => 'Asia/Riyadh']])
        // Nothing is agreed by it: the first page stands.
        ->and(Known::of($this->file)->deals[$this->website->id]['agreed_page']['id'])->toBe($page);

    // James says yes to it: now it is the deal, and what the new page does not name stays as it was.
    agreedDoor($this->file)->press($made, fn (Page $page, int $at) => [$kind === Kind::Agreement ? $page->sign('me', $page->fingerprint(), 'Khalid', 'press-of-khalid', $at, codeOk: true) : null, $page->send($page->fingerprint(), $at)]);
    agreedAnswer($this->file, $made, 'yes', $kind);
    $known = Known::of($this->file);
    expect([$known->deals[$this->website->id]['value']['value'], $known->deals[$this->website->id]['agreed_page']['id'], $known->deals[$this->live->id]['value']['due'], $known->changes])->toBe([4500, $made, '2027-01-14', []])
        ->and(OnlyThisChange::offers($this->file, $this->later->id))->toBe([]);
})->with([Kind::Confirm, Kind::Agreement]);

it('takes the price along when only the first payment changed', function () {
    $page = ($this->agree)();
    $fact = packSaid($this->later, $this->first, 60_000, 'Make it forty percent first.', ['status' => 'offered', 'said_by' => 'them', 'verdict' => 'right', 'confirmed_at' => now(), 'value' => ['kind' => 'percent', 'value' => 40]]);
    $new = agreedDoor($this->file)->page((string) OnlyThisChange::make($this->file, $page, $fact->id));

    expect(array_column(PageCard::of($new->body(), 'me')['en']['points'], 1, 0))->toBe(['Website' => '5,000 SAR', 'First payment' => '2,000 SAR · 40%', 'Rest' => '3,000 SAR']);
});

it('writes the day that was meant', function () {
    $page = ($this->agree)();
    $fact = packSaid($this->later, $this->live, 60_000, 'Can it be on Monday the eighteenth?', ['status' => 'offered', 'said_by' => 'them', 'verdict' => 'right', 'confirmed_at' => now(), 'value' => ['kind' => 'weekday', 'value' => 'monday', 'due' => '2027-01-18']]);
    $new = agreedDoor($this->file)->page((string) OnlyThisChange::make($this->file, $page, $fact->id));

    expect(array_column(PageCard::of($new->body(), 'me')['en']['points'], 1, 0))->toBe(['Go live' => 'Monday 18 January 2027']);
});

it('makes no page from words that nobody has looked at', function (array $said) {
    $page = ($this->agree)();
    $fact = packSaid($this->later, $this->website, 60_000, 'Okay, then 4,500.', ['status' => 'accepted', 'said_by' => 'me', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal'],
        'answer' => ['said_by' => 'them', 'quote' => 'Yes.', 'start_ms' => 64_000, 'end_ms' => 65_000], ...$said]);
    $offer = OnlyThisChange::offers($this->file, $this->later->id)[0];

    expect([$offer['looked'], $offer['now']])->toBe([false, null])->and(json_encode($offer))->not->toContain('4500')
        ->and(OnlyThisChange::make($this->file, $page, $fact->id))->toBeNull()->and(($this->pages)())->toBe(1);
})->with(['only heard' => [[]], 'its proof changed' => [['proof_state' => 'changed']]]);

it('offers nothing that a page cannot say for sure', function (array $value, array $more = []) {
    $page = ($this->agree)();
    $fact = ($this->ask)(['value' => $value, ...$more]);

    expect(OnlyThisChange::offers($this->file, $this->later->id))->toBe([])->and(OnlyThisChange::make($this->file, $page, $fact->id))->toBeNull()->and(($this->pages)())->toBe(1);
})->with([
    'about' => [['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal', 'soft' => true]],
    'plus tax' => [['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal', 'tax' => 'plus']],
    'a month' => [['kind' => 'amount', 'value' => 4500, 'unit' => 'riyal', 'per' => 'month']],
    'other money' => [['kind' => 'amount', 'value' => 4500, 'unit' => 'dollar']],
    'called off' => [['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], ['status' => 'cancelled']],
    'the same price' => [['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal']],
]);

it('offers it only after the call it was said in, and only about the page that stands', function () {
    $page = ($this->agree)();
    $fact = ($this->ask)();
    $other = packCall($this->file, '2026-12-11 10:00');
    $second = agreedYesPage($this->file, $other, [agreedLine('price', $this->website, agreedMoney(4800))], '2026-12-11 12:00');

    expect(OnlyThisChange::offers($this->file, $other->id))->toBe([])->and(OnlyThisChange::offers($this->file, $this->later->id))->toBe([])
        ->and(OnlyThisChange::make($this->file, $page, $fact->id))->toBeNull()->and(OnlyThisChange::make($this->file, $second, $fact->id))->toBeNull();
});

it('makes one page of two presses', function () {
    $page = ($this->agree)();
    $fact = ($this->ask)();
    $first = ($this->post)($page, $fact->id)->assertStatus(303)->headers->get('Location');
    expect(($this->post)($page, $fact->id)->assertStatus(303)->headers->get('Location'))->toBe($first)->and(($this->pages)())->toBe(2);
    $this->get($first)->assertOk();
    // What its owner opens there before they send it.
    $word = tempnam(sys_get_temp_dir(), 'page');
    file_put_contents($word, (string) $this->get(str_replace('/send', '/file/word', (string) parse_url((string) $first, PHP_URL_PATH)))->assertOk()->getContent());
    $zip = new ZipArchive;
    $zip->open($word);
    expect(strip_tags((string) $zip->getFromName('word/document.xml')))->toContain('4,500')->not->toContain('5,000');
    $zip->close();
    unlink($word);

    // The first one went out: a press after that is a new page, and never changes what James has.
    $made = basename(dirname((string) parse_url((string) $first, PHP_URL_PATH)));
    agreedDoor($this->file)->press($made, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    ($this->post)($page, $fact->id)->assertStatus(303);
    expect(($this->pages)())->toBe(3)->and(agreedDoor($this->file)->page($made)->state())->toBe(State::Sent);
});

it('is there for nobody else, and says no when there is nothing to send any more', function () {
    $page = ($this->agree)();
    $fact = ($this->ask)();
    $stranger = User::factory()->create();
    ($this->post)($page, $fact->id, $stranger)->assertNotFound();

    // The other project is made with nobody signed in: the door opens only for the person who is.
    app('auth')->forgetGuards();
    $file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Omar']);
    $website = packTopic($file, 'website', 'price', ['en' => 'Website']);
    $omars = agreedYesPage($file, null, [agreedLine('price', $website, agreedMoney(9000))], '2026-12-02 10:00');
    // A page of one person and the words of another: nothing.
    ($this->post)($omars, $fact->id)->assertNotFound();
    ($this->post)($page, 'no-such-fact')->assertNotFound();
    ($this->post)($page, ['x'])->assertNotFound();
    $fact->update(['verdict' => 'not_important']);
    ($this->post)($page, $fact->id)->assertStatus(409);
    pageSwitch(false);
    ($this->post)($page, $fact->id)->assertNotFound();
    expect(($this->pages)())->toBe(2)->and(app(Workspaces::class)->current($stranger)->id)->not->toBe($this->file->workspace_id);
});

<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientTopic;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Pack\LikelyNames;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/agreed_world.php';

/*
| Which pages of a project are agreed pages (AG-12): only those that everybody said yes to, only of this person, and none whose call was
| moved to somebody else. What they say is only quoted (AgreedIsOnlyQuotedTest).
*/

beforeEach(function () {
    test()->travelTo(packTime('2026-12-25 11:00'));
    pageSwitch(true);
    $this->person = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $this->file = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'James · Harbor Foods', 'kind' => 'client']);
    $this->website = packTopic($this->file, 'website', 'price', ['en' => 'Website', 'ar' => 'الموقع']);
    $this->live = packTopic($this->file, 'go-live', 'date', ['en' => 'Go live']);
    $this->call = packCall($this->file, '2026-12-01 15:00');
});

/** [$call] had a live window: when it is moved, what it agreed is taken back too, which is another way through the door. */
function agreedLiveWindow(CaptureSession $call): void
{
    // Only pages from after the recording are looked at there, and a page is always made after it.
    DB::table('capture_sessions')->where('id', $call->id)->update(['created_at' => $call->started_at]);
    $call->refresh();
    MadadCall::query()->create([...$call->only(['workspace_id', 'user_id', 'client_id']), 'capture_session_id' => $call->id, 'tickets' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);
}

it('quotes no page that is not agreed', function (string $until) {
    agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', $until);
    expect(Known::of($this->file)->pages)->toBe([])->and(CallPack::of($this->file))->not->toHaveKey('page');
})->with(['draft', 'sent', 'changes', 'no', 'back']);

it('gives nothing of a page to a file whose call was moved to another one, and nothing to that one, also when the call is deleted later', function (bool $toInbox, bool $isLive, Kind $kind) {
    packDeal($this->call, $this->website, 60_000, 'Five thousand is fine.', 5000);
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', kind: $kind);
    $isLive ? agreedLiveWindow($this->call) : null;
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $none = function () use ($other): void {
        foreach ([$this->file, $other] as $file) {
            $known = Known::of($file);
            expect([$known->deals, $known->pages, $known->asked, CallPack::of($file)['page'] ?? null])->toBe([[], [], [], null]);
        }
        expect(ProjectFacts::countsFor((int) $this->file->workspace_id, (int) $this->person->id)[$this->file->id]['agreed'])->toBe(0);
    };
    $saved = (int) $this->file->refresh()->facts_saved_ms;
    test()->travel(1)->minutes();
    $this->call->update(['client_id' => $toInbox ? null : $other->id]);
    $none();
    // A call that runs reads its pack again.
    expect((int) $this->file->refresh()->facts_saved_ms)->toBeGreaterThan($saved);

    $this->call->delete();
    $none();
    $this->call->forceDelete();
    $none();
    // The page itself stands as it was sent.
    expect(agreedDoor($this->file)->page($page)?->state()->isAgreed())->toBeTrue();
})->with(['to the Inbox' => true, 'to another person' => false])->with(['with a live window' => true, 'without one' => false])->with([Kind::Confirm, Kind::Agreement]);

it('counts a page again when its call comes back, and never for the one it was with meanwhile', function (bool $isLive) {
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    $isLive ? agreedLiveWindow($this->call) : null;
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $this->call->update(['client_id' => $other->id]);
    $this->call->update(['client_id' => null]);
    expect(Known::of($this->file)->pages)->toBe([]);
    $this->call->update(['client_id' => $this->file->id]);

    expect(CallPack::of($this->file)['page']['id'])->toBe($page)->and(agreedDoor($this->file)->callOfPage($page))->toBe($this->call->id)->and(Known::of($other)->pages)->toBe([]);

    // A page that was made without a call is of nobody's call, whatever is moved.
    $free = agreedYesPage($other, null, [agreedLine('live', packTopic($other, 'go-live', 'date', ['en' => 'Go live']), ['date' => '2027-01-18'], 'Go live')], '2026-12-03 10:00');
    $this->call->update(['client_id' => $other->id]);
    expect(array_column(Known::of($other)->pages, 'id'))->toBe([$free]);
})->with(['with a live window' => true, 'without one' => false]);

it('asks one question more for a recording that is filed and has no page, and locks nothing for it', function () {
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar']);
    $saved = [$this->file->refresh()->facts_saved_ms, $other->refresh()->facts_saved_ms];
    DB::enableQueryLog();
    $this->call->update(['client_id' => $other->id]);
    $asked = array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'client_agreements'));

    expect(count($asked))->toBeLessThanOrEqual(2)->and(array_filter($asked, static fn (string $query): bool => ! str_starts_with($query, 'select')))->toBe([])
        ->and([$this->file->refresh()->facts_saved_ms, $other->refresh()->facts_saved_ms])->toBe($saved);
});

it('makes a call that runs read its pack again after the last yes and after a wish for changes, and after no other press', function () {
    $saved = fn (): int => (int) $this->file->refresh()->facts_saved_ms;
    $page = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00', 'draft');
    $first = $saved();
    agreedDoor($this->file)->press($page, fn ($page, int $at) => $page->send($page->fingerprint(), $at));
    agreedDoor($this->file)->press($page, fn ($page, int $at) => $page->opened('them', $at));
    expect($saved())->toBe($first);

    test()->travel(5)->minutes();
    agreedAnswer($this->file, $page, 'yes');
    expect($saved())->toBe((int) now()->getTimestampMs())->and(CallPack::savedAt($this->file->refresh()))->toBeGreaterThan((int) now()->getTimestampMs());

    test()->travel(5)->minutes();
    $other = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-03 10:00', 'sent');
    agreedAnswer($this->file, $other, 'changes');
    expect($saved())->toBe((int) now()->getTimestampMs());
});

it('quotes no page that somebody changed in the database, and still the others', function () {
    $broken = agreedYesPage($this->file, $this->call, [agreedLine('price', $this->website, agreedMoney(5000))], '2026-12-02 10:00');
    $whole = agreedYesPage($this->file, null, [agreedLine('live', $this->live, ['date' => '2027-01-18'], 'Go live')], '2026-12-03 10:00');
    $row = ClientAgreement::acrossPeople()->findOrFail($broken);
    DB::table('client_agreement_events')->where('agreement_id', $broken)->where('what', 'yes')->update(['hash' => str_repeat('0', 64)]);

    expect(array_column(Known::of($this->file)->pages, 'id'))->toBe([$whole])->and($row->page_state)->toBe('agreed');
});

it('knows when a page was agreed on, also when its owner accepted what the other side asked for', function () {
    ['file' => $file, 'summary' => $summary, 'agreement' => $agreement] = agreedStory();
    $times = fn (): array => array_map(fn ($page): string => packTime('1970-01-01 03:00')->addSeconds($page->at())->setTimezone('Asia/Riyadh')->format('Y-m-d H:i'), array_column(Known::of($file)->pages, null, 'id'));
    // James asked for another day at 15:36, and Khalid accepted it at 15:40: from then on both said yes to it.
    expect($times())->toEqual([$summary => '2027-01-05 15:40', $agreement => '2027-01-05 16:22']);
    // The one that was sent last is the newest one: it is quoted.
    expect(CallPack::of($file)['page']['id'])->toBe($agreement);
});

it('forgets every topic of a call that is deleted for good, also one that a page names, and the page still stands with its words', function (string $until, bool $isOn) {
    // Both have their name only from the reading of this call.
    $app = packTopic($this->file, 'mobile-app', 'price', ['en' => 'Mobile app'], madeBy: 'ai');
    $who = packTopic($this->file, 'zerqan', 'person', ['en' => 'Zerqan'], madeBy: 'ai');
    packDeal($this->call, $app, 60_000, 'Two thousand for the app.', 2000);
    packSaid($this->call, $who, 70_000, 'My brother looks at it.');
    $page = agreedYesPage($this->file, $this->call, [agreedLine('p', $app, agreedMoney(2000), 'Mobile app'),
        agreedLine('t', $who, [], more: ['group' => 'tasks', 'who' => 'them', 'label' => [], 'text' => ['en' => 'Looks at the texts']])], '2026-12-02 10:00', $until);
    pageSwitch($isOn);
    $names = fn (): string => (string) json_encode(LikelyNames::all($this->file->fresh()));
    expect($names())->toContain('Zerqan');
    $this->call->delete();
    $this->call->forceDelete();

    expect(ClientTopic::query()->whereKey([$app->id, $who->id])->exists())->toBeFalse()->and($names())->not->toContain('Zerqan')
        ->and((string) json_encode(CallPack::of($this->file->fresh())))->not->toContain('Zerqan')->not->toContain('mobile-app')
        // The page is as it was sent, and gives no price.
        ->and(json_encode(agreedDoor($this->file)->page($page)?->body()['points']))->toContain('Mobile app')->toContain('Looks at the texts')
        ->and(Known::of($this->file)->deals)->toBe([])
        ->and(array_column(CallPack::of($this->file->fresh())['page']['lines'] ?? [], 'text'))->toBe($until === 'yes' && $isOn ? ['Mobile app: 2,000 SAR', 'James: Looks at the texts'] : [])
        // The words of an agreed page are its own: only they are still in the list of the engines.
        ->and(str_contains($names(), 'Mobile app'))->toBe($until === 'yes' && $isOn);
})->with(['draft', 'sent', 'no', 'yes'])->with(['pages on' => true, 'pages off' => false]);

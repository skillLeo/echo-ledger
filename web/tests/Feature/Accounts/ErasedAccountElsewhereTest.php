<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\SharingActions;
use App\Jobs\BuildAssistPrepJob;
use App\Mail\DeletionScheduledMail;
use App\Mail\PageAfterCallMail;
use App\Mail\StaffNoticeMail;
use App\Mail\StudentEmailMail;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\EmailCode;
use App\Models\Plan;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\ErasedPeople;
use App\Services\Accounts\Invitations;
use App\Services\ActivityFeed;
use App\Services\Assist\AssistBudgetAlerts;
use App\Services\AuditLog;
use App\Services\Deletions\Silence;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UnusualUsage;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Help\SupportMessages;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Sharing\Teammates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\MediaBytes;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What everybody else still has of somebody whose account is erased: their bells and Activity, the audit log, and the
| rows that name an address (an invitation, a link, a reset). The Privacy Policy keeps an event, and of a payment its
| reference and amount; never who it was. It is found by the row's own link to the person, or by the whole address where
| the row is made of one; never by a name in its words.
*/

uses(ApiClient::class);

require_once __DIR__.'/../Workspaces/Support/receipt_helpers.php';
require_once __DIR__.'/../CardPayments/Support/freemius_helpers.php';

const GONE = ['zainab', 'qureshi', '3211234567'];

beforeEach(function () {
    Mail::fake();
    Fx::fakeRecordingsDisk();
    Carbon::setTestNow(Carbon::parse('2027-01-10 09:00:00', 'UTC'));
    $this->owner = Fx::superAdmin(['name' => 'Sample Owner', 'email' => 'owner@example.test']);
    $this->person = Fx::user(['name' => 'Zainab Qureshi', 'email' => 'zainab@example.test']);
    Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->device = Fx::device($this->person, ['name' => "Zainab's phone", 'name_chosen' => true]);
    $this->token = Fx::token($this->device);
    $this->mate = Fx::user(['name' => 'Bilal Ahmed', 'email' => 'bilal@example.test']);
    // She asks for Pro, sends a receipt and says that it is paid.
    $this->paid = function (string $transaction = 'FT26313ABC7781'): UpgradeRequest {
        $id = $this->api($this->token)->postJson('/api/upgrade-requests', ['plan' => 'pro', 'message' => 'Zainab, 03211234567'])->assertCreated()->json('id');
        $this->api($this->token)->post("/api/upgrade-requests/{$id}/proofs", ['file' => receiptUpload(receiptPicture(), 'zainab.png')])->assertCreated();
        $this->api($this->token)->postJson("/api/upgrade-requests/{$id}/paid", ['payment_reference' => $transaction, 'payer_name' => 'Zainab Qureshi'])->assertOk();

        return UpgradeRequest::query()->findOrFail($id);
    };
});

afterEach(function () {
    Carbon::setTestNow();
    Fx::cleanupDisks();
});

/** Every column of every table with one of [$words] in it, in any case: "table.column". @return list<string> */
function goneStandsIn(string ...$words): array
{
    $found = [];
    foreach (Schema::getTableListing(onSqlite() ? null : DB::getDatabaseName(), schemaQualified: false) as $table) {
        foreach (DB::table($table)->get() as $row) {
            foreach ((array) $row as $column => $value) {
                if (is_string($value) && collect($words)->contains(fn (string $word): bool => mb_stripos($value, $word) !== false)) {
                    $found["{$table}.{$column}"] = true;
                }
            }
        }
    }
    ksort($found);

    return array_keys($found);
}

/** [$person] deletes the account, and the hourly run after the 7 days erases it. */
function goneErased(User $person): void
{
    app(AccountDeletion::class)->schedule($person->fresh());
    test()->travel(7)->days();
    test()->travel(1)->minutes();
    expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and(User::query()->find($person->id))->toBeNull();
}

/** What [$person]'s bell says, as they read it, sorted by its words. @return list<array{0: string, 1: string}> */
function goneBell(User $person): array
{
    return $person->notifications()->reorder()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (DatabaseNotification $n): array => array_values(array_intersect_key(ActivityFeed::payload($n), ['title' => 1, 'body' => 1])))->sort()->values()->all();
}

/** The rows of [$table] as they are, to the letter, by their key. @return array<string, array<string, mixed>> */
function goneRows(string $table, string $key = 'id'): array
{
    return DB::table($table)->orderBy($key)->get()->mapWithKeys(fn (object $row): array => [(string) $row->{$key} => (array) $row])->all();
}

/** A call of [$person], sent to [$to]. */
function goneSent(User $person, string $to, string $title = 'Call with Omar', ?string $note = null): CaptureSession
{
    $number = $person->name === 'Zainab Qureshi' ? '3211234567' : '3009876543';
    $call = Fx::session($person, null, ['title' => $title, 'status' => SessionStatus::Completed, 'caller_name' => $person->name, 'caller_number' => "+92{$number}", 'caller_source' => 'contacts']);
    Fx::readyRecording($call, MediaBytes::opus());
    Fx::transcript($call, "This is {$person->name}, 0{$number}.");
    app(Teammates::class)->send($person, $call, [$to], $note);

    return $call;
}

/** [$job], or a mail to [$to], as the queue itself writes it, encrypted when a mail of ours is: its row in `jobs`. */
function goneQueued(object $job, ?string $to = null): object
{
    Queue::connection('database')->push($job instanceof Mailable ? new SendQueuedMailable($job->to($to)) : $job);

    return DB::table('jobs')->orderByDesc('id')->first();
}

/** How many of each kind stand in [$table]. @return array<string, int> */
function goneKinds(string $table): array
{
    return array_count_values(array_map(fn (array $row): string => class_basename(json_decode($row['payload'], true)['displayName']), array_values(goneRows($table))));
}

/** That job when it has failed for good, with what went wrong. @return string its row in `failed_jobs` */
function goneFailed(object $job, string $error = 'The mail server is away.'): string
{
    DB::table('jobs')->where('id', $job->id)->delete();
    app('queue.failer')->log('database', 'default', $job->payload, new RuntimeException($error));

    return (string) DB::table('failed_jobs')->max('id');
}

/** What nobody may be told of: every notice the staff get about [$person] besides a payment's. */
function goneWatched(User $person): void
{
    app(SettingsRepository::class)->set('abuse.hours_per_day', 2);
    Fx::session($person, null, ['duration_ms' => 3 * 3600000]);
    app(UnusualUsage::class)->check($person->id);
    (new ReflectionMethod(AssistBudgetAlerts::class, 'tell'))->invoke(app(AssistBudgetAlerts::class), $person, false, 12.0, 15.0, now()->format('Y-m'));
}

it('leaves a teammate the recording they saved, and nothing of one that was only sent: the Privacy Policy says so', function () {
    goneSent($this->person, 'bilal@example.test', 'Saved');
    goneSent($this->person, 'bilal@example.test', 'Only sent');
    app(Teammates::class)->save($this->mate, $this->mate->current_workspace_id, SentItem::query()->where('title', 'Saved')->sole());
    expect(goneRows('sent_items'))->toHaveCount(2)->and(goneRows('capture_sessions'))->toHaveCount(3);

    goneErased($this->person);

    $theirs = (array) DB::table('capture_sessions')->sole();
    expect([$theirs['user_id'], $theirs['title']])->toBe([$this->mate->id, 'Saved'])->and(goneRows('sent_items'))->toBe([])
        ->and(DB::table('recordings')->pluck('capture_session_id')->all())->toBe([$theirs['id']])
        ->and(DB::table('transcripts')->distinct()->pluck('capture_session_id')->all())->toBe([$theirs['id']]);
});

it('leaves nobody with the name, the address or the phone number of an erased customer', function () {
    $request = ($this->paid)();
    goneSent($this->person, 'bilal@example.test', "Zainab's plan", 'My number is 03211234567');
    $this->api($this->token)->postJson('/api/v1/feedback', ['message' => 'Zainab here, 03211234567', 'kind' => 'problem'])->assertCreated();
    expect(goneStandsIn(...GONE))->toContain('notifications.data', 'users.email', 'upgrade_requests.payer_name', 'sent_items.note', 'capture_sessions.caller_number')
        ->and($this->mate->notifications()->count())->toBe(1);

    goneErased($this->person);

    expect(goneStandsIn(...GONE))->toBe([])
        ->and(DB::table('app_feedback')->count() + DB::table('upgrade_request_proofs')->count())->toBe(0)
        // What the Privacy Policy names: the payment's reference and amount, and the event.
        ->and(goneStandsIn($request->reference_code))->toBe(['audit_events.summary', 'notifications.data'])
        ->and(goneStandsIn('Rs 2,999'))->toBe(['notifications.data'])
        ->and($this->mate->notifications()->count())->toBe(0);
});

describe('the bell of others', function () {
    it('keeps what staff need of a payment, without whose it was', function () {
        $one = ($this->paid)()->reference_code;
        app(PaymentProofs::class)->cancel(UpgradeRequest::query()->sole(), $this->person);
        $this->travel(1)->minutes();
        $two = app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null)->reference_code;
        expect(goneBell($this->owner))->toContain(['New upgrade request: Pro', "Zainab Qureshi (zainab@example.test) · Rs 2,999 · {$two}."]);

        goneErased($this->person);

        expect(goneBell($this->owner))->toBe(collect([
            ['New upgrade request: Pro', "Somebody (account deleted) · Rs 2,999 · {$one}."],
            ['Receipt for Pro', "Somebody (account deleted) · Rs 2,999 · {$one}. Transaction ID FT26313ABC7781."],
            ['Refund may be due: Pro', "Somebody (account deleted) cancelled their request for Pro after saying they paid. Rs 2,999 · {$one}. Transaction ID FT26313ABC7781. "
                .'The payment was not confirmed yet. Look whether the money came; if yes, send it back.'],
            ['New upgrade request: Pro', "Somebody (account deleted) · Rs 2,999 · {$two}."],
        ])->sort()->values()->all());
        // No link is left either, and the apps show nobody beside it.
        expect(goneStandsIn('actor_id', "customers\\/{$this->person->id}"))->toBe([])
            ->and($this->owner->notifications()->get()->map(fn (DatabaseNotification $n): mixed => $n->getAttribute('actor_id'))->unique()->all())->toBe([null]);
    });

    it('keeps that a plan change they paid for is to be refunded', function () {
        Workspace::query()->whereKey($this->person->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => now()->addDays(10)]);
        $request = app(UpgradeRequests::class)->create($this->person->fresh(), (int) $this->person->current_workspace_id, 'pro', null);
        app(UpgradeRequests::class)->approve($request, $this->owner, 'pro', now()->addDays(40));
        app(UpgradeRequests::class)->cancelWaiting((int) $this->person->current_workspace_id, $this->person);
        expect(goneBell($this->owner))->toContain(['Refund due: Pro', "Zainab Qureshi (zainab@example.test) cancelled their move to Pro before it started. They paid Rs 2,999 ({$request->reference_code})."]);

        goneErased($this->person);

        expect(goneBell($this->owner))->toContain(['Refund due: Pro', "Somebody (account deleted) cancelled their move to Pro before it started. They paid Rs 2,999 ({$request->reference_code})."])
            ->and(goneStandsIn(...GONE))->toBe([]);
    });

    it('keeps what was said when the account was deleted, word for word', function () {
        ($this->paid)();
        app(AccountDeletion::class)->schedule($this->person->fresh());
        // As it is stored: escaped once (ActivityFeed::make()).
        $said = fn (): array => $this->owner->notifications()->get()->map(fn (DatabaseNotification $n): array => [$n->data['title'], $n->data['body']])
            ->filter(fn (array $item): bool => str_starts_with($item[0], 'Refund may be due'))->values()->all();
        $before = $said();
        expect($before)->toHaveCount(1)->and($before[0][1])->toStartWith('An account is being deleted, and a customer&#039;s request for Pro goes with it.')
            // The request, its receipt, and this.
            ->and($this->owner->notifications()->where('actor_id', $this->person->id)->count())->toBe(3);

        $this->travel(7)->days();
        $this->travel(1)->minutes();
        Artisan::call('echoledger:erase-accounts');

        expect($said())->toBe($before)->and($this->owner->notifications()->whereNotNull('actor_id')->count())->toBe(0)->and(goneStandsIn('"actor_id"'))->toBe([]);
    });

    it('keeps what staff need of a card payment, without whose it was', function () {
        fsxConfigure();
        fsxMapPlans();
        app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->person->id], 'off');
        $event = fn (string $type, ?array $license = [], array $payment = []): array => fsxEvent($type, 'zainab@example.test', $license,
            $payment === [] ? [] : ['objects' => ['user' => ['email' => 'zainab@example.test'], 'payment' => $payment]]);
        // No request went to card checkout for it.
        fsxPost($this, $event('license.created'))->assertOk();
        $request = fsxStartedRequest($this->person);
        // No plan of ours, then an end that cannot be read, then the plan, a refund nobody can judge, and a dispute.
        $request->forceFill(['card_plan_id' => '39999'])->save();
        fsxPost($this, $event('license.created', ['plan_id' => '39999']))->assertOk();
        $request->forceFill(['card_plan_id' => FSX_PRO])->save();
        fsxPost($this, $event('license.created', ['expiration' => 'soon']))->assertOk();
        fsxPost($this, $event('license.created'))->assertOk();
        fsxPost($this, $event('payment.refund', null, ['id' => '6200', 'license_id' => '5001', 'gross' => '-12.00']))->assertOk();
        $this->travel(1)->minutes();
        fsxPost($this, $event('payment.dispute.created', null, ['id' => '6100', 'license_id' => '5001']))->assertOk();
        $before = goneBell($this->owner);
        expect(array_column($before, 0))->toContain('Card payment with no request: Zainab Qureshi', 'Card payment for a plan that is not mapped: Zainab Qureshi',
            'Card payment needs a look: Zainab Qureshi', 'Card payment refunded: Zainab Qureshi', 'Card payment disputed: Zainab Qureshi');

        goneErased($this->person);

        $after = goneBell($this->owner);
        expect($after)->toHaveCount(count($before))->and(goneStandsIn(...GONE))->toBe([])
            ->and($after)->toContain(
                ['Card payment with no request', 'Somebody (account deleted) paid for Freemius plan 31001 (license 5001), but none of their requests went to card checkout for it. Nothing was changed.'],
                ['Card payment for a plan that is not mapped', 'Freemius plan 39999 (license 5001) is not mapped to any plan on Admin › Plans › Card payments. Nothing was changed for somebody (account deleted).'],
                ['Card payment needs a look', 'Somebody (account deleted) paid for Pro by card (license 5001), but its end date could not be read. Nothing was changed.'],
                ['Card payment refunded', 'Somebody (account deleted) (Freemius license 5001, payment 6200) was refunded. It could not be told whether the refund was full, so their plan is unchanged: end it on their page if it was.'],
                ['Card payment disputed', 'Somebody (account deleted) (Freemius license 5001, payment 6100) opened a dispute with their bank. Their card plan ended now.'],
            );
    });

    it('leaves out a transaction ID with an address in it, and leaves any other', function (string $transaction, string $left) {
        $code = ($this->paid)($transaction)->reference_code;
        app(PaymentProofs::class)->cancel(UpgradeRequest::query()->sole(), $this->person);

        goneErased($this->person);

        expect(goneBell($this->owner))->toContain(['Receipt for Pro', "Somebody (account deleted) · Rs 2,999 · {$code}.{$left}"],
            ['Refund may be due: Pro', "Somebody (account deleted) cancelled their request for Pro after saying they paid. Rs 2,999 · {$code}.{$left} The payment was not confirmed yet. Look whether the money came; if yes, send it back."])
            ->and(goneStandsIn(...GONE))->toBe([]);
    })->with(['an address' => ['zainab@example.test', ''], 'an address among words' => ['from zainab@example.test today', ''], 'none' => ['0321-9876543', ' Transaction ID 0321-9876543.']]);

    it('knows a customer without a name by the address, and lets an item go whose words it does not know', function () {
        $url = '/admin/customers/'.$this->person->id;
        app(UpgradeRequests::class)->tellStaff('Card payment needs a look: zainab@example.test', 'zainab@example.test paid for Pro by card (license 5001), but its end date could not be read. Nothing was changed.', $this->person, $url);

        // Words there may be one day, with the person anywhere in them: there is no telling where a name begins.
        app(UpgradeRequests::class)->tellStaff('Invoice not sent', 'The invoice of Zainab Qureshi (zainab@example.test) came back.', $this->person, $url);
        app(UpgradeRequests::class)->tellStaff('Invoice not sent to zainab@example.test', 'Look at the address.', $this->person, $url);
        app(ActivityFeed::class)->post($this->owner, ActivityFeed::SERVER_PROBLEM, 'A key was changed', 'By Zainab Qureshi.', null, 'heroicon-o-key', actor: $this->person);

        goneErased($this->person);

        expect(goneBell($this->owner))->toBe([['Card payment needs a look', 'Somebody (account deleted) paid for Pro by card (license 5001), but its end date could not be read. Nothing was changed.']]);
    });

    it('leaves an item that is about somebody else by the time it is reached', function () {
        $call = goneSent($this->person, 'bilal@example.test');
        $noor = Fx::user(['name' => 'Noor', 'email' => 'noor@example.test']);
        $changed = 0;
        DB::listen(function ($query) use ($call, $noor, &$changed): void {
            if ($changed === 0 && preg_match('/^select .*from .?notifications.? where .?actor_id/', $query->sql) === 1) {
                $changed++;
                app(ActivityFeed::class)->sharedWithYou($this->mate, 'Noor sent you Call with Omar', 'For you', $call->id, $noor);
            }
        });

        goneErased($this->person);

        expect($changed)->toBe(1)->and(goneBell($this->mate))->toBe([['Noor sent you Call with Omar', 'For you']]);
    });

    it('keeps whom an old item is about when it is read', function () {
        goneWatched($this->person);
        $item = $this->owner->notifications()->get()->sole(fn (DatabaseNotification $n): bool => $n->data['title'] === 'Unusual use');
        // As one from before, whose person the update found by the page it opens.
        $data = $item->data;
        unset($data['viewData']['actor_id']);
        DB::table('notifications')->where('id', $item->id)->update(['data' => json_encode($data)]);
        $this->owner->notifications()->findOrFail($item->id)->markAsRead();

        expect($this->owner->notifications()->findOrFail($item->id))->read_at->not->toBeNull()->getAttribute('actor_id')->toBe($this->person->id);
    });

    it('keeps that the mail server was changed, without who did it', function () {
        $this->person->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($this->person->fresh(), 'web');
        (new ReflectionMethod(Settings::class, 'tellSuperAdmins'))->invoke(new Settings, ['mail.from_address' => 'codes@saved.example'],
            ['values' => ['mail.from_address' => 'codes@new.example'], 'password' => null, 'forget' => false, 'changed' => true]);
        $line = ' changed the sender of every email (it was codes@saved.example; it is now codes@new.example)';
        expect(goneBell($this->owner)[0][1])->toStartWith('Zainab Qureshi (zainab@example.test)'.$line);
        auth()->logout();
        $this->person->forceFill(['is_super_admin' => false])->save();

        goneErased($this->person);

        expect(goneBell($this->owner))->toHaveCount(1)->and(goneBell($this->owner)[0])->sequence(
            fn ($title) => $title->toBe('The mail server was changed'), fn ($body) => $body->toStartWith('Somebody (account deleted)'.$line));
    });

    it('loses what has nothing to say without the person: unusual use, a budget, a recording they sent', function () {
        goneWatched($this->person);
        // A note in the words of an item that stays.
        goneSent($this->person, 'bilal@example.test', note: 'Zainab Qureshi (zainab@example.test) paid for it.');
        app(Teammates::class)->send($this->person, Fx::client($this->person, "Zainab's wedding"), ['bilal@example.test'], null);
        // To somebody they stopped sharing with: no row names that person any more.
        $other = Fx::user(['email' => 'carla@example.test']);
        goneSent($this->person, 'carla@example.test', 'Call with Noor');
        app(Teammates::class)->stopSharing(SentItem::query()->where('to_user_id', $other->id)->sole());
        expect(array_column(goneBell($this->owner), 0))->toBe(['Call Assistant at 80% of a monthly budget', 'Unusual use'])
            ->and(goneBell($this->mate))->toBe([['Zainab Qureshi sent you Call with Omar', 'Zainab Qureshi (zainab@example.test) paid for it.'], ["Zainab Qureshi sent you Zainab's wedding", 'Open it in Shared with me.']])
            ->and(goneBell($other))->toHaveCount(1);

        goneErased($this->person);

        expect(goneBell($this->owner))->toBe([])->and(goneBell($this->mate))->toBe([])->and(goneBell($other))->toBe([])
            ->and(goneStandsIn(...GONE))->toBe([]);
    });

    it('goes by the link, not by the name: after a new name and address it finds everything, and nobody of the same name loses a letter', function () {
        $this->person->forceFill(['name' => 'Ali', 'email' => 'ali@example.test'])->save();
        // The same short name, in an item of each kind, and in the words of somebody else's.
        $ali = Fx::user(['name' => 'Ali', 'email' => 'ali.raza@example.test']);
        $codes = [];
        foreach ([$this->person, $ali] as $one) {
            $codes[] = app(UpgradeRequests::class)->create($one->fresh(), (int) $one->current_workspace_id, 'pro', null)->reference_code;
            goneWatched($one);
            goneSent($one, 'bilal@example.test', 'Call with Ali');
        }
        goneSent($this->mate, 'ali.raza@example.test', 'Ali (ali@example.test) cancelled');
        $about = fn (User $one): array => array_filter(goneRows('notifications'), fn (array $row): bool => (int) (json_decode($row['data'], true)['viewData']['actor_id'] ?? 0) === $one->id);
        $theirs = array_intersect_key(goneRows('notifications'), $about($ali) + $about($this->mate));
        expect($theirs)->toHaveCount(5)->and($about($this->person))->toHaveCount(4);
        $this->person->forceFill(['name' => 'Zainab Qureshi', 'email' => 'zainab@example.test'])->save();

        goneErased($this->person);

        $left = goneRows('notifications');
        expect(array_intersect_key($left, $theirs))->toBe($theirs)->and($about($this->person))->toBe([])
            ->and(array_column(goneBell($this->owner), 1))->toContain("Somebody (account deleted) · Rs 2,999 · {$codes[0]}.", "Ali (ali.raza@example.test) · Rs 2,999 · {$codes[1]}.");
    });

    it('leaves the items of somebody who has the same address later', function () {
        app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);
        goneErased($this->person);
        $again = Fx::user(['name' => 'Zainab Qureshi', 'email' => 'zainab@example.test']);
        Workspace::query()->whereKey($again->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
        $request = app(UpgradeRequests::class)->create($again, (int) $again->current_workspace_id, 'pro', null);
        $rows = goneRows('notifications');
        expect(goneBell($this->owner))->toContain(['New upgrade request: Pro', "Zainab Qureshi (zainab@example.test) · Rs 2,999 · {$request->reference_code}."]);

        Artisan::call('echoledger:erase-accounts');
        Artisan::call('echoledger:forget-erased');

        expect(goneRows('notifications'))->toBe($rows);
    });

    it('is cleaned also while a restored backup is brought up to date, where no new item is saved', function () {
        app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);
        goneSent($this->person, 'bilal@example.test');
        expect($this->owner->unreadNotifications()->count())->toBe(1);

        Silence::during(fn () => app(AccountEraser::class)->erase($this->person->fresh()));

        expect(goneStandsIn(...GONE))->toBe([])->and(goneBell($this->owner)[0][1])->toStartWith('Somebody (account deleted) · Rs 2,999 · ');
    });
});

describe('the erasure', function () {
    it('goes on when an item cannot be changed, says so without its words, and the next hourly run changes it', function () {
        Exceptions::fake();
        app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);
        goneSent($this->person, 'bilal@example.test');
        $away = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$away): void {
            if ($away && preg_match('/^(update|delete from) .?notifications/', $query) === 1 && str_contains($query, 'actor_id')) {
                throw new RuntimeException('The table is away: Zainab Qureshi.');
            }
        });

        goneErased($this->person);
        expect(goneStandsIn(...GONE))->toBe(['notifications.data']);
        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'erased account') && ! str_contains($e->getMessage(), 'Zainab'));
        Exceptions::assertNotReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'Zainab'));

        $away = false;
        $this->travel(1)->hours();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and(goneStandsIn(...GONE))->toBe([]);
    });

    it('goes on to the next item when one cannot be changed', function () {
        Exceptions::fake();
        app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);
        goneSent($this->person, 'bilal@example.test');
        // The one that fails comes first.
        DB::table('notifications')->where('notifiable_id', $this->owner->id)->update(['id' => '00000000-0000-0000-0000-000000000000']);
        DB::connection()->beforeExecuting(fn (string $query) => preg_match('/^update .?notifications/', $query) === 1 ? throw new RuntimeException('Away.') : null);

        goneErased($this->person);

        expect($this->mate->notifications()->count())->toBe(0)->and(goneStandsIn(...GONE))->toBe(['notifications.data']);
    });

    it('does not read every item there is', function () {
        app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/\b(notifications|share_links|workspace_invitations)\b/', $query->sql) === 1 && preg_match('/^(select|update|delete)/', $query->sql) === 1) {
                $queries[$query->sql] = $query->bindings;
            }
        });
        goneErased($this->person);

        $whole = [];
        foreach ($queries as $sql => $bindings) {
            foreach (DB::select('explain query plan '.$sql, $bindings) as $step) {
                if (preg_match('/^SCAN (notifications|share_links|workspace_invitations)\b/', $step->detail) === 1) {
                    $whole[] = $sql;
                }
            }
        }
        expect($queries)->not->toBe([])->and($whole)->toBe([]);
    })->skip(fn (): bool => ! onSqlite(), 'Reads the plan as SQLite writes it.');
});

describe('a row with the address', function () {
    it('goes, and the same row of somebody else stays', function (string $table, string $key, Closure $make) {
        // The same name, and an address that ends like hers.
        $other = Fx::user(['name' => 'Zainab Qureshi', 'email' => 'not-zainab@example.test']);
        $make($this, $other);
        $theirs = goneRows($table, $key);
        $make($this, $this->person);
        expect(count(goneRows($table, $key)))->toBeGreaterThan(count($theirs));

        goneErased($this->person);

        expect(goneRows($table, $key))->toBe($theirs)->not->toBe([]);
    })->with([
        'an invitation that was accepted' => ['workspace_invitations', 'id', fn (object $test, User $person) => WorkspaceInvitation::query()->create([
            'workspace_id' => $test->mate->current_workspace_id, 'email' => $person->email, 'role' => WorkspaceRole::Member, 'token_hash' => hash('sha256', $person->email),
            'invited_by' => $test->mate->id, 'expires_at' => now()->addDays(7), 'accepted_at' => now()])],
        'a password reset' => ['password_reset_tokens', 'email', fn (object $test, User $person) => Password::broker()->createToken($person)],
        'a code' => ['email_codes', 'id', fn (object $test, User $person) => EmailCode::query()->create(['email' => $person->email, 'purpose' => 'sign_in', 'code_hash' => 'x', 'expires_at' => now()->addDays(30)])
            ->forceFill(['created_at' => now()->addDays(7)])->save()],
        'an old device put together with a newer one' => ['device_merges', 'id', fn (object $test, User $person) => DB::table('device_merges')->insert(['kept_id' => (string) Str::ulid(),
            'device' => json_encode(['id' => 'x', 'user_id' => $person->id, 'name' => "Phone #{$person->id}#", 'last_ip' => '203.0.113.7']), 'moved' => '{}'])],
    ]);

    it('is taken off a link that names it, and the link opens for nobody in its place', function () {
        $call = Fx::session($this->mate, null, ['title' => 'Call with Noor', 'status' => SessionStatus::Completed]);
        $make = fn (array $people): array => app(ShareLinks::class)->make($call, ['audience' => 'people', 'people' => $people, 'include_audio' => false, 'allow_download' => false, 'expires_at' => null], 'Bilal Ahmed');
        ['link' => $both] = $make(['zainab@example.test', 'carla@example.test', 'not-zainab@example.test']);
        ['link' => $alone, 'url' => $url] = $make(['zainab@example.test']);
        ['link' => $others] = $make(['zainab.q@example.test', 'not-zainab@example.test']);
        $untouched = goneRows('share_links')[$others->id];

        goneErased($this->person);

        expect(ShareLink::query()->withoutGlobalScopes()->findOrFail($both->id)->people)->toBe(['carla@example.test', 'not-zainab@example.test'])
            ->and(ShareLink::query()->withoutGlobalScopes()->findOrFail($alone->id)->only(['people', 'audience', 'revoked_at']))->toBe(['people' => [], 'audience' => 'people', 'revoked_at' => null])
            ->and(goneRows('share_links')[$others->id])->toBe($untouched);
        // The list of links has a word for it.
        expect(SharingActions::audienceLabel(ShareLink::query()->withoutGlobalScopes()->findOrFail($alone->id)))->toBe('Only the people chosen')
            ->and(SharingActions::audienceLabel(ShareLink::query()->withoutGlobalScopes()->findOrFail($both->id)))->toBe('carla@example.test, not-zainab@example.test');
        // Somebody signs up with that address later.
        $again = Fx::user(['email' => 'zainab@example.test']);
        $this->actingAs($again, 'web')->get(parse_url($url, PHP_URL_PATH))->assertForbidden();
    });

    it('is known too when it was the address before the last change, unless somebody else has it now', function (bool $taken) {
        // As EmailChange leaves it: the account knows the address it had.
        $this->person->forceFill(['email' => 'zq@example.test', 'email_restore_address' => 'zainab@example.test', 'email_restore_until' => now()->subDay()])->save();
        $taken && Fx::user(['name' => 'Carla', 'email' => 'zainab@example.test']);
        $call = Fx::session($this->mate, null, ['title' => 'Call with Noor', 'status' => SessionStatus::Completed]);
        ['link' => $link] = app(ShareLinks::class)->make($call, ['audience' => 'people', 'people' => ['zainab@example.test', 'zq@example.test', 'carla@example.test'],
            'include_audio' => false, 'allow_download' => false, 'expires_at' => null], 'Bilal Ahmed');
        WorkspaceInvitation::query()->create(['workspace_id' => $this->mate->current_workspace_id, 'email' => 'zainab@example.test', 'role' => WorkspaceRole::Member,
            'token_hash' => 'x', 'expires_at' => now(), 'accepted_at' => now()]);
        $entry = AuditEvent::query()->create(['user_id' => $this->mate->id, 'actor' => 'web', 'event' => 'member_removed', 'summary' => 'Removed zainab@example.test from Team', 'meta' => ['email' => 'zainab@example.test']]);

        goneErased($this->person);

        expect(ShareLink::query()->withoutGlobalScopes()->findOrFail($link->id)->people)->toBe($taken ? ['zainab@example.test', 'carla@example.test'] : ['carla@example.test'])
            ->and(WorkspaceInvitation::query()->count())->toBe($taken ? 1 : 0)
            ->and($entry->fresh()->summary)->toBe($taken ? 'Removed zainab@example.test from Team' : AuditLog::label('member_removed'))
            ->and(goneStandsIn('zq@example.test'))->toBe([])->and($taken || goneStandsIn('zainab@example.test') === [])->toBeTrue();
    })->with(['nobody has it' => false, 'somebody else has it' => true]);

    it('from before two changes goes from an accepted invitation with the next hourly run, and an open one stays', function () {
        $invite = fn (string $email, bool $accepted) => WorkspaceInvitation::query()->create(['workspace_id' => $this->mate->current_workspace_id, 'email' => $email, 'role' => WorkspaceRole::Member,
            'token_hash' => hash('sha256', $email), 'invited_by' => $this->mate->id, 'expires_at' => now()->addDays(30), 'accepted_at' => $accepted ? now() : null]);
        // She joined with the first address and changed it twice since: the account knows the last two.
        $invite('zainab@example.test', true);
        $this->person->forceFill(['email' => 'third@example.test', 'email_restore_address' => 'second@example.test', 'email_restore_until' => now()->subDay()])->save();
        $invite('bilal@example.test', true);
        $invite('nobody.yet@example.test', false);

        goneErased($this->person);

        expect(WorkspaceInvitation::query()->orderBy('id')->pluck('email')->all())->toBe(['bilal@example.test', 'nobody.yet@example.test'])->and(goneStandsIn(...GONE))->toBe([]);
    });

    it('goes from accepted invitations in steps, also in an hour in which no account is erased', function () {
        $row = fn (int $i, ?string $accepted): array => ['workspace_id' => $this->mate->current_workspace_id, 'email' => "gone{$i}@example.test", 'role' => 'member', 'token_hash' => "t{$i}",
            'expires_at' => now()->addDays(30), 'accepted_at' => $accepted, 'created_at' => now(), 'updated_at' => now()];
        foreach (array_chunk(range(1, 1001), 200) as $some) {
            DB::table('workspace_invitations')->insert(array_map(fn (int $i): array => $row($i, now()->toDateTimeString()), $some));
        }
        DB::table('workspace_invitations')->insert($row(1002, null));
        $deletes = [];
        DB::listen(function ($query) use (&$deletes): void {
            if (preg_match('/^delete from .?workspace_invitations/', $query->sql) === 1) {
                $deletes[] = substr_count($query->sql, '?') + preg_match_all('/(?<=[ (,])\d+(?=[,)])/', $query->sql);
            }
        });

        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);

        expect($deletes)->toBe([500, 500, 1])->and(WorkspaceInvitation::query()->pluck('email')->all())->toBe(['gone1002@example.test']);
    });

    it('stays when it only looks the same to the database', function () {
        // MariaDB takes these letters for each other.
        EmailCode::query()->create(['email' => 'zaínab@example.test', 'purpose' => 'sign_in', 'code_hash' => 'x', 'expires_at' => now()->addDays(30)]);

        goneErased($this->person);

        expect(EmailCode::query()->pluck('email')->all())->toBe(['zaínab@example.test']);
    });
});

describe('a job in the queue\'s tables', function () {
    beforeEach(function () {
        // Encrypted by the queue as every mail of ours is (AccountMail), or in clear as a job is.
        $this->notice = fn (string $words = 'Hello', ?User $about = null): Mailable => new StaffNoticeMail('A notice', $words, 'https://echoledger.test/admin', 'Open', $about?->id);
        $this->work = fn (User $of, string $words): BuildAssistPrepJob => new BuildAssistPrepJob('a-prep', 'correct', $words, 'a-build', $of->id);
        $this->goodbye = fn (): Mailable => new DeletionScheduledMail('Jan 17, 2027', 'https://echoledger.test/app/login');
    });

    it('that failed goes when it is hers, and every other one stays to the letter, whatever it says of her', function () {
        $about = 'Zainab Qureshi (zainab@example.test) cancelled their request.';
        // To her, to the staff about her, and what works for her, with her own words in clear.
        goneFailed(goneQueued(($this->notice)(), 'zainab@example.test'));
        goneFailed(goneQueued(($this->notice)($about, $this->person), 'owner@example.test'));
        goneFailed(goneQueued(($this->work)($this->person, 'No, it is with my sister.')));
        $stay = [
            goneFailed(goneQueued(($this->notice)($about, $this->mate), 'owner@example.test')),
            goneFailed(goneQueued(($this->notice)("Write to:\nzainab@example.test"), 'owner@example.test')),
            goneFailed(goneQueued(($this->work)($this->mate, 'Write to zainab@example.test.'))),
            goneFailed(goneQueued(($this->notice)(), 'not-zainab@example.test')),
            goneFailed(goneQueued(($this->notice)(), 'zainab@example.test.pk')),
            // One nobody has said anything about: whose it is, is not known.
            goneFailed(goneQueued((new Mailable)->html($about), 'zainab@example.test')),
        ];
        $rows = goneRows('failed_jobs');
        expect($rows)->toHaveCount(9);

        goneErased($this->person);

        expect(goneRows('failed_jobs'))->toBe(array_intersect_key($rows, array_flip($stay)));
    });

    it('that somebody else sent stays, whatever it says of her: their message to support, their note to a third one, their page to her as a customer', function (bool $failed) {
        config(['queue.default' => 'database']);
        Mail::swap(Mail::getFacadeRoot()->manager);
        Fx::user(['name' => 'Carla', 'email' => 'carla@example.test']);
        app(SupportMessages::class)->send($this->mate, 'Shared call of zainab@example.test', 'My colleague zainab@example.test sent me a call and I cannot open it.', false);
        goneSent($this->mate, 'carla@example.test', 'Call with Noor', 'Please send it on to zainab@example.test');
        goneQueued(new PageAfterCallMail('en', 'Bilal', 'bilal@example.test', 'Here is what we agreed', 'https://echoledger.test/a/x', 'a-link', now()->getTimestamp()), 'zainab@example.test');
        $failed && DB::table('jobs')->get()->each(fn (object $job) => goneFailed($job));
        $rows = goneRows($table = $failed ? 'failed_jobs' : 'jobs');
        expect(goneKinds($table))->toBe(['SupportMessageMail' => 1, 'ShareReceivedMail' => 1, 'PageAfterCallMail' => 1]);

        goneErased($this->person);

        expect(array_intersect_key(goneRows($table), $rows))->toBe($rows);
    })->with(['while it waits' => false, 'when it has failed' => true]);

    it('that she sent goes: her message to support, an invitation, a recording, a page to her customer, and what others sent to her', function (bool $failed) {
        config(['queue.default' => 'database']);
        Mail::swap(Mail::getFacadeRoot()->manager);
        Workspace::query()->whereKey([$this->person->current_workspace_id, $this->mate->current_workspace_id])->update(['plan_id' => Plan::personal()->id]);
        $hers = Workspace::query()->findOrFail($this->person->current_workspace_id);
        app(SupportMessages::class)->send($this->person, 'A question', 'Hello', false);
        app(Invitations::class)->invite($hers, $this->person, 'new@example.test', WorkspaceRole::Member);
        app(Invitations::class)->tellAdded($hers, $this->person, $this->mate);
        goneSent($this->person, 'bilal@example.test');
        goneQueued(new PageAfterCallMail('en', 'Zainab', 'zainab@example.test', 'Here is what we agreed', 'https://echoledger.test/a/x', 'a-link', now()->getTimestamp()), 'customer@example.test');
        goneSent($this->mate, 'zainab@example.test', 'Call with Noor');
        app(Invitations::class)->invite(Workspace::query()->findOrFail($this->mate->current_workspace_id), $this->mate, 'zainab@example.test', WorkspaceRole::Member);
        $failed && DB::table('jobs')->get()->each(fn (object $job) => goneFailed($job));
        expect(goneKinds($failed ? 'failed_jobs' : 'jobs'))->toBe(['SupportMessageMail' => 1, 'InvitationMail' => 3, 'ShareReceivedMail' => 2, 'PageAfterCallMail' => 1]);

        goneErased($this->person);

        expect(goneKinds('failed_jobs'))->toBe([])->and(array_keys(goneKinds('jobs')))->toBe(['DeletionScheduledMail']);
    })->with(['while it waits' => false, 'when it has failed' => true]);

    it('about a new address she asked for, or a payment she cancelled, goes too', function () {
        config(['queue.default' => 'database']);
        Mail::swap(Mail::getFacadeRoot()->manager);
        app(EmailChange::class)->request($this->person, 'zq.new@example.test');
        ($this->paid)();
        app(PaymentProofs::class)->cancel(UpgradeRequest::query()->sole(), $this->person);
        expect(goneKinds('jobs'))->toBe(['NoticeOfEmailChangeRequest' => 1, 'EmailCodeMail' => 1, 'UpgradeRequestAlertMail' => 2, 'StaffNoticeMail' => 1])
            ->and(goneStandsIn('zq.new'))->toContain('jobs.payload');

        goneErased($this->person);

        expect(goneKinds('jobs'))->toBe(['DeletionScheduledMail' => 1])->and(goneStandsIn('zq.new'))->toBe([]);
    });

    it('that failed goes also with the address before the last change, and with the one for the student offer', function () {
        $this->person->forceFill(['email' => 'zq@example.test', 'email_restore_address' => 'zainab@example.test', 'email_restore_until' => now()->subDay(), 'student_pending_email' => 'zq21@uni.example'])->save();
        $student = fn (): Mailable => new StudentEmailMail('https://echoledger.test/x', 48, 50, 'Pro');
        goneFailed(goneQueued(($this->notice)(), 'zainab@example.test'));
        goneFailed(goneQueued(($this->notice)(), 'zq@example.test'));
        goneFailed(goneQueued($student(), 'zq21@uni.example'));
        $stay = [
            goneFailed(goneQueued($student(), 'other@uni.example')),
            // That one she only typed: any other mail to it may be somebody else's, with its error.
            goneFailed(goneQueued(($this->notice)(), 'zq21@uni.example'), 'No such user: zq21@uni.example.'),
        ];

        goneErased($this->person);

        expect(array_keys(goneRows('failed_jobs')))->toBe(array_map(intval(...), $stay))
            ->and(goneRows('failed_jobs')[$stay[1]]['exception'])->toContain('No such user: zq21@uni.example.');
    });

    it('that failed stays when it cannot be opened, and the next one is looked at all the same', function () {
        $job = goneQueued(($this->notice)(), 'zainab@example.test');
        $payload = json_decode($job->payload, true);
        $payload['data']['command'] = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encrypt(serialize(new SendQueuedMailable(($this->notice)()->to('zainab@example.test'))));
        $job->payload = json_encode($payload);
        $one = goneFailed($job);
        $other = goneFailed((object) ['id' => 0, 'payload' => json_encode(['uuid' => 'x', 'displayName' => 'Odd', 'data' => 'nothing'])]);
        $rows = goneRows('failed_jobs');
        goneFailed(goneQueued(($this->notice)(), 'zainab@example.test'));

        goneErased($this->person);

        expect(goneRows('failed_jobs'))->toBe($rows)->and(array_keys($rows))->toBe([(int) $one, (int) $other]);
    });

    it('that failed is somebody else\'s work when only its error names the address: it stays, and the address alone goes', function () {
        $others = ' not-zainab@example.test and zainab@example.test.pk were reached.';
        goneFailed(goneQueued(($this->notice)('For Bilal'), 'bilal@example.test'), 'Could not send recording 77 of Omar to <zainab@example.test>, ZAINAB@example.test or zainab@example.test.'.$others);
        goneFailed(goneQueued(($this->work)($this->mate, 'For Bilal')), 'Nobody has'.$others);
        $before = array_values(goneRows('failed_jobs'));
        expect($before[0]['exception'])->toContain('recording 77 of Omar to <zainab@example.test>, ZAINAB@example.test or zainab@example.test. not-zainab');

        goneErased($this->person);

        $after = array_values(goneRows('failed_jobs'));
        expect($after)->toHaveCount(2)
            ->and($after[0])->toBe([...$before[0], 'exception' => str_replace('to <zainab@example.test>, ZAINAB@example.test or zainab@example.test. not', 'to <…>, … or …. not', $before[0]['exception'])])
            ->and($after[1])->toBe($before[1]);
    });

    it('is read in steps, never all at once, and every hour only what failed in the last days', function () {
        $job = goneQueued(($this->notice)(), 'bilal@example.test');
        foreach (range(1, 210) as $i) {
            DB::table('failed_jobs')->insert(['uuid' => "u{$i}", 'connection' => 'database', 'queue' => 'default', 'payload' => $job->payload, 'exception' => 'Away', 'failed_at' => now()]);
        }
        $reads = [];
        DB::listen(function ($query) use (&$reads): void {
            if (preg_match('/^select .*payload.* from .?failed_jobs/', $query->sql) === 1) {
                $reads[] = preg_match('/ order by .?id.? (asc|desc) limit (\d+)$/', $query->sql, $of) === 1 ? "{$of[2]} {$of[1]}" : $query->sql;
            }
        });

        app(ErasedPeople::class)->forget($this->person);
        expect($reads)->toBe(['100 asc', '100 asc', '100 asc'])->and(DB::table('failed_jobs')->count())->toBe(210);

        // Seven days later: the newest are read, and not one step more.
        $reads = [];
        $this->travel(7)->days();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and($reads)->toBe(['100 desc'])->and(DB::table('failed_jobs')->count())->toBe(210);
    });

    it('that waits goes too, but for the mail that says when the account is erased, and the staff still hear of a payment', function () {
        config(['queue.default' => 'database']);
        // The real mails, into the real table.
        Mail::swap(Mail::getFacadeRoot()->manager);
        ($this->paid)();
        $mates = (string) goneQueued(($this->notice)('For Bilal'), 'bilal@example.test')->id;
        app(AccountDeletion::class)->schedule($this->person->fresh());
        // Her request and its receipt are about her; the notice that her account goes names nobody.
        expect(goneKinds('jobs'))->toBe(['UpgradeRequestAlertMail' => 2, 'StaffNoticeMail' => 2, 'DeletionScheduledMail' => 1]);

        $this->travel(7)->days();
        $this->travel(1)->minutes();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);

        expect(goneKinds('jobs'))->toBe(['StaffNoticeMail' => 2, 'DeletionScheduledMail' => 1])->and(goneRows('jobs'))->toHaveKey($mates);
    });

    it('that fails between the two looks is not missed', function () {
        config(['queue.default' => 'database']);
        $job = goneQueued(($this->notice)(), 'zainab@example.test');
        $failed = 0;
        // Its worker gives it up right after the first of the two tables was read.
        DB::listen(function ($query) use ($job, &$failed): void {
            if ($failed === 0 && preg_match('/^select .*payload.* from .?(failed_)?jobs/', $query->sql) === 1) {
                $failed++;
                goneFailed($job);
            }
        });

        goneErased($this->person);

        expect($failed)->toBe(1)->and(goneRows('jobs'))->toBe([])->and(goneRows('failed_jobs'))->toBe([]);
    });

    it('that was running at the erasure and fails later goes with the next hourly run, by its id alone', function () {
        config(['queue.default' => 'database']);
        $uuid = fn (object $job): string => json_decode($job->payload, true)['uuid'];
        $running = goneQueued(($this->notice)('Zainab Qureshi (zainab@example.test) cancelled their request.', $this->person), 'owner@example.test');
        $goodbye = goneQueued(($this->goodbye)(), 'zainab@example.test');
        $other = goneQueued(($this->notice)(), 'bilal@example.test');
        // Of two erasures before this one: the days of the first are over by then.
        $ends = fn (int $days): int => now()->addDays($days)->getTimestamp();
        Cache::put('erased-accounts:jobs-that-waited', ['of-the-first' => $ends(7), 'of-the-second' => $ends(8)], now()->addDays(8));

        goneErased($this->person);

        // Ids, and until when: nothing of anybody.
        $kept = Cache::get('erased-accounts:jobs-that-waited');
        expect(array_keys($kept))->toEqualCanonicalizing(['of-the-second', $uuid($running), $uuid($goodbye)])
            ->and(array_unique(array_map(get_debug_type(...), array_values($kept))))->toBe(['int']);
        goneFailed($running);
        $stays = goneFailed($other);
        $this->travel(1)->hours();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and(array_keys(goneRows('failed_jobs')))->toBe([(int) $stays]);

        $this->travel(3)->days();
        expect(Cache::get('erased-accounts:jobs-that-waited'))->toBeNull();
    });

    it('that somebody starts again between the two looks is found too', function () {
        config(['queue.default' => 'database']);
        goneFailed($job = goneQueued(($this->notice)(), 'zainab@example.test'));
        $again = 0;
        // `queue:retry`, by hand, right before the failed ones are read.
        DB::connection()->beforeExecuting(function (string $query) use (&$again): void {
            if ($again === 0 && preg_match('/^select .*payload.* from .?failed_jobs/', $query) === 1) {
                $again++;
                expect(Artisan::call('queue:retry', ['id' => ['all']]))->toBe(0);
            }
        });

        goneErased($this->person);

        expect($again)->toBe(1)->and(goneRows('jobs'))->toBe([])->and(goneRows('failed_jobs'))->toBe([])
            ->and(Cache::get('erased-accounts:jobs-that-waited'))->toHaveKey(json_decode($job->payload, true)['uuid']);
    });

    it('whose error names two people loses both when both are erased at once', function () {
        $row = goneFailed(goneQueued(($this->notice)(), 'omar@example.test'), 'No answer for zainab@example.test, bilal@example.test and omar@example.test.');
        $both = 0;
        // The other erasure is done between this one's look at the error and its change of it.
        DB::connection()->beforeExecuting(function (string $query) use (&$both): void {
            if ($both === 0 && preg_match('/^update .?failed_jobs/', $query) === 1) {
                $both++;
                app(ErasedPeople::class)->forget($this->mate);
            }
        });

        app(ErasedPeople::class)->forget($this->person);

        expect($both)->toBe(1)->and(goneRows('failed_jobs')[$row]['exception'])->toContain('No answer for …, … and omar@example.test.');
    });

    it('that its worker has in hand while the account goes, and gives up only later, goes with the next hourly run', function () {
        config(['queue.default' => 'database']);
        goneQueued(($this->notice)(), 'zainab@example.test');
        $tries = 0;
        Event::listen(JobProcessing::class, function () use (&$tries): void {
            ++$tries === 1 && goneErased($this->person);
            throw new RuntimeException('The mail server is away.');
        });
        $work = fn () => Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--memory' => 4096]);

        // The worker puts it back, though its row was gone, and tries it twice more.
        $work();
        expect($tries)->toBe(1)->and(goneRows('jobs'))->toHaveCount(1);
        $work();
        $work();
        expect($tries)->toBe(3)->and(goneRows('jobs'))->toBe([])->and(goneRows('failed_jobs'))->toHaveCount(1);

        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and(goneRows('failed_jobs'))->toBe([]);
    });

    it('that fails after an update cleared the cache goes all the same, and its id not one day later', function (string $store) {
        config(['queue.default' => 'database', 'cache.default' => $store]);
        $running = goneQueued(($this->notice)(), 'zainab@example.test');
        goneErased($this->person);
        $kept = Cache::get('erased-accounts:jobs-that-waited');
        Cache::put('something-else', 'gone after the clear');

        $this->travel(2)->days();
        $this->artisan('cache:clear')->assertSuccessful();

        expect($kept)->toHaveCount(1)->and(Cache::get('erased-accounts:jobs-that-waited'))->toBe($kept)->and(Cache::get('something-else'))->toBeNull();
        goneFailed($running);
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and(goneRows('failed_jobs'))->toBe([]);
        $this->travel(1)->days();
        expect(Cache::get('erased-accounts:jobs-that-waited'))->toBeNull();
    })->with(['the database cache (production)' => 'database', 'the array cache' => 'array']);

    it('never holds up an update that clears the cache', function () {
        Exceptions::fake();
        Sleep::fake(syncWithCarbon: true);
        Cache::put('erased-accounts:jobs-that-waited', ['of-somebody' => now()->addDay()->getTimestamp()], now()->addDay());
        // Another process writes them at that moment, and does not come to an end.
        Cache::lock('erased-accounts:jobs-that-waited:lock', 60)->get();

        $this->artisan('cache:clear')->assertSuccessful();

        Exceptions::assertReported(RuntimeException::class);
    });

    it('that waits is left alone where the queue is kept somewhere else', function () {
        config(['queue.default' => 'sync']);
        goneQueued(($this->notice)(), 'zainab@example.test');
        $rows = goneRows('jobs');

        goneErased($this->person);

        expect(goneRows('jobs'))->toBe($rows)->toHaveCount(1);
    });

    it('never holds up the erasure', function () {
        Exceptions::fake();
        config(['queue.default' => 'database']);
        goneQueued(($this->notice)(), 'zainab@example.test');
        goneFailed(goneQueued(($this->notice)(), 'zainab@example.test'));
        DB::connection()->beforeExecuting(fn (string $query) => preg_match('/^(select|update|delete).* .?(failed_)?jobs/', $query) === 1 ? throw new RuntimeException('Away: zainab@example.test.') : null);

        goneErased($this->person);

        Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'erased account') && ! str_contains($e->getMessage(), 'zainab'));
        Exceptions::assertNotReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'zainab'));
    });

    it('goes with the hourly run only when it is the mail about a deletion that failed after its person was erased', function (string $run) {
        // What lies there for longer than the last days stays, whosever it was.
        $old = goneFailed(goneQueued(($this->goodbye)(), 'gone.long.ago@example.test'));
        DB::table('failed_jobs')->update(['failed_at' => now()->subDays(4)]);
        // Nobody has this address any more; Bilal may still keep his account, and the mail can be sent again.
        $gone = goneFailed(goneQueued(($this->goodbye)(), 'zainab@example.test'));
        $stay = [
            $old,
            goneFailed(goneQueued(($this->goodbye)(), 'bilal@example.test')),
            goneFailed(goneQueued(($this->notice)(), 'zainab@example.test')),
            goneFailed(goneQueued(($this->notice)(), 'bilal@example.test')),
        ];
        // Another mail that only has the same word in its name, and one that cannot be opened.
        foreach ([['StaffNoticeMail', 'BeforeDeletionScheduledMail', $this->notice], ['"command":"', '"command":"x', $this->goodbye]] as [$was, $is, $mail]) {
            $job = goneQueued($mail(), 'zainab@example.test');
            $job->payload = str_replace($was, $is, $job->payload);
            $stay[] = goneFailed($job);
        }
        $rows = goneRows('failed_jobs');
        User::query()->whereKey($this->person->id)->delete();

        expect(Artisan::call($run))->toBe(0);

        expect(goneRows('failed_jobs'))->toBe(array_intersect_key($rows, array_flip($stay)))->and(array_key_exists($gone, $rows))->toBeTrue();
    })->with(['every hour' => 'echoledger:erase-accounts', 'by hand' => 'echoledger:forget-erased']);

    it('is never deleted by the clock', function () {
        $runs = array_map(fn ($event): string => (string) $event->command, app(Schedule::class)->events());
        expect(preg_grep('/queue:(prune-failed|flush|forget|clear)/', $runs))->toBe([])->and(preg_grep('/echoledger:erase-accounts/', $runs))->toHaveCount(1);
    });
});

describe('the audit log', function () {
    it('names no device of theirs that an admin signed out', function () {
        $mates = Fx::device($this->mate, ['name' => 'Bilal phone', 'name_chosen' => true]);
        foreach ([$this->device, $mates] as $device) {
            $device->signOut('admin', $this->owner->id);
        }
        expect(AuditEvent::query()->where('event', 'device_signed_out')->orderBy('id')->pluck('summary')->all())->toBe(["Device revoked by an admin: Zainab's phone", 'Device revoked by an admin: Bilal phone']);

        goneErased($this->person);

        $entries = AuditEvent::query()->where('event', 'device_signed_out')->where('user_id', $this->owner->id)->orderBy('id')->get();
        expect($entries->map(fn (AuditEvent $e): array => [$e->summary, $e->subject_id])->all())->toBe([[AuditLog::label('device_signed_out'), null], ['Device revoked by an admin: Bilal phone', $mates->id]])
            ->and(goneStandsIn(...GONE))->toBe([]);
    });

    it('never cuts an address in two, so that all of it is found later', function () {
        $many = collect(range(1, 9))->map(fn (int $i): string => "a.colleague.with.a.long.address.{$i}@example.test")->push('zainab@example.test');
        $many->each(fn (string $email) => User::query()->where('email', $email)->exists() || Fx::user(['email' => $email]));
        $call = Fx::session($this->mate, null, ['title' => str_repeat('A long title ', 15), 'status' => SessionStatus::Completed]);
        foreach ([$many->all(), $many->reverse()->values()->all(), ['zainab@example.test']] as $to) {
            app(Teammates::class)->send($this->mate, $call, $to, null);
        }
        $summaries = AuditEvent::query()->where('event', 'sent_to_teammate')->orderBy('id')->pluck('summary');
        foreach ($summaries as $summary) {
            preg_match_all('/\S*@\S*/', $summary, $named);
            expect(array_diff(array_map(fn (string $email): string => rtrim($email, ','), $named[0]), $many->all()))->toBe([])->and(mb_strlen($summary))->toBeLessThanOrEqual(255);
        }
        expect($summaries[0])->toMatch('/@example\.test and \d+ more$/')->and($summaries[2])->toEndWith(' to zainab@example.test');

        goneErased($this->person);
        expect(goneStandsIn('zainab'))->toBe([]);
    });
});

describe('accounts erased before', function () {
    /** Items as they were written until now, about [$person] and about others; then the account goes as it went until now. */
    function goneBefore(object $test): void
    {
        foreach ([$test->person, Fx::user(['name' => 'Ali', 'email' => 'ali@example.test'])] as $one) {
            app(UpgradeRequests::class)->create($one->fresh(), (int) $one->current_workspace_id, 'pro', null);
            goneWatched($one);
            goneSent($one, 'bilal@example.test');
        }
        // Until now unusual use had no link but the page it opens.
        foreach (DB::table('notifications')->where('data', 'like', '%unusual_usage%')->get() as $row) {
            $data = json_decode($row->data, true);
            unset($data['viewData']['actor_id']);
            DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode($data)]);
        }
        WorkspaceInvitation::query()->create(['workspace_id' => $test->mate->current_workspace_id, 'email' => 'zainab@example.test', 'role' => WorkspaceRole::Member, 'token_hash' => 'x', 'expires_at' => now(), 'accepted_at' => now()]);
        WorkspaceInvitation::query()->create(['workspace_id' => $test->mate->current_workspace_id, 'email' => 'ali@example.test', 'role' => WorkspaceRole::Member, 'token_hash' => 'y', 'expires_at' => now(), 'accepted_at' => now()]);
        // Somebody who has no account yet.
        WorkspaceInvitation::query()->create(['workspace_id' => $test->mate->current_workspace_id, 'email' => 'new@example.test', 'role' => WorkspaceRole::Member, 'token_hash' => 'z', 'expires_at' => now()->addDays(7)]);
        foreach ([$test->person, $test->mate] as $one) {
            Password::broker()->createToken($one);
            DB::table('device_merges')->insert(['kept_id' => 'x', 'device' => json_encode(['user_id' => $one->id, 'name' => "{$one->name}'s phone"]), 'moved' => '{}']);
        }
        $others = [DB::table('notifications')->get(), DB::table('workspace_invitations')->get(), DB::table('password_reset_tokens')->get(), DB::table('device_merges')->get()];
        app(AccountEraser::class)->erase($test->person->fresh());
        // The account is gone, and everything above is back as it was left until now.
        foreach (['notifications' => 'id', 'workspace_invitations' => 'id', 'password_reset_tokens' => 'email', 'device_merges' => 'id'] as $table => $key) {
            foreach (array_shift($others) as $row) {
                DB::table($table)->updateOrInsert([$key => $row->{$key}], (array) $row);
            }
        }
        DB::table('notifications')->where('notifiable_id', $test->person->id)->delete();
        DB::table('notifications')->update(['actor_id' => null]);
    }

    /** Everything about somebody who is still there, without the new column. */
    function goneOthersRows(User $person): array
    {
        return collect(goneRows('notifications'))->reject(fn (array $row): bool => str_contains($row['data'], 'Zainab') || str_contains($row['data'], 'Somebody'))
            ->map(fn (array $row): array => array_diff_key($row, ['actor_id' => 1]))->all();
    }

    it('are found and cleaned once; a second run changes nothing, and everybody else\'s items stay to the letter', function (int $step) {
        goneBefore($this);
        $others = goneOthersRows($this->person);
        expect(goneStandsIn(...GONE))->toBe(['device_merges.device', 'notifications.data', 'password_reset_tokens.email', 'workspace_invitations.email'])->and($others)->not->toBe([]);

        // Four items, an invitation, a reset and an old device.
        expect(Artisan::call('echoledger:forget-erased', ['--step' => $step]))->toBe(0)->and(Artisan::output())->toContain('7 items and rows were about an account that is gone.');

        expect(goneStandsIn(...GONE))->toBe([])->and(goneOthersRows($this->person))->toBe($others)
            ->and(WorkspaceInvitation::query()->orderBy('id')->pluck('email')->all())->toBe(['ali@example.test', 'new@example.test'])
            ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['bilal@example.test'])->and(goneStandsIn("Bilal Ahmed's phone"))->toBe(['device_merges.device'])
            ->and(array_column(goneBell($this->owner), 1))->toContain('Ali (ali@example.test) recorded 3 hours in a day.')
            // From now on his are found too, by the page his unusual use opens.
            ->and(DB::table('notifications')->where('actor_id', User::query()->where('name', 'Ali')->value('id'))->count())->toBe(4);
        $all = array_map(goneRows(...), ['notifications', 'workspace_invitations', 'device_merges']);
        $this->travel(1)->hours();
        expect(Artisan::call('echoledger:forget-erased', ['--step' => $step]))->toBe(0)->and(Artisan::output())->toContain('Nothing is left of an erased account.')
            ->and(array_map(goneRows(...), ['notifications', 'workspace_invitations', 'device_merges']))->toBe($all);
    })->with(['all at once' => 500, 'one at a time' => 1]);

    it('are cleaned with the update, which goes on when that fails', function (bool $away) {
        goneBefore($this);
        Exceptions::fake();
        $migration = require database_path('migrations/2027_04_02_000001_an_item_knows_whom_it_is_about.php');
        if (onSqlite()) { // MariaDB saves a test's rows for good when a table changes.
            $migration->down();
            expect(Schema::hasColumn('notifications', 'actor_id'))->toBeFalse();
        }
        DB::connection()->beforeExecuting(function (string $query) use (&$away): void {
            if ($away && preg_match('/^(update|delete from) .?(notifications|workspace_invitations|password_reset_tokens|device_merges)/', $query) === 1) {
                throw new RuntimeException('The tables are away.');
            }
        });

        $migration->up();
        expect(Schema::hasColumn('notifications', 'actor_id'))->toBeTrue()->and(goneStandsIn(...GONE) === [])->toBe(! $away);
        $away ? Exceptions::assertReported(RuntimeException::class) : Exceptions::assertNothingReported();
        $migration->up(); // A half-run one finishes.
        $away = false;
        expect(Artisan::call('echoledger:forget-erased'))->toBe(0)->and(goneStandsIn(...GONE))->toBe([]);
    })->with(['and it works' => false, 'and the tables are away' => true]);
});

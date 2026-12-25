<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\InviteLinks;
use App\Services\CardPayments\CardPaymentEvents;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\TranscriptEditor;
use App\Services\TranscriptStore;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Pdo\Mysql;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';
require_once __DIR__.'/../CardPayments/Support/freemius_helpers.php';

/*
 * Two saves that meet: a transaction has read something, somebody else saves a row, and the transaction then locks or
 * changes that row. MariaDB since 11.6.2 answers error 1020 "Record has changed since last read" there unless
 * innodb_snapshot_isolation is off (config/database.php). With it off, whatever is decided under a lock must be read under
 * it too: what was read before it may be out of date. On a real server:
 * DB_CONNECTION=mariadb DB_HOST=… DB_DATABASE=<empty, for tests only> vendor/bin/pest tests/Feature/Database/LocksReadTheNewestRowTest.php
 */

it('switches innodb_snapshot_isolation off on every connect, where the server has it', function (string $name) {
    $options = config("database.connections.{$name}.options");
    $init = PHP_VERSION_ID >= 80500 ? Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;

    expect($options[$init] ?? null)->toBe('SET @echoledger = 1 /*M!110602 , SESSION innodb_snapshot_isolation = OFF */')
        ->and(config("database.connections.{$name}.isolation_level"))->toBe(env('DB_ISOLATION', 'READ COMMITTED'));
})->with(['mysql', 'mariadb'])->skip(! extension_loaded('pdo_mysql'), 'This PHP has no pdo_mysql.');

describe('on a real MariaDB or MySQL', function () {
    beforeEach(function () {
        if (! locksRows()) {
            $this->markTestSkipped('Only MariaDB and MySQL lock rows.');
        }
        // Two connections of their own: the test's one stays inside its transaction. Ours keeps the older rows of its first
        // read (REPEATABLE READ, the default of a server): only there somebody else's save can be refused or overlooked.
        config(['database.connections.mine' => [...DB::connection()->getConfig(), 'isolation_level' => 'REPEATABLE READ'], 'database.connections.theirs' => [...DB::connection()->getConfig(), 'isolation_level' => 'READ COMMITTED']]);
        [$this->mine, $this->theirs] = [DB::connection('mine'), DB::connection('theirs')];
        $this->mine->getSchemaBuilder()->dropIfExists('locks_probe');
        $this->mine->getSchemaBuilder()->create('locks_probe', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name', 20)->unique();
            $table->integer('n');
        });
        $this->mine->table('locks_probe')->insert([['id' => 1, 'name' => 'one', 'n' => 1], ['id' => 2, 'name' => 'two', 'n' => 2]]);
        /** A plain read, somebody else's saves, then [$then] in the same transaction. */
        $this->meet = fn (Closure $then): mixed => $this->mine->transaction(function (Connection $mine) use ($then): mixed {
            $mine->table('locks_probe')->where('id', 2)->first();
            $this->theirs->table('locks_probe')->where('id', 1)->update(['n' => 9]);
            $this->theirs->table('locks_probe')->insert(['id' => 3, 'name' => 'three', 'n' => 3]);

            return $then($mine->table('locks_probe'));
        });
    });

    afterEach(function () {
        if (isset($this->mine)) {
            $this->mine->getSchemaBuilder()->dropIfExists('locks_probe');
            DB::purge('mine');
            DB::purge('theirs');
        }
    });

    it('reads somebody else\'s newest save under a lock, and the old one without', function () {
        expect(($this->meet)(fn ($rows) => (clone $rows)->where('id', 1)->value('n')))->toBe(1);
        $this->mine->table('locks_probe')->where('id', 3)->delete();
        expect(($this->meet)(fn ($rows) => $rows->where('id', 1)->lockForUpdate()->value('n')))->toBe(9);
    });

    it('shows everybody\'s newest saves to a plain read too with READ COMMITTED, as the live server has it', function () {
        config(['database.connections.mine.isolation_level' => 'READ COMMITTED']);
        DB::purge('mine');
        $this->mine = DB::connection('mine');
        expect(($this->meet)(fn ($rows) => $rows->where('id', 1)->value('n')))->toBe(9);
    });

    it('keeps nobody from adding a row by counting under a lock: whoever adds has to lock what the rows belong to', function () {
        $this->theirs->transaction(function (Connection $theirs): void {
            expect($theirs->table('locks_probe')->where('n', '>', 0)->lockForUpdate()->count())->toBe(2);
            $this->mine->table('locks_probe')->insert(['id' => 3, 'name' => 'three', 'n' => 3]);
            expect($theirs->table('locks_probe')->where('n', '>', 0)->lockForUpdate()->count())->toBe(3);
        });
    });

    it('adds to somebody else\'s newest save', function () {
        ($this->meet)(fn ($rows) => $rows->where('id', 1)->increment('n'));
        expect($this->theirs->table('locks_probe')->where('id', 1)->value('n'))->toBe(10);
    });

    it('deletes a row somebody else has just saved', function () {
        expect(($this->meet)(fn ($rows) => $rows->where('id', 1)->delete()))->toBe(1);
    });

    it('updates the row somebody else has just added', function () {
        ($this->meet)(fn ($rows) => $rows->upsert([['id' => 4, 'name' => 'three', 'n' => 5]], ['name'], ['n']));
        expect($this->theirs->table('locks_probe')->where('name', 'three')->value('n'))->toBe(5);
    });

    it('leaves out a row somebody else has just added', function () {
        expect(($this->meet)(fn ($rows) => $rows->insertOrIgnore(['id' => 4, 'name' => 'three', 'n' => 5])))->toBe(0)
            ->and($this->theirs->table('locks_probe')->where('name', 'three')->value('n'))->toBe(3);
    });

    it('does so after a lost connection too', function () {
        $this->mine->disconnect();
        $this->mine->reconnect();
        expect(($this->meet)(fn ($rows) => $rows->where('id', 1)->lockForUpdate()->value('n')))->toBe(9);
    });
});

describe('what is decided under a lock is read under it', function () {
    beforeEach(function () {
        saveForEverybody($this);
        Mail::fake();
        $this->owner = Fx::user(['name' => 'Omar Owner', 'email' => 'omar@example.test']);
        $this->team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
        $this->person = fn (string $name): User => Fx::user(['name' => $name, 'email' => strtolower($name).'@example.test']);
    });

    afterEach(fn () => putBackWhatWasThere($this));

    it('gives the last seat of a team to one of two people who join at the same moment', function () {
        Plan::query()->whereKey($this->team->plan_id)->update(['seats' => 2]);
        app(Entitlements::class)->forget();
        [$anna, $ben] = [($this->person)('Anna'), ($this->person)('Ben')];
        $link = WorkspaceInviteLink::query()->create(['workspace_id' => $this->team->id, 'role' => WorkspaceRole::Member->value, 'token_hash' => hash('sha256', 'link'),
            'created_by' => $this->owner->id, 'expires_at' => now()->addDays(7), 'max_uses' => null]);
        // Ben's request reads its own rows, as every request does.
        $happened = meanwhile('/^select .* from users/', fn () => app(InviteLinks::class)->join(WorkspaceInviteLink::query()->findOrFail($link->id), User::query()->findOrFail($ben->id)));

        // A sign-up has read before it joins the team it came for.
        $join = fn () => DB::transaction(function () use ($link, $anna): void {
            User::query()->where('email', $anna->email)->exists();
            User::query()->where('email', $anna->email)->first();
            app(InviteLinks::class)->join($link, $anna);
        });

        expect($join)->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('seat_limit_reached'))
            ->and($happened())->toBe(1)
            ->and(DB::table('workspace_user')->where('workspace_id', $this->team->id)->pluck('user_id')->all())->not->toContain($anna->id);
    });

    it('does not switch a card payment on over a plan change our team has just approved', function () {
        fsxConfigure();
        fsxMapPlans();
        $this->team->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
        app(InterfaceFlags::class)->set(InterfaceFlags::CARD_PAYMENTS, false, 0, [], [$this->owner->id], 'off');
        $request = fsxStartedRequest($this->owner);
        // The first thing the event reads after its license: whose email it is.
        $happened = meanwhile('/^select .* from users where .*email/', fn () => UpgradeRequest::query()->create([
            'user_id' => $this->owner->id, 'workspace_id' => $this->team->id, 'plan' => 'free', 'approved_plan' => 'free', 'status' => UpgradeRequest::APPROVED,
            'direction' => UpgradeRequest::LOWER, 'amount_due' => 'Free', 'amount_due_pkr' => 0, 'decided_at' => now(), 'starts_at' => now()->addDays(10),
        ]));

        expect(app(CardPaymentEvents::class)->handle(fsxEvent('license.created', $this->owner->email)))->toBe(CardPaymentEvents::STAFF_TOLD)
            ->and($happened())->toBe(1)
            ->and($request->fresh()->isDecided())->toBeFalse()
            ->and($this->team->fresh()->plan_id)->toBe(Plan::free()->id);
    });

    it('approves a request from the plan the workspace has now, not from the one this page read before', function () {
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $this->team->forceFill(['plan_id' => Plan::free()->id, 'plan_expires_at' => null])->save();
        $request = app(UpgradeRequests::class)->create($this->owner, $this->team->id, 'pro', null);
        app(Entitlements::class)->paidPlan($this->team->id); // The admin's page showed it: Free.
        // Meanwhile a higher plan, paid until next month.
        $end = now()->addMonth()->startOfSecond();
        asSomebodyElse(fn () => Workspace::query()->whereKey($this->team->id)->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => $end]));

        app(UpgradeRequests::class)->approve($request, Fx::superAdmin(), 'pro', null);

        // Pro is below Business: it starts when the paid month ends, and takes nothing of it.
        expect($request->fresh()->starts_at?->timestamp)->toBe($end->timestamp)
            ->and($request->fresh()->started_at)->toBeNull()
            ->and($this->team->fresh()->plan_id)->not->toBe($pro->id);
    });

    it('never hands a workspace to somebody who has just left it', function () {
        $sara = ($this->person)('Sara');
        $workspaces = app(Workspaces::class);
        $workspaces->addMember($this->team, $sara, WorkspaceRole::Admin);
        expect($workspaces->roleOf($this->owner, $this->team->id))->toBe(WorkspaceRole::Owner)->and($workspaces->roleOf($sara, $this->team->id))->toBe(WorkspaceRole::Admin);
        asSomebodyElse(fn () => DB::table('workspace_user')->where('workspace_id', $this->team->id)->where('user_id', $sara->id)->delete());

        expect(fn () => $workspaces->transfer($this->team, $this->owner, $sara))->toThrow(InvalidArgumentException::class, 'Pick a member or an admin')
            ->and(DB::table('workspace_user')->where('workspace_id', $this->team->id)->pluck('role', 'user_id')->all())->toBe([$this->owner->id => 'owner']);
    });

    it('keeps the last owner, also when the other one has just stepped down', function (string $how) {
        $sara = ($this->person)('Sara');
        $workspaces = app(Workspaces::class);
        $workspaces->addMember($this->team, $sara, WorkspaceRole::Owner);
        expect($workspaces->roleOf($this->owner, $this->team->id))->toBe(WorkspaceRole::Owner);
        asSomebodyElse(fn () => DB::table('workspace_user')->where('workspace_id', $this->team->id)->where('user_id', $sara->id)->update(['role' => 'admin']));

        // Inside a transaction that has read before, where a plain count still shows two owners.
        expect(fn () => $how === 'removed' ? $workspaces->removeMember($this->team, $this->owner) : $workspaces->setRole($this->team, $this->owner, WorkspaceRole::Admin))
            ->toThrow(InvalidArgumentException::class, 'at least one owner')
            ->and(DB::table('workspace_user')->where('workspace_id', $this->team->id)->where('role', 'owner')->pluck('user_id')->all())->toBe([$this->owner->id]);
    })->with(['removed', 'made an admin']);

    it('lets nobody in with an invitation that was taken back or used a moment ago', function (string $what) {
        $anna = ($this->person)('Anna');
        $invitation = WorkspaceInvitation::query()->create(['workspace_id' => $this->team->id, 'email' => $anna->email, 'role' => WorkspaceRole::Member->value,
            'token_hash' => hash('sha256', 'invitation'), 'invited_by' => $this->owner->id, 'expires_at' => now()->addDay()]);
        expect(app(Invitations::class)->matches($invitation, $anna->email))->toBeTrue();
        asSomebodyElse(fn () => $what === 'taken back' ? WorkspaceInvitation::query()->whereKey($invitation->id)->delete()
            : WorkspaceInvitation::query()->whereKey($invitation->id)->update(['accepted_at' => now()]));

        expect(fn () => app(Invitations::class)->accept($invitation, $anna))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('invitation_closed'))
            ->and(DB::table('workspace_user')->where('workspace_id', $this->team->id)->pluck('user_id')->all())->toBe([$this->owner->id]);
    })->with(['taken back', 'used']);
});

describe('two changes of one transcript at the same moment both stay', function () {
    beforeEach(function () {
        Queue::fake();
        $this->owner = Fx::user(['name' => 'Omar Owner', 'email' => 'omar@example.test']);
        $this->client = Fx::client($this->owner);
        $this->session = Fx::session($this->owner, null, ['client_id' => $this->client->id]);
        $this->id = Fx::transcript($this->session)->id;
        $line = fn (string $speaker, string $text): array => ['channel' => 1, 'speaker' => $speaker, 'start_ms' => 0, 'end_ms' => 900, 'text' => $text];
        Transcript::query()->findOrFail($this->id)->update(['segments' => [$line('Me', 'Hello Acme.'), $line('Client', 'The invoice of Acme is late.')],
            'text' => "Me: Hello Acme.\nClient: The invoice of Acme is late."]);
        /** The transcript as somebody reads it before the other one saves. */
        $this->read = fn (): Transcript => Transcript::query()->findOrFail($this->id);
        $this->lines = fn (): array => array_column(($this->read)()->segments, 'text');
    });

    it('keeps both corrections, and the first words as the original', function () {
        [$one, $two] = [($this->read)(), ($this->read)()];
        $editor = app(TranscriptEditor::class);
        $editor->edit($one, [0 => 'Hello Acme team.'], 'Omar');
        $editor->edit($two, [1 => 'The invoice is late.'], 'Sara');

        expect(($this->lines)())->toBe(['Hello Acme team.', 'The invoice is late.'])
            ->and(($this->read)()->text)->toContain('Hello Acme team.')->toContain('The invoice is late.')
            ->and(array_column($two->segments, 'text'))->toBe(($this->lines)())
            ->and(TranscriptRevision::query()->where('source', TranscriptRevision::ORIGINAL)->sole()->segments[0]['text'])->toBe('Hello Acme.');
    });

    it('finds and replaces in the words of now', function () {
        [$one, $two] = [($this->read)(), ($this->read)()];
        app(TranscriptEditor::class)->edit($one, [0 => 'Hello Acme and Acme Two.'], 'Omar');
        [, $count] = app(TranscriptEditor::class)->replace($two, 'Acme', 'ACME', author: 'Sara');

        expect($count)->toBe(3)->and(($this->lines)())->toBe(['Hello ACME and ACME Two.', 'The invoice of ACME is late.']);
    });

    it('does not put the vocabulary over words a person has just corrected', function () {
        [$one, $two] = [($this->read)(), ($this->read)()];
        app(TranscriptEditor::class)->edit($one, [0 => 'Hello Alma.'], 'Omar');
        $segments = $two->segments;
        $segments[0]['text'] = 'Hello ACME.';
        app(TranscriptEditor::class)->saveSegments($two, $segments, TranscriptRevision::REPLACE, 'Vocabulary');

        expect(($this->lines)())->toBe(['Hello Alma.', 'The invoice of Acme is late.']);
    });

    it('keeps both names of two speakers, for the client too', function () {
        [$one, $two] = [CaptureSession::query()->findOrFail($this->session->id), CaptureSession::query()->findOrFail($this->session->id)];
        [$one->client, $two->client];
        app(TranscriptEditor::class)->renameSpeakers($one, ['Me' => 'Omar'], true);
        $names = app(TranscriptEditor::class)->renameSpeakers($two, ['Client' => 'Sara'], true);

        expect($names)->toBe(['Me' => 'Omar', 'Client' => 'Sara'])
            ->and($this->session->fresh()->speaker_names)->toBe($names)
            ->and($this->client->fresh()->speaker_names)->toBe($names);
    });

    it('decides a suggested fix once, and keeps what was decided about another one', function () {
        $fix = fn (int $line, string $from, string $to): array => ['line' => $line, 'from' => $from, 'to' => $to, 'reason' => 'name', 'status' => 'open'];
        ($this->read)()->update(['meta' => ['suggestions' => [$fix(0, 'Acme', 'ACME'), $fix(1, 'late', 'paid')]]]);
        [$one, $two, $three] = [($this->read)(), ($this->read)(), ($this->read)()];
        $workspace = app(ClientWorkspace::class);
        $workspace->decideFix($one, 0, true, 'Omar');
        $workspace->decideFix($two, 1, false, 'Sara');

        expect(fn () => $workspace->decideFix($three, 0, false, 'Sara'))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('suggestion_not_found'))
            ->and(array_column(($this->read)()->meta['suggestions'], 'status'))->toBe(['accepted', 'dismissed'])
            ->and(($this->lines)())->toBe(['Hello ACME.', 'The invoice of Acme is late.']);
    });

    it('stores and bills a finished run once, and a late error does not take its words away', function () {
        ($this->read)()->update(['status' => TranscriptStatus::Processing, 'segments' => null, 'text' => null, 'completed_at' => null]);
        [$webhook, $check, $late] = [($this->read)(), ($this->read)(), ($this->read)()];
        $store = app(TranscriptStore::class);
        $result = new NormalizedTranscript('Me: Hello there', [new Segment(1, 'Me', 0, 1000, 'Hello there')], 'en');
        $store->complete($webhook, $result);
        app(TranscriptEditor::class)->edit(($this->read)(), [0 => 'Hello there, Sara.'], 'Omar');
        $store->complete($check, $result);
        $store->failWith($late, TranscriptErrorCode::ProviderTimeout);

        expect(($this->lines)())->toBe(['Hello there, Sara.'])
            ->and(($this->read)()->status)->toBe(TranscriptStatus::Completed)
            ->and($this->session->fresh()->status)->toBe(SessionStatus::Completed)
            ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $this->session->id)->count())->toBe(1);
    });
});

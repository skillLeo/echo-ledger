<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Facts with proof for People & projects (a project is a `clients` row). Only adds: six new tables and one empty
 * column on `clients`; no row already there is changed, so every project opens as before. Rollback takes them away
 * and keeps the projects.
 *
 * - client_topics (+ client_topic_covers): what a file's facts are about (the website price, the first payment).
 * - client_facts: one fact, one row, one proof: the exact words cut by code from our own transcript line or page,
 *   where they stand, who said them and when. The database itself refuses a deal without two sides and without
 *   somebody who closed it: agreed or cancelled needs a call where it is known who spoke, with the other side's yes, or
 *   the person's own entry, and a read back in the call or the person's tap on "Right". A document, a voice note or a
 *   web page never makes one. A yes in a call that nobody read back is `accepted` and waits for the person.
 * - client_fact_sources: which calls, voice notes and files were read for facts, and how that went (counts only).
 * - client_rules: the person's own rules ("not below 4,500"), private by default, in their own table so that no
 *   query of facts can ever return one.
 * - client_agreements: a deal read back and said yes to by both sides, with its frozen text; a change is a new
 *   version. A yes carries the fingerprint of the text it was said to, and the database refuses a yes that stands with
 *   another text. The client's page link comes with that page (its own table).
 *
 * Every row carries its workspace, its file and the file's maker, and goes with any of them. A fact also goes with
 * the words it quotes: its transcript (erased with the recording's media, or replaced after an Improve) or its file.
 * A replaced fact or an earlier version is never deleted with the one that replaced it. Words, values and the text of an
 * agreement are encrypted (text columns: the encrypted form is not JSON).
 */
return new class extends Migration
{
    /** What the other side said yes to in a call is accepted; a deal is that, or the person's own entry, once somebody closed it. */
    private const DEAL_NEEDS_TWO_SIDES = "status in ('said', 'offered')"
        ." or (source_type = 'call' and said_by is not null and answer is not null and (status = 'accepted' or closed_by is not null))"
        ." or (source_type = 'user' and closed_by is not null)";

    /**
     * A yes (in the call, or the client's on their page) stands only with the text it was said to: from then on neither
     * the fingerprint of the text can change nor the yes go away and leave its fingerprint. No trigger, because a shared
     * host may refuse to make one, and because the sealed text itself must stay free to be sealed again after a change of
     * the server's key.
     */
    private const YES_KEEPS_ITS_TEXT = "(yes_hash is null and agreed_at is null and coalesce(client_answer, '') <> 'yes')"
        ." or (yes_hash is not null and yes_hash = text_hash and (agreed_at is not null or coalesce(client_answer, '') = 'yes'))";

    public function up(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('clients', function (Blueprint $table): void {
            // client | supplier | developer | team | project | interview (Client::KINDS, checked in code); empty for
            // every project already there. It changes nothing in how a file works.
            $table->string('kind', 16)->nullable();
        });

        Schema::create('client_topics', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // Made by code from the name ("website-price"): reading the same call again finds the same topic.
            $table->string('slug', 40);
            // One of ClientFact::KINDS.
            $table->string('kind', 12);
            // {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}
            $table->json('names');
            // The words people use for it, by language.
            $table->json('words')->nullable();
            // When "Two prices. Which one is right?" was last asked about it; only a fact made after it is asked again.
            $table->timestamp('asked_at')->nullable();
            // code | ai | user; a name the AI gave waits until the person confirms or renames it.
            $table->string('made_by', 8);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'slug']);
            $table->index(['client_id', 'kind']);
        });

        // A topic that holds others ("everything" = the website and the app).
        Schema::create('client_topic_covers', function (Blueprint $table): void {
            $table->foreignUlid('topic_id')->constrained('client_topics')->cascadeOnDelete();
            $table->foreignUlid('covered_topic_id')->constrained('client_topics')->cascadeOnDelete();
            $table->primary(['topic_id', 'covered_topic_id']);
            $table->index('covered_topic_id');
        });

        Schema::create('client_rules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // A rule the person typed is never lost with a topic; without one it is about the whole file.
            $table->foreignUlid('topic_id')->nullable()->constrained('client_topics')->nullOnDelete();
            $table->string('kind', 12);
            // at_least | at_most | never
            $table->string('op', 10);
            // Encrypted: what the number reader found in the person's words.
            $table->text('value')->nullable();
            // Encrypted: the words the person typed.
            $table->text('text');
            $table->boolean('private')->default(true);
            $table->string('language', 16)->nullable();
            $table->string('reader', 16)->nullable();
            $table->timestamps();
            $table->index(['client_id', 'kind']);
        });

        Schema::create('client_agreements', function (Blueprint $table) use ($sqlite): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // The call it was agreed in. The agreement stands on its frozen text, so it stays when the call goes.
            $table->foreignUlid('capture_session_id')->nullable()->constrained()->nullOnDelete();
            // Version 1 has no root; a change points to version 1 and to the version it changed.
            $table->foreignUlid('root_id')->nullable()->constrained('client_agreements')->nullOnDelete();
            $table->foreignUlid('previous_id')->nullable()->constrained('client_agreements')->nullOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            // draft | read_back | agreed | sent | confirmed | different | withdrawn
            $table->string('status', 12)->default('draft');
            // Encrypted: the exact text of the version, never changed (ClientAgreement::exactText): for each language
            // what the card and the client's page show, and what each line is about.
            $table->mediumText('text');
            // SHA-256 of that text. It holds a random key, so nobody finds a price here by guessing.
            $table->char('text_hash', 64);
            // The fingerprint of the text the yes was said to.
            $sqlite ? $table->rawColumn('yes_hash', 'varchar check ('.self::YES_KEEPS_ITS_TEXT.')')->nullable() : $table->char('yes_hash', 64)->nullable();
            // The languages of the text, as "en,ar".
            $table->string('languages', 32);
            // Encrypted: the read-back line and both yes lines, each with where it stands.
            $table->text('lines')->nullable();
            $table->timestamp('agreed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            // yes | different. The first yes stays, with its time; what the client says after it shows in `status`.
            $table->string('client_answer', 10)->nullable();
            // Encrypted: what the client wrote under "Something is different".
            $table->text('client_note')->nullable();
            $table->timestamp('client_answered_at')->nullable();
            $table->timestamps();
            $table->unique(['root_id', 'version']);
            $table->index(['client_id', 'status']);
            $table->index(['client_id', 'created_at']);
        });
        if (! $sqlite) {
            Schema::getConnection()->statement('alter table client_agreements add constraint client_agreements_yes_keeps_its_text check ('.self::YES_KEEPS_ITS_TEXT.')');
        }

        Schema::create('client_facts', function (Blueprint $table) use ($sqlite): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('topic_id')->nullable()->constrained('client_topics')->cascadeOnDelete();
            // One of ClientFact::KINDS.
            $table->string('kind', 12);
            // Encrypted: what the number reader found in the quote, as the call record writes it ({"kind": "amount",
            // "value": 5000, "unit": "SAR", "per": "month"}); empty for a fact that is only words.
            $table->text('value')->nullable();
            // said | offered | accepted (a yes in the call, not read back) | agreed | cancelled. A changed deal is a new
            // agreed fact that replaces the old one. SQLite takes a table's rule only while it makes the table.
            $sqlite ? $table->rawColumn('status', 'varchar check ('.self::DEAL_NEEDS_TWO_SIDES.')') : $table->string('status', 10);
            // read_back | user: who closed the deal, both sides in the call or the person ("Right", or their own entry).
            $table->string('closed_by', 10)->nullable();
            // A promise only: kept | broken. A kept promise stays agreed.
            $table->string('outcome', 8)->nullable();
            $table->timestamp('outcome_at')->nullable();
            // me | them; empty when the side is not known (then never agreed).
            $table->string('said_by', 8)->nullable();
            // The transcript's speaker label ("Client", "Speaker B"), never a name.
            $table->string('speaker', 40)->nullable();
            // call | voice_note | document | web | user
            $table->string('source_type', 10);
            $table->foreignUlid('capture_session_id')->nullable()->constrained()->cascadeOnDelete();
            // The transcript the words were read from: when it is erased (with the media) or replaced, the fact goes.
            $table->foreignUlid('transcript_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('segment_index')->nullable();
            $table->foreignUlid('client_file_id')->nullable()->constrained()->cascadeOnDelete();
            // A web page only: the address that was really opened.
            $table->string('source_url', 500)->nullable();
            // A live line id ("them-142"), a document line ("P2:L14") or a cell ("Prices!B4").
            $table->string('line_ref', 64)->nullable();
            $table->unsignedSmallInteger('page')->nullable();
            // On the recording's own clock.
            $table->unsignedInteger('start_ms')->nullable();
            $table->unsignedInteger('end_ms')->nullable();
            // Where the quote stands in its line, in UTF-16 units.
            $table->unsignedInteger('quote_start')->nullable();
            $table->unsignedInteger('quote_end')->nullable();
            // Encrypted: the exact words, cut by code from our own line or page.
            $table->text('quote');
            // Encrypted: the other side's yes for an accepted or agreed fact, with where it stands (as for the quote).
            $table->text('answer')->nullable();
            $table->string('language', 16)->nullable();
            // When it was said or written; decides which fact replaces which, whatever order calls are read in.
            $table->timestamp('happened_at')->nullable();
            // live | after_call | import | user
            $table->string('made_by', 10);
            // ok | waiting | changed | gone. The words were edited or read again: the fact waits, unused, until the
            // gates ran on them again.
            $table->string('proof_state', 8)->default('ok');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            // right | fixed | not_important
            $table->string('verdict', 14)->nullable();
            // Replaced stays replaced, even when the fact that replaced it is gone later.
            $table->timestamp('replaced_at')->nullable();
            $table->foreignUlid('replaced_by')->nullable()->constrained('client_facts')->nullOnDelete();
            $table->foreignUlid('agreement_id')->nullable()->constrained('client_agreements')->nullOnDelete();
            // HMAC of source, line, topic and quote (ClientFact::fingerprint): reading a source again adds nothing twice.
            $table->char('fingerprint', 64)->nullable();
            // The number reader's version that passed gate 2; a better reader can check the fact again.
            $table->string('reader', 16)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'fingerprint']);
            $table->index(['client_id', 'topic_id', 'status', 'happened_at']);
            $table->index('capture_session_id');
            $table->index('transcript_id');
            $table->index('client_file_id');
        });
        if (! $sqlite) {
            Schema::getConnection()->statement('alter table client_facts add constraint client_facts_deal_needs_two_sides check ('.self::DEAL_NEEDS_TWO_SIDES.')');
        }

        // One row per call, voice note or file of a project: read, or why not yet. While a newer source is unread, what
        // was agreed before it may be out of date.
        Schema::create('client_fact_sources', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // call | voice_note | document
            $table->string('source_type', 10);
            $table->foreignUlid('capture_session_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_file_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            // The transcript that was read; when it is gone, the call is read again.
            $table->foreignUlid('transcript_id')->nullable()->constrained()->nullOnDelete();
            // waiting | reading | read | failed | skipped
            $table->string('state', 8)->default('waiting');
            // Why it failed or was skipped: a fixed word, never text of the source.
            $table->string('reason', 24)->nullable();
            // Keyed hash of the text that was read: other words, read again.
            $table->char('text_hash', 64)->nullable();
            // A recording with one channel: the speaker label that is the person, once they said which one they are.
            $table->string('my_speaker', 40)->nullable();
            $table->string('reader', 16)->nullable();
            $table->string('prompt', 16)->nullable();
            $table->unsignedSmallInteger('kept')->default(0);
            // How many the gates threw away, by reason: {"quote": 2, "value": 1}. Counts only.
            $table->json('dropped')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            // When it was said or written, to know which source is newer.
            $table->timestamp('happened_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'state']);
            $table->index('transcript_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_fact_sources');
        Schema::dropIfExists('client_facts');
        Schema::dropIfExists('client_agreements');
        Schema::dropIfExists('client_rules');
        Schema::dropIfExists('client_topic_covers');
        Schema::dropIfExists('client_topics');
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};

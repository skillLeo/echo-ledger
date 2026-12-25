<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Facts with proof for People & projects (a project is a `clients` row). Only adds: five new tables and one empty
 * column on `clients`; no row already there is changed, so every project opens as before. Rollback takes them away
 * and keeps the projects.
 *
 * - client_topics (+ client_topic_covers): what a file's facts are about (the website price, the first payment).
 * - client_facts: one fact, one row, one proof: the exact words cut by code from our own transcript line or page,
 *   where they stand, who said them and when.
 * - client_rules: the person's own rules ("not below 4,500"), private by default, in their own table so that no
 *   query of facts can ever return one.
 * - client_agreements: a deal read back and said yes to by both sides, with its frozen points; a change is a new
 *   version. The client's page link comes with that page (its own table).
 *
 * Every row carries its workspace, its file and the file's maker, and goes with any of them. A fact also goes with
 * the words it quotes: its transcript (erased with the recording's media, or replaced after an Improve) or its file.
 * A replaced fact or an earlier version is never deleted with the one that replaced it. Words, values and points are
 * encrypted (text columns: the encrypted form is not JSON).
 */
return new class extends Migration
{
    public function up(): void
    {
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

        Schema::create('client_agreements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // The call it was agreed in. The agreement stands on its frozen points, so it stays when the call goes.
            $table->foreignUlid('capture_session_id')->nullable()->constrained()->nullOnDelete();
            // Version 1 has no root; a change points to version 1 and to the version it changed.
            $table->foreignUlid('root_id')->nullable()->constrained('client_agreements')->nullOnDelete();
            $table->foreignUlid('previous_id')->nullable()->constrained('client_agreements')->nullOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            // draft | read_back | agreed | sent | confirmed | different | withdrawn
            $table->string('status', 12)->default('draft');
            // Encrypted: the frozen points as shown on the card and the client's page (each with its fact id), with
            // both names and both languages.
            $table->text('points');
            // The two languages of the card, as "en,ar".
            $table->string('languages', 16)->nullable();
            // Encrypted: the read-back line and both yes lines, each with where it stands.
            $table->text('lines')->nullable();
            $table->timestamp('agreed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            // yes | different
            $table->string('client_answer', 10)->nullable();
            // Encrypted: what the client wrote under "Something is different".
            $table->text('client_note')->nullable();
            $table->timestamp('client_answered_at')->nullable();
            $table->timestamps();
            $table->unique(['root_id', 'version']);
            $table->index(['client_id', 'status']);
            $table->index(['client_id', 'created_at']);
        });

        Schema::create('client_facts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('topic_id')->nullable()->constrained('client_topics')->cascadeOnDelete();
            // One of ClientFact::KINDS.
            $table->string('kind', 12);
            // Encrypted: what the number reader found in the quote ({"type": "amount", "n": 5000, "unit": "SAR"});
            // empty for a fact that is only words.
            $table->text('value')->nullable();
            // said | offered | agreed | changed | cancelled
            $table->string('status', 10);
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
            // Encrypted: the other side's yes for an agreed fact, with where it stands (as for the quote).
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
    }

    public function down(): void
    {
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

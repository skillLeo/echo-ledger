<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agreement can be a page that both sides answer after a call (docs/MADAD_API.md, AG-02): yes, changes, no. Only adds.
 *
 * - client_agreement_events: every press on such a page, in one row that is only ever added. Each holds the hash of the one
 *   before, so a row that somebody changed, took out or put in later is seen. It goes with its agreement and its project.
 * - client_agreements: which kind of page a version is of, and on version 1 where the page stands and the hash of its last
 *   press. The last two are copies that code writes with the press; what counts is counted from the events.
 * - client_agreement_links: one link for each person of a page, with its lock. A link of an agreement that is no page has none
 *   of these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_agreements', function (Blueprint $table): void {
            // confirm | agreement; empty: no page, but a deal read back in a call. On every version.
            $table->string('kind', 12)->nullable();
            // draft | sent | opened | changes | no | agreed | signed | taken back | closed. On version 1 only.
            $table->string('page_state', 12)->nullable();
            $table->char('last_event_hash', 64)->nullable();
        });

        Schema::table('client_agreement_links', function (Blueprint $table): void {
            // Who gets this link, by the id they have on the page. Empty: anybody who has it, and nobody knows who.
            $table->string('person', 64)->nullable();
            // False: they may read the page, and nobody waits for their yes.
            $table->boolean('must_answer')->default(true);
            $table->string('language', 16)->nullable();
            // Encrypted: their email, the last four digits of their phone, and the link's secret to show it to its owner again.
            $table->text('email')->nullable();
            $table->text('last4')->nullable();
            $table->text('secret')->nullable();
            // The lock: wrong digits so far, and until when it takes none.
            $table->unsignedSmallInteger('wrong')->default(0);
            $table->unsignedInteger('pause_until')->default(0);
            $table->index(['agreement_id', 'person']);
        });

        Schema::create('client_agreement_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->constrained()->cascadeOnDelete();
            // The page's first version.
            $table->foreignUlid('agreement_id')->constrained('client_agreements')->cascadeOnDelete();
            $table->unsignedInteger('n');
            $table->unsignedSmallInteger('version');
            // sent | opened | yes | signed | changes | no | …: to count them. The event itself says it too.
            $table->string('what', 24);
            // Encrypted: who pressed what and when, without what they said. A page is read from these alone.
            $table->text('head');
            // Encrypted: the whole event as its exact text (App\Services\Madad\Agreed\Page). Opened only when it still counts.
            $table->mediumText('event');
            $table->char('hash', 64);
            // Through which link it came; empty for the page's owner.
            $table->ulid('link_id')->nullable();
            $table->timestamp('created_at')->nullable();
            // Two presses at the same moment can never both be the next one.
            $table->unique(['agreement_id', 'n']);
            $table->index(['link_id', 'created_at']);
            $table->index(['what', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreement_events');
        Schema::table('client_agreement_links', function (Blueprint $table): void {
            $table->dropIndex(['agreement_id', 'person']);
            $table->dropColumn(['person', 'must_answer', 'language', 'email', 'last4', 'secret', 'wrong', 'pause_until']);
        });
        Schema::table('client_agreements', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'page_state', 'last_event_hash']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many pages after a call a plan gives in a month, and for which calls one was made (App\Services\Madad\PagesAMonth). Only adds:
 * no plan has a limit until somebody sets one in Admin › Plans.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            // For the whole workspace. Empty: no limit.
            $table->unsignedInteger('pages_a_month')->nullable();
        });

        Schema::create('madad_pages_made', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // One for each call, and no key to it on purpose: a call that is deleted gives no page back. Nothing of the call stands here.
            $table->ulid('capture_session_id')->unique();
            // The page that was made of the call last; empty until "Next". From then on it is never given back. No key to it either.
            $table->ulid('page_id')->nullable()->index();
            // With a default of its own: without one an older database moves it with every update (2026_10_27_000003).
            $table->timestamp('made_at')->useCurrent();
            $table->index(['workspace_id', 'made_at']);
            $table->index('made_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('madad_pages_made');
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('pages_a_month');
        });
    }
};

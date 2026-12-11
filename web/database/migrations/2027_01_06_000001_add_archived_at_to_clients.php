<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Contract 2.0.0-ae (UX-09): clients.archived_at, when the person archived the project (with every subproject in it);
 * null for every project until then, so nothing is filled in. Down drops it: the release before shows every project,
 * archived or not, which loses nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clients', 'archived_at')) {
            Schema::table('clients', fn (Blueprint $table) => $table->timestamp('archived_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clients', 'archived_at')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('archived_at'));
        }
    }
};

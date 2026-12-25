<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many pages of a paper may be read for facts: those that were counted, and that the person saw the price of. A long
 * paper and an old one wait for that yes. Empty for a new one that nobody counted yet, and for every call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_fact_sources', fn (Blueprint $table) => $table->unsignedInteger('pages')->nullable()->after('parts'));
    }

    public function down(): void
    {
        Schema::table('client_fact_sources', fn (Blueprint $table) => $table->dropColumn('pages'));
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A long call is read in parts, and each part is paid. How many are read stands with the call, so whatever comes between two
 * of them (no money, a busy provider, a switch, a queue that is behind), the reading goes on after the last one that was paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_fact_sources', fn (Blueprint $table) => $table->unsignedSmallInteger('parts')->default(0)->after('tries'));
    }

    public function down(): void
    {
        Schema::table('client_fact_sources', fn (Blueprint $table) => $table->dropColumn('parts'));
    }
};

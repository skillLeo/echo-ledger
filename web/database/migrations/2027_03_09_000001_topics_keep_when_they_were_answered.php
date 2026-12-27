<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the person last said about a topic what is right: Right, Fix, one of two values, or Not important. A call may be read
 * again when its words got better, and its old facts go with the old words; this stays, so what they said still holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_topics', function (Blueprint $table): void {
            $table->timestamp('answered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_topics', function (Blueprint $table): void {
            $table->dropColumn('answered_at');
        });
    }
};

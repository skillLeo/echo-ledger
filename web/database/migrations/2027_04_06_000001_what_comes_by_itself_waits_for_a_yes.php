<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A recording that came into its project by itself waits (`link_waits`): no share link opens it before the project's maker
 * said yes (`clients.link_yes_at`; App\Services\Sharing\LinkYes). What is in a project already is not marked, so its links
 * open it as before. down() drops the two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->boolean('link_waits')->default(false)->after('filed_by');
        });
        Schema::table('clients', function (Blueprint $table): void {
            $table->timestamp('link_yes_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('link_yes_at');
        });
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->dropColumn('link_waits');
        });
    }
};

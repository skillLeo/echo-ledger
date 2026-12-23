<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A workspace's owner can turn AI apps (the Claude and ChatGPT connector) off for the others in it (Workspace › AI apps).
 * On for every workspace, as before, until an owner turns it off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('ai_apps')->default(true)->after('plan_id');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('ai_apps');
        });
    }
};

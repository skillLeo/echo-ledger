<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The person's own sidebar (contract 2.0.0-cg, "Customizing the sidebar"): what they changed of its order, hidden
 * items, names under the icons and the phone's bottom-bar tabs, and the items already seen, as JSON text the server
 * reads itself (a row it cannot read is answered as the default). The version goes up with every change and stays in
 * its own column, so it outlives a broken row. Null: never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('sidebar')->nullable();
            $table->unsignedInteger('sidebar_version')->default(0);
            $table->timestamp('sidebar_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['sidebar', 'sidebar_version', 'sidebar_updated_at']);
        });
    }
};

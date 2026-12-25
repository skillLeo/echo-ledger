<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A project's look (docs/API.md "Project looks and Overview"): an icon from the fixed list, a colour token and a one-line
 * description, all empty for every project already there (the initials, the colour picked from the name, no
 * description). Rollback takes the three away and keeps the projects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('icon', 40)->nullable();
            $table->string('color_token', 16)->nullable();
            $table->string('description', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn(['icon', 'color_token', 'description']);
        });
    }
};

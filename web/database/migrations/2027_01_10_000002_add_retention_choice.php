<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * STO-A (docs/PLAN_STORAGE.md §1, §6, §7): how long each person keeps recordings.
 * - users.retention_days: the person's "Keep recordings for" (1-3650 days, 0 = Never delete; null = never chose, the
 *   plan's default applies), users.retention_scope: "What to delete" (audio | all; null = audio).
 * - clients.keep_forever: "Keep this project's recordings forever" (null = off).
 * - capture_sessions.restored_at: when it last came back from Trash; retention leaves it alone for 7 days after.
 * - users.retention_shortened_at: when a limit the person did not choose last made their days shorter.
 * - retention_states (new table): per person and workspace, the days retention last applied and when a limit the person
 *   did not choose made them shorter (a downgrade, an admin's change), so a backlog is warned first and moved 3 days on.
 * capture_sessions.audio_deleted_at (audio alone in Trash) belongs to the storage migration of 2027_01_09
 * (App\Services\Storage\AudioBin): this one neither adds nor drops it.
 * - plans.max_retention_days (null = no limit), default_retention_days (0 = never, null = the console's retention),
 *   never_delete_allowed (null = no).
 * Every column is nullable and added only (the new table is the only other change), and nothing is filled in: an empty plan field means today's value (the
 * longest choice: the plan's retention days, never more than the console's retention; the default: the console's
 * retention), so today's behaviour stays exactly as it is until an admin sets a plan's fields. Rollback drops the
 * columns, which is all this wrote.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->add('users', function (Blueprint $table): void {
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->string('retention_scope', 8)->nullable();
        }, ['retention_days', 'retention_scope']);
        $this->add('users', function (Blueprint $table): void {
            $table->timestamp('retention_shortened_at')->nullable();
        }, ['retention_shortened_at']);
        $this->add('clients', function (Blueprint $table): void {
            $table->boolean('keep_forever')->nullable();
        }, ['keep_forever']);
        $this->add('capture_sessions', function (Blueprint $table): void {
            $table->timestamp('restored_at')->nullable();
        }, ['restored_at']);
        if (! Schema::hasTable('retention_states')) {
            Schema::create('retention_states', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedSmallInteger('days')->nullable();
                $table->unsignedSmallInteger('choice')->nullable();
                $table->timestamp('shortened_at')->nullable();
                $table->timestamps();
                $table->unique(['workspace_id', 'user_id']);
            });
        }
        $this->add('plans', function (Blueprint $table): void {
            $table->unsignedSmallInteger('max_retention_days')->nullable();
            $table->unsignedSmallInteger('default_retention_days')->nullable();
            $table->boolean('never_delete_allowed')->nullable();
        }, ['max_retention_days', 'default_retention_days', 'never_delete_allowed']);
    }

    public function down(): void
    {
        $this->drop('plans', ['max_retention_days', 'default_retention_days', 'never_delete_allowed']);
        Schema::dropIfExists('retention_states');
        $this->drop('capture_sessions', ['restored_at']);
        $this->drop('clients', ['keep_forever']);
        $this->drop('users', ['retention_days', 'retention_scope', 'retention_shortened_at']);
    }

    /** @param list<string> $names */
    private function add(string $table, Closure $columns, array $names): void
    {
        if (! Schema::hasColumn($table, $names[0])) {
            Schema::table($table, $columns);
        }
    }

    /** @param list<string> $columns */
    private function drop(string $table, array $columns): void
    {
        $present = array_values(array_filter($columns, fn (string $c): bool => Schema::hasColumn($table, $c)));
        if ($present !== []) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($present));
        }
    }
};

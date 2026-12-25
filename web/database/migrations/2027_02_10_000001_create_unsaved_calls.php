<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Calls read without saving (App\Services\UnsavedCalls): one row while such a call runs, so its captions can start. It
 * holds no name, title, contact, project or word, and it is no recording: the Library, Trash, search, the console and
 * storage never see it. The row goes when the call ends, 4 hours after its start at the latest, and with its device,
 * person or workspace.
 *
 * What stays of such a call for 30 days is its mark: a code that can only be compared, and the day it goes. An app that
 * crashed during the call and sends it as a recording later is refused by it. It names no person, device or call.
 *
 * Adds two tables and changes nothing else; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unsaved_calls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('device_id')->constrained()->cascadeOnDelete();
            $table->string('client_ref', 64);
            $table->string('language', 16)->nullable();
            // Nullable, so an old MySQL never fills or updates it by itself.
            $table->timestamp('started_at')->nullable()->index();
            $table->unique(['device_id', 'client_ref']);
        });
        Schema::create('unsaved_call_marks', function (Blueprint $table): void {
            $table->char('mark', 64)->primary();
            $table->date('forget_on')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unsaved_call_marks');
        Schema::dropIfExists('unsaved_calls');
    }
};

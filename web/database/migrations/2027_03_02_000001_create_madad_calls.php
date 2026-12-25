<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row for each captioned call that got a ticket (App\Services\Madad\CallTicket): how many tickets it got, the file
 * chosen for it, and what is held back for it of the person's month. Ids and numbers only. It goes with its recording,
 * its person and its workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('madad_calls', function (Blueprint $table): void {
            $table->foreignUlid('capture_session_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The number of its newest ticket: the relay takes the highest and refuses an older one.
            $table->unsignedInteger('tickets')->default(0);
            // What that ticket allows, by name.
            $table->json('rights')->nullable();
            // The file chosen for the call, and which choice it is: another file is another number.
            $table->foreignUlid('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->unsignedInteger('file_version')->default(0);
            // US cents held back while the call may still spend them. What it did spend is in the usage ledger, which stays.
            $table->unsignedInteger('held_cents')->default(0);
            $table->timestamp('ticket_ends_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('madad_calls');
    }
};

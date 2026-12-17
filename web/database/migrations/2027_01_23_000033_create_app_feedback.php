<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PR-H09: what people write with "Send feedback" in the apps (POST /api/v1/feedback) and the console's account menu:
 * an idea, a problem or anything else, with the platform and app version it came from. The words are encrypted
 * (App\Models\AppFeedback). Staff read them on Admin › Feedback, mark them read or delete them; each goes at once with
 * its person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_feedback', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('device_id')->nullable()->constrained()->nullOnDelete();
            // The device's platform (android | windows | macos | …), or web for the console.
            $table->string('platform', 16);
            $table->string('app_version', 40)->nullable();
            // idea | problem | other
            $table->string('kind', 16);
            $table->text('message');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_feedback');
    }
};

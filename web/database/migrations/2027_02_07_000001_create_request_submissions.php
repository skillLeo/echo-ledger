<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Request messages (docs/API.md "Request messages", since 2.0.0-cc): a request link's page sends a message with voice
 * notes, screenshots and files as one submission. A link gains its message and voice-note limits and whether the
 * sender's name and email are required; a send (its token, after the anti-bot check) holds the uploads until its
 * submission is made; an upload remembers its part, its send and its submission, and keeps its file while it is
 * nobody's project file. Recordings and project files point back to their submission without a foreign key, so the
 * two large tables only gain a column and an index. Rollback drops what this added; what was received stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_links', function (Blueprint $table): void {
            $table->unsignedInteger('message_max_chars')->default(20000);
            $table->unsignedTinyInteger('voice_note_max_minutes')->default(30);
            $table->boolean('name_required')->default(false);
            $table->boolean('email_required')->default(false);
            $table->unsignedInteger('submissions')->default(0);
        });

        Schema::create('request_sends', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_link_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['request_link_id', 'created_at']);
        });

        Schema::create('request_submissions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_link_id')->constrained()->cascadeOnDelete();
            // One submission per send: a send sent again gets the first answer.
            $table->foreignUlid('request_send_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // The link's maker, who sees and changes it.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->nullable()->constrained('clients')->nullOnDelete();
            // A stranger's words, encrypted at rest (casts) like a project file's text.
            $table->text('sender_name')->nullable();
            $table->text('sender_email')->nullable();
            $table->longText('message_html')->nullable();
            $table->longText('message_text')->nullable();
            $table->unsignedInteger('message_chars')->default(0);
            // The message as a text file in the project's Files, while it is in a project.
            $table->foreignUlid('message_file_id')->nullable()->constrained('client_files')->nullOnDelete();
            $table->timestamp('message_removed_at')->nullable();
            $table->unsignedSmallInteger('voice_notes')->default(0);
            $table->unsignedSmallInteger('recordings')->default(0);
            $table->unsignedSmallInteger('screenshots')->default(0);
            $table->unsignedSmallInteger('files')->default(0);
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'created_at']);
            $table->index(['client_id', 'created_at']);
            $table->index(['request_link_id', 'created_at']);
        });

        Schema::table('request_uploads', function (Blueprint $table): void {
            $table->foreignUlid('request_send_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('request_submission_id')->nullable()->constrained()->nullOnDelete();
            // voice_note | screenshot; null: a recording (sound or video) or a file.
            $table->string('part', 12)->nullable();
            // The encrypted file while it waits for its send, and while it is in no project (RecordingCipher).
            $table->string('path')->nullable();
            $table->string('mime', 100)->nullable();
            // Taken out of the project to Trash: erased after 7 days unless put back.
            $table->timestamp('removed_at')->nullable();
        });

        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->ulid('request_submission_id')->nullable()->index();
        });

        Schema::table('client_files', function (Blueprint $table): void {
            $table->ulid('request_submission_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('client_files', function (Blueprint $table): void {
            $table->dropIndex(['request_submission_id']);
            $table->dropColumn('request_submission_id');
        });
        Schema::table('capture_sessions', function (Blueprint $table): void {
            $table->dropIndex(['request_submission_id']);
            $table->dropColumn('request_submission_id');
        });
        Schema::table('request_uploads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('request_submission_id');
            $table->dropConstrainedForeignId('request_send_id');
            $table->dropColumn(['part', 'path', 'mime', 'removed_at']);
        });
        Schema::dropIfExists('request_submissions');
        Schema::dropIfExists('request_sends');
        Schema::table('request_links', function (Blueprint $table): void {
            $table->dropColumn(['message_max_chars', 'voice_note_max_minutes', 'name_required', 'email_required', 'submissions']);
        });
    }
};

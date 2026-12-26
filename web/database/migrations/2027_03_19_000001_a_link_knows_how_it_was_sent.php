<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the link of one person to a page after a call went out (docs/MADAD_API.md, AG-06). Only adds columns, all of them empty or
 * as before for the links that are there. No phone number: its last four digits stand there already, and a mark tells one number from another.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_agreement_links', function (Blueprint $table): void {
            // Off: the page never asks for the last four digits.
            $table->boolean('locks')->default(true);
            // Which number WhatsApp opened with, as a mark only this server can make: another number later is another person's.
            $table->string('phone_mark', 64)->nullable();
            // whatsapp | email | link; null: made by something else than Send.
            $table->string('sent_by', 12)->nullable();
            // The owner says that they pressed Send in WhatsApp. We cannot know it.
            $table->timestamp('said_sent_at')->nullable();
            // The mail server refused the email with it.
            $table->timestamp('mail_failed_at')->nullable();
            // The bell asked "Did you press Send in WhatsApp?", and later "Send a friendly reminder?": once for each message.
            $table->timestamp('press_asked_at')->nullable();
            $table->timestamp('reminder_asked_at')->nullable();
            $table->unsignedTinyInteger('reminders')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('client_agreement_links', function (Blueprint $table): void {
            $table->dropColumn(['locks', 'phone_mark', 'sent_by', 'said_sent_at', 'mail_failed_at', 'press_asked_at', 'reminder_asked_at', 'reminders']);
        });
    }
};

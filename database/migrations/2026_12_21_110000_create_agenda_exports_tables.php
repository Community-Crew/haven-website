<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly and monthly agenda exports: a poster PDF, a square image and a
 * ready-made text for the residents' WhatsApp group. An export says what
 * goes in (agendas, organisations) and who gets it mailed; every period it
 * produces one run with the generated files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agenda_exports', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('period', 16); // week | month
            $table->string('locale', 5)->default('nl');
            $table->json('agenda_ids')->nullable();
            $table->json('organisation_ids')->nullable();
            $table->json('recipients')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('agenda_export_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agenda_export_id')->constrained()->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('item_count')->default(0);
            $table->string('pdf_path')->nullable();
            $table->string('image_path')->nullable();
            $table->text('text')->nullable();
            $table->timestamp('mailed_at')->nullable();
            $table->timestamps();

            $table->unique(['agenda_export_id', 'period_start']);
        });

        Schema::table('users', function (Blueprint $table) {
            // The secret in someone's personal calendar link: kept (encrypted)
            // so the app can show the link again, looked up by its hash.
            $table->text('calendar_token')->nullable();
            $table->string('calendar_token_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['calendar_token_hash']);
            $table->dropColumn(['calendar_token', 'calendar_token_hash']);
        });
        Schema::dropIfExists('agenda_export_runs');
        Schema::dropIfExists('agenda_exports');
    }
};

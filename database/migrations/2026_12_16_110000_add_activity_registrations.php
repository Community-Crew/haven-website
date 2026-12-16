<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->boolean('registration_enabled')->default(false);
            $table->string('registration_audience')->default('residents');
            // Null: no limit.
            $table->unsignedInteger('capacity')->nullable();
            // Null: open until the activity starts.
            $table->timestamp('registration_deadline')->nullable();
            // Questions asked on signing up: [{id, label, type, options, required}].
            $table->json('registration_questions')->nullable();
        });

        Schema::create('agenda_item_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agenda_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status');
            // When they (last) signed up. The waiting list goes by id, which
            // is also in order of signing up: signing up again after
            // cancelling makes a new row.
            $table->timestamp('queued_at');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            // Encrypted, keyed by question id. Wiped 30 days after the
            // activity (app:purge-activity-answers): they can be health
            // data, like a diet or an allergy.
            $table->text('answers')->nullable();
            $table->timestamps();

            // One live row per person: a cancelled one is replaced on signing up again.
            $table->unique(['agenda_item_id', 'user_id']);
            $table->index(['agenda_item_id', 'status', 'queued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agenda_item_registrations');

        Schema::table('agenda_items', function (Blueprint $table) {
            $table->dropColumn(['registration_enabled', 'registration_audience', 'capacity', 'registration_deadline', 'registration_questions']);
        });
    }
};

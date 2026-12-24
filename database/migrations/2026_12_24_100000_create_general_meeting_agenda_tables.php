<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A general meeting's agenda, and the votes on it: every ballot (a first
 * vote, a revote, an election round) with who could vote at that moment
 * and the result, per-member votes for a roll call, and the choices in
 * votes sent in advance by mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_meetings', function (Blueprint $table) {
            // Members see the agenda in the app from then on.
            $table->dateTime('agenda_published_at')->nullable()->after('advance_voting_email');
        });

        Schema::create('general_meeting_agenda_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('general_meeting_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('type');
            // Art. 19.3: the second meeting on a statute change decides
            // without the two-thirds attendance.
            $table->boolean('is_second_meeting')->default(false);
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->timestamps();
        });

        Schema::create('general_meeting_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agenda_item_id')->constrained('general_meeting_agenda_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('general_meeting_ballots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agenda_item_id')->constrained('general_meeting_agenda_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('round');
            $table->string('method');
            // Election rounds: who's on the ballot.
            $table->json('candidate_ids')->nullable();
            // Who could vote when the ballot opened.
            $table->unsignedInteger('eligible_votes');
            $table->unsignedInteger('present_members');
            $table->unsignedInteger('represented_members');
            $table->unsignedInteger('members_total');
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            // In the room (votes by mail are added on top, from the choices).
            $table->unsignedInteger('room_for')->nullable();
            $table->unsignedInteger('room_against')->nullable();
            $table->unsignedInteger('room_blank')->nullable();
            $table->unsignedInteger('room_invalid')->nullable();
            $table->json('room_candidate_votes')->nullable();
            $table->string('outcome')->nullable();
            $table->foreignId('elected_candidate_id')->nullable()->constrained('general_meeting_candidates')->nullOnDelete();
            $table->foreignId('eliminated_candidate_id')->nullable()->constrained('general_meeting_candidates')->nullOnDelete();
            $table->boolean('decided_by_lot')->default(false);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['agenda_item_id', 'round']);
        });

        // A roll call (hoofdelijke stemming): what each member voted, and
        // for whom when it's a proxy.
        Schema::create('general_meeting_ballot_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ballot_id')->constrained('general_meeting_ballots')->cascadeOnDelete();
            $table->foreignId('voter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('on_behalf_of_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('choice')->nullable();
            $table->foreignId('candidate_id')->nullable()->constrained('general_meeting_candidates')->cascadeOnDelete();
            $table->timestamps();
        });

        // What a mail with votes says per agenda item.
        Schema::create('general_meeting_advance_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advance_vote_id')->constrained('general_meeting_advance_votes')->cascadeOnDelete();
            $table->foreignId('agenda_item_id')->constrained('general_meeting_agenda_items')->cascadeOnDelete();
            $table->string('choice')->nullable();
            $table->foreignId('candidate_id')->nullable()->constrained('general_meeting_candidates')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['advance_vote_id', 'agenda_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('general_meeting_advance_choices');
        Schema::dropIfExists('general_meeting_ballot_votes');
        Schema::dropIfExists('general_meeting_ballots');
        Schema::dropIfExists('general_meeting_candidates');
        Schema::dropIfExists('general_meeting_agenda_items');

        Schema::table('general_meetings', function (Blueprint $table) {
            $table->dropColumn('agenda_published_at');
        });
    }
};

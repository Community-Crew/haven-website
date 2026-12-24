<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voting through the app (statutes art. 15.5): the board opens it with the
 * invitation, with its conditions and a stream to follow the meeting, and
 * members vote on a ballot in the app - in the room or from home. A secret
 * ballot keeps who voted apart from what was voted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_meetings', function (Blueprint $table) {
            $table->boolean('electronic_voting_open')->default(false)->after('advance_voting_email');
            $table->text('electronic_voting_conditions')->nullable()->after('electronic_voting_open');
            $table->string('electronic_stream_url')->nullable()->after('electronic_voting_conditions');
        });

        Schema::table('general_meeting_attendances', function (Blueprint $table) {
            // Taking part from elsewhere through the app (art. 15.5).
            $table->boolean('is_remote')->default(false)->after('capacity');
        });

        Schema::table('general_meeting_ballots', function (Blueprint $table) {
            $table->boolean('is_secret')->default(false)->after('method');
            // Who could vote (own vote, or a proxy) when it opened, for a
            // roll call or a vote in the app.
            $table->json('slots')->nullable()->after('candidate_ids');
        });

        Schema::table('general_meeting_ballot_votes', function (Blueprint $table) {
            // Null in a secret ballot: who voted is in the participations.
            $table->foreignId('voter_id')->nullable()->change();
            $table->string('source')->default('roll_call')->after('ballot_id');
        });

        Schema::create('general_meeting_ballot_participations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ballot_id')->constrained('general_meeting_ballots')->cascadeOnDelete();
            // "<voter id>" or "<voter id>:<grantor id>", as in the ballot's slots.
            $table->string('slot');
            $table->foreignId('voter_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['ballot_id', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('general_meeting_ballot_participations');

        Schema::table('general_meeting_ballot_votes', function (Blueprint $table) {
            $table->dropColumn('source');
        });

        Schema::table('general_meeting_ballots', function (Blueprint $table) {
            $table->dropColumn(['is_secret', 'slots']);
        });

        Schema::table('general_meeting_attendances', function (Blueprint $table) {
            $table->dropColumn('is_remote');
        });

        Schema::table('general_meetings', function (Blueprint $table) {
            $table->dropColumn(['electronic_voting_open', 'electronic_voting_conditions', 'electronic_stream_url']);
        });
    }
};

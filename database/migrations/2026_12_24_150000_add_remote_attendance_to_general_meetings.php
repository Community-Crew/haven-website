<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Taking part online (art. 15.5) as its own choice per meeting: voting in
 * the app can be for the room only, with following and voting from home
 * there for when the meeting can't (all) be in one room.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_meetings', function (Blueprint $table) {
            $table->boolean('remote_attendance_open')->default(false)->after('electronic_voting_conditions');
        });

        // Meetings that already had voting in the app had online with it.
        DB::table('general_meetings')->where('electronic_voting_open', true)->update(['remote_attendance_open' => true]);
    }

    public function down(): void
    {
        Schema::table('general_meetings', function (Blueprint $table) {
            $table->dropColumn('remote_attendance_open');
        });
    }
};

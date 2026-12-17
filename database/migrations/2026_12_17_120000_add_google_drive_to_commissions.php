<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('google_drive_id')->nullable()->after('nda_text');
        });

        Schema::table('board_positions', function (Blueprint $table) {
            $table->string('drive_role', 20)->nullable()->after('nda_text');
            $table->string('google_group_email')->nullable()->unique()->after('drive_role');
            $table->string('google_drive_permission_id')->nullable()->after('google_group_email');
        });

        // The default commission positions get a sensible starting point;
        // nothing reaches Google until a commission has a drive.
        $commissions = DB::table('organisations')->where('is_commission', true)->pluck('id');

        DB::table('board_positions')->whereIn('organisation_id', $commissions)->where('name', 'Voorzitter')->update(['drive_role' => 'fileOrganizer']);
        DB::table('board_positions')->whereIn('organisation_id', $commissions)->where('name', 'Lid')->update(['drive_role' => 'writer']);
    }

    public function down(): void
    {
        Schema::table('board_positions', function (Blueprint $table) {
            $table->dropUnique(['google_group_email']);
            $table->dropColumn(['drive_role', 'google_group_email', 'google_drive_permission_id']);
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('google_drive_id');
        });
    }
};

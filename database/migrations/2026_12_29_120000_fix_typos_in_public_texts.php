<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two typing errors in texts admins entered. Not through the admin panel or
 * the model: saving the privacy policy there changes its updated_at, and
 * then every resident has to accept it again (see
 * User::hasAcceptedCurrentPrivacyPolicy()).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('board_positions')
            ->where('name', 'Comissioner of Digitital Affairs')
            ->update(['name' => 'Commissioner of Digital Affairs']);

        DB::table('privacy_policies')
            ->where('content_en', 'like', '%is a association%')
            ->update(['content_en' => DB::raw("replace(content_en, 'is a association', 'is an association')")]);
    }

    public function down(): void
    {
        // Nobody wants the typing errors back.
    }
};

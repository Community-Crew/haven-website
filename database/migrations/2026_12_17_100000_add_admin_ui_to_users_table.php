<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which look an admin picked for the admin panel (see AdminUi): the stock
 * Filament layout or the denser one. Per person, so trying the new one out
 * doesn't change anything for the rest of the board.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('admin_ui', 16)->default('classic');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('admin_ui');
        });
    }
};

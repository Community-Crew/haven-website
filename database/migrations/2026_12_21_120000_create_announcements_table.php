<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * General announcements from the board ("lift Pollux out of order",
 * "Christmas drinks on the 23rd"): shown at the top of the agenda in the
 * app and of the agenda exports for the days they run. English is
 * optional; without it the Dutch text is used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('title_en')->nullable();
            $table->text('body_en')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('in_app')->default(true);
            $table->boolean('in_exports')->default(true);
            $table->timestamps();

            $table->index(['starts_on', 'ends_on']);
        });

        Schema::table('agenda_exports', function (Blueprint $table) {
            $table->boolean('include_announcements')->default(true)->after('recipients');
        });
    }

    public function down(): void
    {
        Schema::table('agenda_exports', function (Blueprint $table) {
            $table->dropColumn('include_announcements');
        });
        Schema::dropIfExists('announcements');
    }
};

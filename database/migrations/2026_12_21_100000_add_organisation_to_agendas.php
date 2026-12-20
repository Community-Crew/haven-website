<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An agenda can belong to an organisation. Planners limited to their own
 * organisations (café Meteor) may only put activities in those agendas;
 * agendas without an owner are for Haven's own planners. Agendas that
 * share a slug with an organisation (meteor, vestide) start out as theirs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agendas', function (Blueprint $table) {
            $table->foreignId('organisation_id')->nullable()->after('public')->constrained()->nullOnDelete();
        });

        DB::table('organisations')->select('id', 'slug')->get()->each(fn ($organisation) => DB::table('agendas')
            ->where('slug', $organisation->slug)
            ->whereNull('organisation_id')
            ->update(['organisation_id' => $organisation->id]));
    }

    public function down(): void
    {
        Schema::table('agendas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organisation_id');
        });
    }
};

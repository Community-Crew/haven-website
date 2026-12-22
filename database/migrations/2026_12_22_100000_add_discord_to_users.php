<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Discord account a resident or member linked, so the Haven bot can let
 * them into the server and keep their roles in line with their status. See
 * DiscordService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('discord_id')->nullable()->unique()->after('phone_verified_at');
            $table->string('discord_username')->nullable()->after('discord_id');
            $table->timestamp('discord_linked_at')->nullable()->after('discord_username');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['discord_id']);
            $table->dropColumn(['discord_id', 'discord_username', 'discord_linked_at']);
        });
    }
};

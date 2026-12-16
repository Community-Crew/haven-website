<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The member card becomes the Haven pass: one per person, for residents as
 * well as members, so the secret moves from the membership to the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Encrypted TOTP secret behind the pass's changing code.
            $table->text('pass_secret')->nullable();
            // Set once the pass exists at Google, so changes are only pushed then.
            $table->timestamp('google_wallet_issued_at')->nullable();
        });

        // Same app key, same encryption: the ciphertext can move as is, so
        // cards already on phones keep their secret (and old HAVEN1 codes
        // keep scanning).
        DB::table('memberships')
            ->whereNotNull('card_secret')
            ->whereIn('status', ['active', 'suspended'])
            ->get(['user_id', 'card_secret'])
            ->each(fn ($membership) => DB::table('users')
                ->where('id', $membership->user_id)
                ->whereNull('pass_secret')
                ->update(['pass_secret' => $membership->card_secret]));

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn(['card_secret', 'google_wallet_issued_at']);
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->text('card_secret')->nullable();
            $table->timestamp('google_wallet_issued_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pass_secret', 'google_wallet_issued_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            // Given out when a membership first becomes active, never reused.
            $table->unsignedInteger('member_number')->nullable()->unique();
            // Encrypted TOTP secret behind the card's changing code, see MemberCard.
            $table->text('card_secret')->nullable();
            // Set once the pass exists at Google, so changes are only pushed then.
            $table->timestamp('google_wallet_issued_at')->nullable();
        });

        // Existing members get numbers in the order they joined. Their secret
        // is created the first time the card is opened.
        $number = 0;

        DB::table('memberships')
            ->whereIn('status', ['active', 'suspended'])
            ->orderBy('joined_at')
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use (&$number) {
                DB::table('memberships')->where('id', $id)->update(['member_number' => ++$number]);
            });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropUnique(['member_number']);
            $table->dropColumn(['member_number', 'card_secret', 'google_wallet_issued_at']);
        });
    }
};

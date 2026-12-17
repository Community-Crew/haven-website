<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phone numbers are encrypted, so the database can't compare them. A keyed
 * hash next to each one lets admins spot a number used on several accounts
 * and look someone up by number (see User::hashPhone()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_hash', 64)->nullable()->index()->after('phone_verified_at');
        });

        DB::table('users')->whereNotNull('phone')->orderBy('id')->each(function (object $row) {
            try {
                $phone = Crypt::decryptString($row->phone);
            } catch (Throwable) {
                return;
            }

            DB::table('users')->where('id', $row->id)->update(['phone_hash' => User::hashPhone($phone)]);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('phone_hash');
        });
    }
};

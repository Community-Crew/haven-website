<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_email')->nullable()->unique()->after('email');
            // Only accounts Haven made are suspended by Haven - never one
            // an admin linked by hand (their own, say).
            $table->boolean('google_account_managed')->default(false)->after('google_email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_email']);
            $table->dropColumn(['google_email', 'google_account_managed']);
        });
    }
};

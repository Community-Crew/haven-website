<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A resident subletting their unit (allowed by Vestide). The resident
 * creating the sublet - or the board, with their OK - is the approval; its
 * code is how the subletter gets an account for that unit. See
 * App\Models\Sublet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sublets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resident_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subletter_id')->nullable()->constrained('users')->nullOnDelete();
            // Set when the board created it on the resident's behalf (after
            // getting their OK); null when the resident made it in the app.
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('code')->unique();
            $table->date('starts_on');
            // Last day of the sublet, inclusive.
            $table->date('ends_on');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason')->nullable();
            $table->timestamps();

            $table->index(['ended_at', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sublets');
    }
};

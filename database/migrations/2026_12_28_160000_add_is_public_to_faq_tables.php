<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which part of the FAQ everyone can read, and which only residents. What is
 * already there stays public, as it always was: app versions from before
 * this only read the public FAQ.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['faq_categories', 'faq_questions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('is_public')->default(true);
            });
        }
    }

    public function down(): void
    {
        foreach (['faq_categories', 'faq_questions'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('is_public');
            });
        }
    }
};

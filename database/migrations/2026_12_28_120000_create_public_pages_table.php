<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pages of the public website, built from blocks in Filament. Same language
 * split as the FAQ: the plain column is Dutch, the `_en` one an optional
 * English translation the site falls back from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->string('title_en')->nullable();
            // One or two sentences, shown under the title.
            $table->string('summary')->nullable();
            $table->string('summary_en')->nullable();
            // A list of {type, data} - see App\Support\PublicPageBlocks.
            $table->json('blocks');
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Addresses a page used to have, so shared links keep working.
        Schema::create('public_page_redirects', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->foreignId('public_page_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_page_redirects');
        Schema::dropIfExists('public_pages');
    }
};

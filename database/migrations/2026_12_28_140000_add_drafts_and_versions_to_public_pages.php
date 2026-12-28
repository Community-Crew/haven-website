<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Working on a public page without visitors seeing it yet, publishing it at
 * a set time, and going back to an earlier version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_pages', function (Blueprint $table) {
            // Null: as soon as is_published is on.
            $table->timestamp('publish_at')->nullable()->after('is_published');
            // The edit form's fields as last saved as a draft.
            $table->json('draft')->nullable()->after('blocks');
        });

        Schema::create('public_page_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('public_page_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // PublicPage::CONTENT_FIELDS as they were.
            $table->json('content');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_page_versions');
        Schema::table('public_pages', function (Blueprint $table) {
            $table->dropColumn(['publish_at', 'draft']);
        });
    }
};

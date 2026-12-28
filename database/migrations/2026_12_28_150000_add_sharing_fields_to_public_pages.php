<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a public page looks in search results and when its link is shared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_pages', function (Blueprint $table) {
            // Null: the page's own title.
            $table->string('seo_title')->nullable()->after('summary_en');
            $table->string('seo_title_en')->nullable()->after('seo_title');
            // Path of a Media file, like the images in the blocks.
            $table->string('share_image')->nullable()->after('seo_title_en');
        });
    }

    public function down(): void
    {
        Schema::table('public_pages', function (Blueprint $table) {
            $table->dropColumn(['seo_title', 'seo_title_en', 'share_image']);
        });
    }
};

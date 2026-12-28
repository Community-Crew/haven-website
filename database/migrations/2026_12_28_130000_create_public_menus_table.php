<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The public website's menus, and which page is its home page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('public_pages', function (Blueprint $table) {
            // At most one - see PublicPage::booted().
            $table->boolean('is_home')->default(false)->after('is_published');
        });

        // Single row, like privacy_policies. Each menu is a list of
        // {page_id, url, label, label_en, children} - see PublicMenu.
        Schema::create('public_menus', function (Blueprint $table) {
            $table->id();
            $table->json('header')->nullable();
            $table->json('footer')->nullable();
            $table->timestamps();
        });

        DB::table('public_menus')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('public_menus');
        Schema::table('public_pages', function (Blueprint $table) {
            $table->dropColumn('is_home');
        });
    }
};

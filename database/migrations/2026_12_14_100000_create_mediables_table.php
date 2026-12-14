<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves Media ownership from a single mediable_* morph on the media row onto
 * a pivot table, so one file can be used by any number of records (e.g. the
 * same photo as the cover of a room and of an agenda item) instead of being
 * stolen from whichever record had it last.
 *
 * The pivot's `collection` is the role the file plays for *that* record
 * (a cover, a gallery, rich-text attachments, ...). media.collection stays as
 * the slot the file was originally uploaded through - it decides its storage
 * directory and whether it's a private resident upload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mediables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->morphs('mediable');
            $table->string('collection');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['media_id', 'mediable_type', 'mediable_id', 'collection']);
            $table->index(['mediable_type', 'mediable_id', 'collection']);
        });

        $now = now();

        DB::table('media')
            ->whereNotNull('mediable_type')
            ->whereNotNull('mediable_id')
            ->orderBy('id')
            ->each(function (object $media) use ($now) {
                DB::table('mediables')->insert([
                    'media_id' => $media->id,
                    'mediable_type' => $media->mediable_type,
                    'mediable_id' => $media->mediable_id,
                    // Rich-text embeds were told apart from covers only by
                    // not being in the cover collection; they now get an
                    // explicit role of their own (HasMediaAttachments).
                    'collection' => $media->collection === 'agenda-items'
                        ? 'attachments'
                        : ($media->collection ?? 'default'),
                    'position' => 0,
                    'created_at' => $media->created_at ?? $now,
                    'updated_at' => $now,
                ]);
            });

        Schema::table('media', function (Blueprint $table) {
            $table->dropMorphs('mediable');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->nullableMorphs('mediable');
        });

        // A file can only point back at one record again - keep its oldest link.
        DB::table('mediables')
            ->orderByDesc('id')
            ->each(function (object $link) {
                DB::table('media')->where('id', $link->media_id)->update([
                    'mediable_type' => $link->mediable_type,
                    'mediable_id' => $link->mediable_id,
                ]);
            });

        Schema::dropIfExists('mediables');
    }
};

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One use of a Media file by a record: "this file is record X's <collection>"
 * (its cover, one of its gallery photos, embedded in its rich text, ...).
 * A file can have any number of these - see HasMedia.
 */
class Mediable extends MorphPivot
{
    protected $table = 'mediables';

    public $incrementing = true;

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function mediable(): MorphTo
    {
        return $this->morphTo();
    }
}

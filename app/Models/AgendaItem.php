<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasCoverMedia;
use App\Traits\HasMediaAttachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class AgendaItem extends Model
{
    use Auditable, HasCoverMedia, HasMediaAttachments, HasSlug, softDeletes;

    public $timestamps = true;

    protected $fillable = [
        'title',
        'description',
        'short_description',
        'image_path',
        'slug',
        'start_date',
        'end_date',
        'user_id',
        'organisation_id',
        'agenda_id',
    ];

    /**
     * Rich-text columns scanned by HasMediaAttachments to keep this record's
     * "attachments" media links in sync with the files it embeds.
     */
    protected array $mediaAttachmentColumns = ['description'];

    /**
     * Media collection name for this model's cover image - see HasCoverMedia
     * and MediaCoverPicker.
     */
    protected string $coverMediaCollection = 'agenda-items-cover';

    protected $appends = ['image_url'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function agenda(): BelongsTo
    {
        return $this->belongsTo(Agenda::class);
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('title')
            ->saveSlugsTo('slug');
    }
}

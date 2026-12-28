<?php

namespace App\Models;

use App\Support\PublicPageBlocks;
use App\Traits\Auditable;
use App\Traits\HasMediaAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

/**
 * A page of the public website, served through GET /api/v1/pages.
 */
class PublicPage extends Model
{
    use Auditable, HasMediaAttachments;
    use HasSlug {
        otherRecordExistsWithSlug as otherPageHasSlug;
    }

    /**
     * First path segments the frontend, the API or the web server uses
     * itself. A page there could never be opened.
     */
    public const RESERVED_SLUGS = ['api', 'assets', 'dashboard', 'page-preview', 'pages', 'privacy-policy', 'silent-check-sso', 'sitemap', 'up'];

    protected $fillable = [
        'slug',
        'title',
        'title_en',
        'summary',
        'summary_en',
        'blocks',
        'is_published',
        'is_home',
        'sort_order',
    ];

    protected $attributes = [
        'blocks' => '[]',
    ];

    protected $casts = [
        'blocks' => 'array',
        'is_published' => 'boolean',
        'is_home' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(function (PublicPage $page) {
            if ($page->is_home) {
                static::query()->whereKeyNot($page->id)->where('is_home', true)->update(['is_home' => false]);
            }
        });

        static::saved(function (PublicPage $page) {
            if (! $page->wasRecentlyCreated && ! $page->wasChanged('slug')) {
                return;
            }

            // A page in use beats an old address.
            PublicPageRedirect::query()->where('slug', $page->slug)->delete();

            if ($page->wasChanged('slug')) {
                PublicPageRedirect::query()->updateOrCreate(
                    ['slug' => $page->getPrevious()['slug']],
                    ['public_page_id' => $page->id],
                );
            }
        });
    }

    public function redirects(): HasMany
    {
        return $this->hasMany(PublicPageRedirect::class);
    }

    /**
     * Its address on the website.
     */
    public function path(): string
    {
        return $this->is_home ? '/' : "/{$this->slug}";
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    /**
     * The published page at this address, or the one that used to be there.
     */
    public static function findPublished(string $slug): ?self
    {
        return static::query()->published()->where('slug', $slug)->first()
            ?? static::query()->published()->whereHas('redirects', fn (Builder $query) => $query->where('slug', $slug))->first();
    }

    /**
     * Links the images in the blocks to this page, so
     * app:cleanup-unused-media keeps them - see HasMediaAttachments.
     */
    public function syncMediaAttachments(): void
    {
        $this->syncMediaCollection(self::MEDIA_ATTACHMENTS_COLLECTION, PublicPageBlocks::mediaIds($this->blocks ?? []));
    }

    /**
     * Only made from the title when left empty on creation: a page's address
     * is linked to from elsewhere, so a new title must not change it.
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('title')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /**
     * A page called "Dashboard" gets dashboard-1, like a taken address would.
     */
    protected function otherRecordExistsWithSlug(string $slug): bool
    {
        return in_array($slug, self::RESERVED_SLUGS, true) || $this->otherPageHasSlug($slug);
    }
}

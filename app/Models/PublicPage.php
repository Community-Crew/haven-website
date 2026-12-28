<?php

namespace App\Models;

use App\Support\PublicPageBlocks;
use App\Traits\Auditable;
use App\Traits\HasMediaAttachments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\URL;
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
    public const RESERVED_SLUGS = ['api', 'assets', 'dashboard', 'faq', 'page-preview', 'pages', 'privacy-policy', 'silent-check-sso', 'sitemap', 'up'];

    /**
     * What visitors read: kept in every version, unlike the address and the
     * publishing settings.
     */
    public const CONTENT_FIELDS = ['title', 'title_en', 'summary', 'summary_en', 'seo_title', 'seo_title_en', 'share_image', 'blocks'];

    public const KEEP_VERSIONS = 20;

    protected $fillable = [
        'slug',
        'title',
        'title_en',
        'summary',
        'summary_en',
        'seo_title',
        'seo_title_en',
        'share_image',
        'blocks',
        'draft',
        'is_published',
        'publish_at',
        'is_home',
        'sort_order',
    ];

    protected $attributes = [
        'blocks' => '[]',
    ];

    protected $casts = [
        'blocks' => 'array',
        'draft' => 'array',
        'is_published' => 'boolean',
        'publish_at' => 'datetime',
        'is_home' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::created(fn (PublicPage $page) => $page->recordVersion());

        static::updated(function (PublicPage $page) {
            if ($page->wasChanged(self::CONTENT_FIELDS)) {
                $page->recordVersion();
            }
        });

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

    /**
     * Newest first; the first is the content as it is now.
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PublicPageVersion::class)->latest('id');
    }

    protected function recordVersion(): void
    {
        $this->versions()->create(['user_id' => auth()->id(), 'content' => $this->only(self::CONTENT_FIELDS)]);

        $this->versions()->whereNotIn('id', $this->versions()->limit(self::KEEP_VERSIONS)->pluck('id'))->delete();
    }

    public function restoreAsDraft(PublicPageVersion $version): void
    {
        $this->update(['draft' => [
            ...$this->only(['slug', 'is_published', 'publish_at', 'is_home']),
            ...Arr::only($version->content, self::CONTENT_FIELDS),
        ]]);
    }

    /**
     * This page as it would be with the draft published. Not for saving.
     */
    public function withDraft(): self
    {
        return (clone $this)->fill(Arr::only($this->draft ?? [], self::CONTENT_FIELDS));
    }

    /**
     * On the website, with a signature its API request passes on. Signed
     * without the host name: the API can be reached under another one here.
     */
    public function previewUrl(): string
    {
        $signed = URL::temporarySignedRoute('api.v1.pages.preview', now()->addDay(), ['publicPage' => $this->id], absolute: false);

        return rtrim(config('services.frontend_url'), '/')."/page-preview/{$this->id}?".parse_url($signed, PHP_URL_QUERY);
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

    public function url(): string
    {
        return rtrim(config('services.frontend_url'), '/').$this->path();
    }

    /**
     * Shown with a shared link: the chosen image, or that of the first
     * banner.
     */
    public function shareImageUrl(): ?string
    {
        $path = $this->share_image
            ?: collect($this->blocks)->first(fn (array $block): bool => $block['type'] === 'hero' && filled($block['data']['image'] ?? null))['data']['image'] ?? null;

        $media = $path ? Media::query()->reusable()->where('path', $path)->first() : null;

        return $media ? route('api.v1.media.show', ['media' => $media->uuid]) : null;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('is_published', true)
            ->where(fn (Builder $query) => $query->whereNull('publish_at')->orWhere('publish_at', '<=', now()));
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
     * app:cleanup-unused-media keeps them - see HasMediaAttachments. Those
     * of the draft and earlier versions too, or restoring one would bring
     * back a page with missing images.
     */
    public function syncMediaAttachments(): void
    {
        $this->syncMediaCollection(self::MEDIA_ATTACHMENTS_COLLECTION, PublicPageBlocks::mediaIds([
            $this->blocks,
            ['image' => $this->share_image],
            $this->draft['blocks'] ?? [],
            ['image' => $this->draft['share_image'] ?? null],
            ...$this->versions()->pluck('content')->flatMap(fn (array $content): array => [
                $content['blocks'] ?? [],
                ['image' => $content['share_image'] ?? null],
            ]),
        ]));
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

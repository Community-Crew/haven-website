<?php

namespace App\Support;

use App\Filament\Support\MediaFileAttachmentProvider;
use App\Models\Media;
use App\Models\PublicPage;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The blocks of a PublicPage. Stored the way Filament's builder does, as a
 * list of {type, data}, with an image as the path of its Media file (what
 * Filament's upload field understands). PublicPageForm has the editor for
 * each type, the frontend a component.
 */
final class PublicPageBlocks
{
    /**
     * A path on this site, a web address, or an email or phone link.
     */
    public const LINK_PATTERN = '/^(\/(?![\/\\\\])|https?:\/\/|mailto:|tel:)/i';

    public const VIDEO_PATTERN = '#^https?://(?:(?:www\.|m\.)?youtube\.com/(?:watch\?(?:[^\s]*&)?v=|shorts/|embed/)|youtu\.be/|(?:www\.)?vimeo\.com/|player\.vimeo\.com/video/)([\w-]+)#i';

    /**
     * What the API sends: every field always present, images as stable
     * URLs, HTML sanitized, unsafe links and unknown types left out. The
     * live blocks (rooms, agenda, board, faq) only carry their settings; the
     * frontend gets the data from the public endpoints that already exist.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function forApi(array $blocks): array
    {
        $media = Media::query()->reusable()->whereIn('path', self::imagePaths($blocks))->get()->keyBy('path');

        return collect($blocks)
            ->map(fn ($block) => is_array($block) ? self::block($block['type'] ?? '', $block['data'] ?? [], $media) : null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Every library file used in the blocks: uploaded images, and images
     * inside rich text.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<int>
     */
    public static function mediaIds(array $blocks): array
    {
        $paths = self::imagePaths($blocks);
        $uuids = collect(Arr::flatten($blocks))
            ->filter(fn ($value) => is_string($value))
            ->flatMap(fn (string $value) => PublicPage::extractMediaUuids($value))
            ->unique()
            ->values()
            ->all();

        if ($paths === [] && $uuids === []) {
            return [];
        }

        return Media::query()
            ->reusable()
            ->where(fn ($query) => $query->whereIn('path', $paths)->orWhereIn('uuid', $uuids))
            ->pluck('id')
            ->all();
    }

    /**
     * @param  Collection<string, Media>  $media
     * @return array<string, mixed>|null
     */
    private static function block(string $type, array $data, Collection $media): ?array
    {
        $fields = match ($type) {
            'rich_text' => self::html($data, 'content'),
            'hero' => [
                ...self::text($data, 'title'),
                ...self::text($data, 'subtitle'),
                'image_url' => self::image($data['image'] ?? null, $media),
                ...self::text($data, 'button_label'),
                'button_url' => self::link($data['button_url'] ?? null),
            ],
            'image_text' => [
                ...self::text($data, 'title'),
                ...self::html($data, 'content'),
                'image_url' => self::image($data['image'] ?? null, $media),
                ...self::text($data, 'alt'),
                'image_side' => ($data['image_side'] ?? null) === 'right' ? 'right' : 'left',
            ],
            'gallery' => [
                ...self::text($data, 'title'),
                'image_urls' => collect($data['images'] ?? [])->map(fn ($path) => self::image($path, $media))->filter()->values()->all(),
            ],
            'cards' => [
                ...self::text($data, 'title'),
                'items' => self::items($data, fn (array $item) => [
                    'icon' => self::string($item['icon'] ?? null),
                    ...self::text($item, 'title'),
                    ...self::text($item, 'text'),
                    'image_url' => self::image($item['image'] ?? null, $media),
                    'url' => self::link($item['url'] ?? null),
                ]),
            ],
            'buttons' => [
                'items' => array_values(array_filter(self::items($data, fn (array $item) => [
                    ...self::text($item, 'label'),
                    'url' => self::link($item['url'] ?? null),
                    'style' => ($item['style'] ?? null) === 'secondary' ? 'secondary' : 'primary',
                ]), fn (array $item) => $item['url'] !== null)),
            ],
            'quote' => [
                ...self::text($data, 'text'),
                'author' => self::string($data['author'] ?? null),
            ],
            'video' => self::video($data),
            'rooms' => self::text($data, 'title'),
            'agenda' => [
                ...self::text($data, 'title'),
                /** Null: every public agenda. */
                'agenda_id' => self::id($data['agenda_id'] ?? null),
                'limit' => max(1, min(20, (int) ($data['limit'] ?? 5))),
            ],
            'board' => [
                ...self::text($data, 'title'),
                'show' => in_array($data['show'] ?? null, ['board', 'commissions'], true) ? $data['show'] : 'all',
            ],
            'faq' => [
                ...self::text($data, 'title'),
                /** Null: every category. */
                'category_id' => self::id($data['category_id'] ?? null),
                'limit' => max(1, min(20, (int) ($data['limit'] ?? 5))),
            ],
            default => null,
        };

        return $fields === null ? null : ['type' => $type, ...$fields];
    }

    /**
     * @return array<string, string|null>
     */
    private static function text(array $data, string $field): array
    {
        return [
            $field => self::string($data[$field] ?? null),
            "{$field}_en" => self::string($data["{$field}_en"] ?? null),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private static function html(array $data, string $field): array
    {
        return array_map(
            fn (?string $content) => self::isEmptyHtml($content) ? null : RichContentRenderer::make($content)
                ->fileAttachmentProvider(new MediaFileAttachmentProvider)
                ->toHtml(),
            self::text($data, $field),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function video(array $data): ?array
    {
        $url = self::string($data['url'] ?? null);

        if ($url === null || ! preg_match(self::VIDEO_PATTERN, $url, $match)) {
            return null;
        }

        return [
            ...self::text($data, 'title'),
            'provider' => str_contains(strtolower((string) parse_url($url, PHP_URL_HOST)), 'vimeo') ? 'vimeo' : 'youtube',
            'video_id' => $match[1],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function items(array $data, callable $map): array
    {
        return collect($data['items'] ?? [])->filter(fn ($item) => is_array($item))->map($map)->values()->all();
    }

    /**
     * An editor nobody typed in is saved as <p></p>. That has to count as
     * empty, or the site wouldn't fall back to the Dutch text.
     */
    private static function isEmptyHtml(?string $content): bool
    {
        return $content === null
            || (blank(trim(html_entity_decode(strip_tags($content)), " \n\r\t\u{A0}")) && ! preg_match('/<(img|hr)\b/i', $content));
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && filled($value) ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function link(mixed $url): ?string
    {
        return is_string($url) && preg_match(self::LINK_PATTERN, $url) ? $url : null;
    }

    private static function image(mixed $path, Collection $media): ?string
    {
        $file = is_string($path) ? $media->get($path) : null;

        return $file ? route('api.v1.media.show', ['media' => $file->uuid]) : null;
    }

    /**
     * @return list<string>
     */
    private static function imagePaths(array $data): array
    {
        $paths = [];

        foreach ($data as $key => $value) {
            if ($key === 'image' && is_string($value)) {
                $paths[] = $value;
            } elseif ($key === 'images' && is_array($value)) {
                array_push($paths, ...array_values(array_filter($value, 'is_string')));
            } elseif (is_array($value)) {
                array_push($paths, ...self::imagePaths($value));
            }
        }

        return array_values(array_unique($paths));
    }
}

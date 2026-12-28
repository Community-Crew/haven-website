<?php

namespace App\Models;

use App\Support\PublicPageBlocks;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Single-row model (made by its migration): the header and footer menu of the public website.
 * An item leads to one of the public pages or to any other address; a header
 * item can also just open a submenu.
 */
class PublicMenu extends Model
{
    use Auditable;

    protected $fillable = ['header', 'footer'];

    protected $casts = [
        'header' => 'array',
        'footer' => 'array',
    ];

    public static function current(): self
    {
        return static::query()->oldest('id')->firstOrCreate([]);
    }

    /**
     * What the website shows: page items become their current address, and
     * items for a page that isn't published are left out.
     *
     * @return array{header: list<array<string, mixed>>, footer: list<array<string, mixed>>}
     */
    public function forApi(): array
    {
        $pages = PublicPage::query()->published()->get(['id', 'slug', 'title', 'title_en', 'is_home'])->keyBy('id');

        return [
            'header' => $this->items($this->header ?? [], $pages),
            'footer' => $this->items($this->footer ?? [], $pages),
        ];
    }

    /**
     * @param  Collection<int, PublicPage>  $pages
     * @return list<array{label: string, label_en: ?string, url: ?string, children: list<array<string, mixed>>}>
     */
    private function items(array $items, Collection $pages): array
    {
        return collect($items)
            ->map(function (array $item) use ($pages): ?array {
                $children = $this->items($item['children'] ?? [], $pages);
                $page = filled($item['page_id'] ?? null) ? $pages->get((int) $item['page_id']) : null;
                $url = match (true) {
                    $page !== null => $page->path(),
                    is_string($item['url'] ?? null) && preg_match(PublicPageBlocks::LINK_PATTERN, $item['url']) === 1 => $item['url'],
                    default => null,
                };
                $ownLabel = filled($item['label'] ?? null);

                // Leads nowhere and opens nothing.
                if (($url === null && $children === []) || (! $ownLabel && $page === null)) {
                    return null;
                }

                return [
                    'label' => $ownLabel ? $item['label'] : $page->title,
                    'label_en' => $ownLabel ? (($item['label_en'] ?? null) ?: null) : $page->title_en,
                    'url' => $url,
                    'children' => $children,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}

<?php

namespace App\Http\Resources\Api;

use App\Models\PublicPage;
use App\Support\PublicPageBlocks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PublicPage
 */
class PublicPageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'slug' => $this->slug,
            'title' => $this->title,
            'title_en' => $this->title_en,
            'summary' => $this->summary,
            'summary_en' => $this->summary_en,
            /**
             * For the browser tab. Null: use the title.
             */
            'seo_title' => $this->seo_title,
            'seo_title_en' => $this->seo_title_en,
            /**
             * In display order. Every block has a `type`, plus that type's
             * own fields; skip types you don't know. See PublicPageBlocks.
             *
             * @var list<array{type: string}>
             */
            'blocks' => PublicPageBlocks::forApi($this->blocks ?? []),
            'updated_at' => $this->updated_at,
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address a page used to have - see PublicPage::findPublished().
 */
class PublicPageRedirect extends Model
{
    protected $fillable = ['slug', 'public_page_id'];

    public function page(): BelongsTo
    {
        return $this->belongsTo(PublicPage::class, 'public_page_id');
    }
}

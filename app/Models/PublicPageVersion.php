<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The content a PublicPage had after one save, to go back to.
 */
class PublicPageVersion extends Model
{
    protected $fillable = ['user_id', 'content'];

    protected $casts = ['content' => 'array'];

    public function page(): BelongsTo
    {
        return $this->belongsTo(PublicPage::class, 'public_page_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

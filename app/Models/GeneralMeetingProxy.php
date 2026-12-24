<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\HasStoredDocuments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A proxy (machtiging): $grantor can't come, $proxy votes for them. The
 * statutes (art. 15.4) want it in writing: the letter, a photo of it or the
 * mail goes in document_path.
 */
class GeneralMeetingProxy extends Model
{
    use Auditable, HasStoredDocuments;

    /**
     * @var array<string, string>
     */
    protected array $storedDocuments = ['document_path' => 'document_name'];

    protected $fillable = [
        'general_meeting_id',
        'grantor_id',
        'proxy_id',
        'document_path',
        'document_name',
    ];

    public function generalMeeting(): BelongsTo
    {
        return $this->belongsTo(GeneralMeeting::class);
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grantor_id');
    }

    public function proxy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proxy_id');
    }
}

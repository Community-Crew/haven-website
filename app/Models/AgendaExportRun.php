<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One export for one period: the poster PDF, the image and the text, kept
 * on the private disk until the run (or its export) is deleted.
 */
class AgendaExportRun extends Model
{
    public const DISK = 'local';

    protected $fillable = [
        'agenda_export_id',
        'period_start',
        'period_end',
        'item_count',
        'pdf_path',
        'image_path',
        'text',
        'mailed_at',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'mailed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(fn (AgendaExportRun $run) => $run->deleteFiles());
    }

    public function export(): BelongsTo
    {
        return $this->belongsTo(AgendaExport::class, 'agenda_export_id');
    }

    public function deleteFiles(): void
    {
        Storage::disk(self::DISK)->delete(array_filter([$this->pdf_path, $this->image_path]));
    }

    /**
     * "agenda-week-2026-12-28", for file names.
     */
    public function fileStem(): string
    {
        return 'agenda-'.$this->export->period.'-'.$this->period_start->format('Y-m-d');
    }
}

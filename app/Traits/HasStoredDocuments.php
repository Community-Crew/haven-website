<?php

namespace App\Traits;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Private files kept in a column of their own (a path, plus the original
 * name in "<column>_name" style), like the minutes of a general meeting or
 * a written proxy. A replaced or removed file is deleted from the disk at
 * once, and so is every file when the record goes: they're personal or
 * official, and nothing else uses them.
 *
 * The model lists them in $storedDocuments as path column => name column.
 */
trait HasStoredDocuments
{
    public const DOCUMENTS_DISK = 'hetzner';

    protected static function bootHasStoredDocuments(): void
    {
        static::updated(function ($model) {
            foreach (array_keys($model->storedDocuments) as $column) {
                if ($model->wasChanged($column) && $model->getOriginal($column)) {
                    self::deleteStoredDocument($model->getOriginal($column));
                }
            }
        });

        static::deleted(function ($model) {
            foreach (array_keys($model->storedDocuments) as $column) {
                if ($model->getAttribute($column)) {
                    self::deleteStoredDocument($model->getAttribute($column));
                }
            }
        });
    }

    /**
     * A short-lived link that downloads the file under its original name.
     */
    public function documentUrl(string $column, int $minutes = 15): ?string
    {
        $path = $this->getAttribute($column);

        if (! $path) {
            return null;
        }

        $name = $this->getAttribute($this->storedDocuments[$column] ?? '') ?: basename($path);

        try {
            return Storage::disk(self::DOCUMENTS_DISK)->temporaryUrl($path, Carbon::now()->addMinutes($minutes), [
                'ResponseContentDisposition' => 'attachment; filename="'.addcslashes($name, '"\\').'"',
            ]);
        } catch (Throwable $e) {
            logger()->error('Stored document URL error: '.$e->getMessage());

            return null;
        }
    }

    private static function deleteStoredDocument(string $path): void
    {
        try {
            Storage::disk(self::DOCUMENTS_DISK)->delete($path);
        } catch (Throwable $e) {
            logger()->error('Stored document delete error: '.$e->getMessage());
        }
    }
}

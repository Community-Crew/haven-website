<?php

namespace App\Services\AgendaExport;

/**
 * How the A4 poster fits its activities, worked out ahead because dompdf
 * can't split a table cell over two pages: normal (title and organiser on
 * separate lines) or compact (one line per activity), in one or two
 * columns, whichever is the roomiest that fits on one page. Only when even
 * two compact columns don't fit does it run on, in one compact column, over
 * more pages.
 *
 * Heights are estimates in millimetres, matching the poster's CSS.
 */
final class PosterLayout
{
    /**
     * A4 minus the header, the footer and the margins (~191mm), less a
     * little: dompdf moves a table that doesn't quite fit to the next page.
     */
    public const COLUMN_HEIGHT = 175.0;

    /**
     * @param  list<array{label: string, items: list<array{time: string, title: string, where: ?string}>}>  $days
     * @param  float  $reserved  millimetres above the activities taken by announcements
     * @return array{compact: bool, columns: list<list<array<string, mixed>>>}
     */
    public static function for(array $days, float $reserved = 0.0): array
    {
        foreach ([[false, 1], [false, 2], [true, 1], [true, 2]] as [$compact, $columnCount]) {
            $columns = self::split($days, $compact, $columnCount, self::COLUMN_HEIGHT - $reserved);

            if ($columns !== null) {
                return ['compact' => $compact, 'columns' => $columns];
            }
        }

        return ['compact' => true, 'columns' => [$days]];
    }

    /**
     * The days over $columnCount columns of at most $columnHeight each, a
     * day never split; null when they don't fit.
     *
     * @return list<list<array<string, mixed>>>|null
     */
    private static function split(array $days, bool $compact, int $columnCount, float $columnHeight): ?array
    {
        $columns = [[]];
        $height = 0.0;

        foreach ($days as $day) {
            $dayHeight = self::dayHeight($day, $compact, $columnCount);

            if ($height > 0 && $height + $dayHeight > $columnHeight) {
                if (count($columns) >= $columnCount) {
                    return null;
                }
                $columns[] = [];
                $height = 0.0;
            }

            if ($dayHeight > $columnHeight) {
                return null;
            }

            $columns[count($columns) - 1][] = $day;
            $height += $dayHeight;
        }

        return $columns;
    }

    /**
     * Measured on rendered posters: a day's heading and spacing, plus each
     * activity (an extra title line when it wraps; the organiser line).
     */
    private static function dayHeight(array $day, bool $compact, int $columnCount): float
    {
        if ($compact) {
            return 11.5 + 5.6 * count($day['items']);
        }

        // Title cell: ~130mm wide in one column, ~55mm in two; 11pt bold.
        $charsPerLine = $columnCount === 1 ? 54 : 22;
        $height = 16.0;

        foreach ($day['items'] as $item) {
            $lines = max(1, (int) ceil(mb_strlen($item['title']) / $charsPerLine));
            $height += 9.8 + 6.0 * ($lines - 1) + ($item['where'] ? 4.0 : 0.0);
        }

        return $height;
    }
}

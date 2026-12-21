<?php

namespace App\Services\AgendaExport;

use Intervention\Image\Geometry\Factories\RectangleFactory;
use Intervention\Image\Laravel\Facades\Image;
use Intervention\Image\Typography\FontFactory;

/**
 * A 1080x1350 (4:5) image of an export's activities, in Haven's colours, to
 * post in the residents' WhatsApp group. The font shrinks to fit a busy
 * month; what still doesn't fit is summed up as "+ N more".
 */
class AgendaExportImage
{
    private const WIDTH = 1080;

    private const HEIGHT = 1350;

    private const MARGIN = 80;

    private const BODY_TOP = 270;

    private const BODY_BOTTOM = 1230;

    private const BLUE = '#091d4b';

    private const CREAM = '#f3e7d5';

    private const YELLOW = '#ffbf38';

    private const PINK = '#ffada0';

    /**
     * @param  list<array{label: string, items: list<array{time: string, title: string, where: ?string}>}>  $days
     */
    public function render(string $title, array $days): string
    {
        $image = Image::create(self::WIDTH, self::HEIGHT)->fill(self::BLUE);

        $image->drawRectangle(0, 0, fn (RectangleFactory $rectangle) => $rectangle
            ->size(self::WIDTH, 16)
            ->background(self::YELLOW));

        // "Week 53 · 28 December – 3 January": the week number goes up into
        // the kicker, so the dates have the whole line.
        [$kicker, $heading] = str_contains($title, ' · ')
            ? [__('agenda_export.title').' · '.strtok($title, '·'), trim(substr($title, strpos($title, '·') + 2))]
            : [__('agenda_export.title'), $title];
        $heading = $this->clean($heading);
        $headingSize = $this->largestFitting($heading, [52, 48, 44, 40, 36], true, self::WIDTH - 2 * self::MARGIN);

        $this->write($image, mb_strtoupper(trim($kicker)), self::MARGIN, 90, 30, self::YELLOW, true);
        $this->write($image, $this->fit($heading, $headingSize, true, self::WIDTH - 2 * self::MARGIN), self::MARGIN, 160, $headingSize, self::CREAM, true);

        [$size, $columns, $hidden, $used] = $this->layout($days);
        $lineHeight = (int) round($size * 1.6);
        $gutter = 40;
        $columnWidth = (int) ((self::WIDTH - 2 * self::MARGIN - (count($columns) - 1) * $gutter) / max(1, count($columns)));
        // Two columns: just the start time, to leave room for the title.
        $compact = count($columns) > 1;
        $timeWidth = $this->width($compact ? '00:00' : '00:00–00:00', $size, false) + (int) round($size * 0.8);
        $y = self::BODY_TOP;

        if ($days === []) {
            $this->write($image, __('agenda_export.nothing'), self::MARGIN, $y, 34, self::CREAM);
        }

        // One short column moves down a third of the room left, so a quiet
        // week doesn't sit in the top half with nothing under it.
        $top = count($columns) === 1 && $hidden === 0
            ? self::BODY_TOP + (int) max(0, (self::BODY_BOTTOM - self::BODY_TOP - $used) / 3)
            : self::BODY_TOP;

        foreach ($columns as $index => $lines) {
            $x = self::MARGIN + $index * ($columnWidth + $gutter);
            $y = $top;

            foreach ($lines as $line) {
                if ($line['type'] === 'day') {
                    $y += $line['gap'] ? (int) round($size * 0.7) : 0;
                    $this->write($image, $this->fit($line['text'], $size, true, $columnWidth), $x, $y, $size, self::YELLOW, true);
                } else {
                    $time = $compact ? strtok($line['time'], '–') : $line['time'];
                    $this->write($image, $time, $x, $y, $size, self::PINK);
                    $this->write($image, $this->fit($line['text'], $size, false, $columnWidth - $timeWidth), $x + $timeWidth, $y, $size, self::CREAM);

                    if ($line['where'] ?? null) {
                        $whereSize = (int) round($size * 0.62);
                        $this->write($image, $this->fit($line['where'], $whereSize, false, $columnWidth - $timeWidth), $x + $timeWidth, $y + (int) round($size * 1.35), $whereSize, self::PINK);
                        $y += (int) round($size * 0.95);
                    }
                }
                $y += $lineHeight;
            }
        }

        if ($hidden > 0) {
            $this->write($image, __('agenda_export.more', ['count' => $hidden]), self::MARGIN, self::BODY_BOTTOM + 6, $size, self::YELLOW);
        }

        $this->write($image, $this->fit(preg_replace('#^https?://#', '', app(AgendaExportService::class)->agendaUrl()), 28, false, self::WIDTH - 2 * self::MARGIN), self::MARGIN, self::HEIGHT - 70, 28, self::YELLOW);

        return (string) $image->toPng();
    }

    /**
     * The largest font size at which everything fits, in one column or else
     * two, and the lines per column at that size. Below the smallest size,
     * the rest is left out and counted.
     *
     * @return array{0: int, 1: list<list<array<string, mixed>>>, 2: int, 3: int}
     */
    private function layout(array $days): array
    {
        $total = array_sum(array_map(fn (array $day) => count($day['items']), $days));
        // A quiet week gets big type rather than an empty image.
        $attempts = [[1, 46], [1, 42], [1, 38], [1, 34], [1, 30], [1, 27], [2, 26], [2, 23], [2, 21], [2, 19]];

        foreach ($attempts as $attempt => [$columnCount, $size]) {
            // Big type in one column has room for who organises it.
            $withWhere = $columnCount === 1 && $size >= 34;
            [$columns, $shown, $used] = $this->pack($days, $columnCount, $size, $attempt === count($attempts) - 1, $withWhere);

            if ($shown === $total || $attempt === count($attempts) - 1) {
                return [$size, $columns, $total - $shown, $used];
            }
        }

        return [19, [], $total, 0];
    }

    /**
     * Fills the columns top to bottom; a day heading never ends a column.
     * With $reserve, room is kept below for the "+ N more" line.
     *
     * @return array{0: list<list<array<string, mixed>>>, 1: int, 2: int}
     */
    private function pack(array $days, int $columnCount, int $size, bool $reserve, bool $withWhere = false): array
    {
        $whereHeight = (int) round($size * 0.95);
        $lineHeight = (int) round($size * 1.6);
        $gap = (int) round($size * 0.7);
        $available = self::BODY_BOTTOM - self::BODY_TOP - ($reserve ? $lineHeight : 0);
        $columns = [[]];
        $height = 0;
        $shown = 0;

        $place = function (array $line, int $lineHeightNeeded) use (&$columns, &$height, $available, $columnCount): bool {
            if ($height + $lineHeightNeeded > $available) {
                if (count($columns) >= $columnCount) {
                    return false;
                }
                $columns[] = [];
                $height = 0;
            }
            $columns[count($columns) - 1][] = $line;
            $height += $lineHeightNeeded;

            return true;
        };

        foreach ($days as $day) {
            foreach ($day['items'] as $index => $item) {
                if ($index === 0) {
                    $gapHere = $height > 0 ? $gap : 0;
                    // Heading and first item go together, into a fresh column if need be.
                    if ($height + $gapHere + 2 * $lineHeight > $available) {
                        if (count($columns) >= $columnCount) {
                            return [$columns, $shown, $height];
                        }
                        $columns[] = [];
                        $height = 0;
                        $gapHere = 0;
                    }
                    $place(['type' => 'day', 'text' => $this->clean($day['label']), 'gap' => $gapHere > 0], $lineHeight + $gapHere);
                }

                // A day running on into the next column gets its heading again there.
                if ($index > 0 && $height + $lineHeight > $available && count($columns) < $columnCount) {
                    $columns[] = [];
                    $height = 0;
                    $place(['type' => 'day', 'text' => $this->clean($day['label']), 'gap' => false], $lineHeight);
                }

                $where = $withWhere && filled($item['where'] ?? null) ? $this->clean($item['where']) : null;

                if (! $place(['type' => 'item', 'time' => $item['time'], 'text' => $this->clean($item['title']), 'where' => $where], $lineHeight + ($where ? $whereHeight : 0))) {
                    return [$columns, $shown, $height];
                }
                $shown++;
            }
        }

        return [$columns, $shown, $height];
    }

    private function write(mixed $image, string $text, int $x, int $y, int $size, string $color, bool $bold = false): void
    {
        $image->text($text, $x, $y, fn (FontFactory $font) => $font
            ->filename($this->font($bold))
            ->size($size)
            ->color($color)
            ->align('left')
            ->valign('top'));
    }

    /**
     * The first of $sizes at which $text fits $maxWidth, else the smallest.
     *
     * @param  list<int>  $sizes
     */
    private function largestFitting(string $text, array $sizes, bool $bold, int $maxWidth): int
    {
        foreach ($sizes as $size) {
            if ($this->width($text, $size, $bold) <= $maxWidth) {
                return $size;
            }
        }

        return end($sizes);
    }

    /**
     * $text, cut short with an ellipsis to fit $maxWidth pixels.
     */
    private function fit(string $text, int $size, bool $bold, int $maxWidth): string
    {
        if ($this->width($text, $size, $bold) <= $maxWidth) {
            return $text;
        }

        while (mb_strlen($text) > 1 && $this->width($text.'…', $size, $bold) > $maxWidth) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }

    private function width(string $text, int $size, bool $bold): int
    {
        // Intervention's GD driver draws at size * 0.76 points.
        $box = imagettfbbox($size * 0.76, 0, $this->font($bold), $text);

        return (int) abs($box[2] - $box[0]);
    }

    /**
     * DejaVu has no emoji: they'd come out as empty boxes.
     */
    private function clean(string $text): string
    {
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function font(bool $bold): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts/'.($bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf'));
    }
}

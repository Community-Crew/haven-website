<?php

namespace App\Services\Calendar;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Just enough RFC 5545 to publish a list of events: text escaped, lines
 * folded at 75 octets, CRLF line ends, times in UTC.
 */
final class ICalendar
{
    /** @var list<string> */
    private array $lines = [];

    public function __construct(string $name, string $refresh = 'PT3H')
    {
        $this->lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Haven Community//Agenda//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::escape($name),
            'X-WR-TIMEZONE:Europe/Amsterdam',
            'REFRESH-INTERVAL;VALUE=DURATION:'.$refresh,
            'X-PUBLISHED-TTL:'.$refresh,
        ];
    }

    /**
     * @param  array{uid: string, start: DateTimeInterface, end: DateTimeInterface, stamp: DateTimeInterface, summary: string, description?: ?string, url?: ?string, categories?: ?string, status?: ?string}  $event
     */
    public function event(array $event): self
    {
        $this->lines[] = 'BEGIN:VEVENT';
        $this->lines[] = 'UID:'.self::escape($event['uid']);
        $this->lines[] = 'DTSTAMP:'.self::utc($event['stamp']);
        $this->lines[] = 'DTSTART:'.self::utc($event['start']);
        $this->lines[] = 'DTEND:'.self::utc($event['end']);
        $this->lines[] = 'SUMMARY:'.self::escape($event['summary']);

        if (filled($event['description'] ?? null)) {
            $this->lines[] = 'DESCRIPTION:'.self::escape($event['description']);
        }
        if (filled($event['url'] ?? null)) {
            $this->lines[] = 'URL:'.$event['url'];
        }
        if (filled($event['categories'] ?? null)) {
            $this->lines[] = 'CATEGORIES:'.self::escape($event['categories']);
        }
        if (filled($event['status'] ?? null)) {
            $this->lines[] = 'STATUS:'.$event['status'];
        }

        $this->lines[] = 'END:VEVENT';

        return $this;
    }

    public function render(): string
    {
        return implode("\r\n", array_map(self::fold(...), [...$this->lines, 'END:VCALENDAR']))."\r\n";
    }

    public static function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $text);
    }

    private static function utc(DateTimeInterface $time): string
    {
        return Carbon::instance($time)->utc()->format('Ymd\THis\Z');
    }

    /**
     * Lines over 75 octets go on as continuation lines (a space first),
     * never splitting a UTF-8 character.
     */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $parts = [];
        $current = '';
        $limit = 75;

        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $parts[] = $current;
                $current = '';
                $limit = 74; // the leading space counts
            }
            $current .= $char;
        }
        $parts[] = $current;

        return implode("\r\n ", $parts);
    }
}

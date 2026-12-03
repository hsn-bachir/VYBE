<?php

namespace App\Services\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

class MovieReleaseCalendar
{
    public function isFutureRelease(?string $releaseDate): bool
    {
        return $this->date($releaseDate) !== null && $releaseDate > now('UTC')->toDateString();
    }

    public function make(int $tmdbId, string $title, string $releaseDate): string
    {
        $start = $this->date($releaseDate);
        if ($start === null || ! $this->isFutureRelease($releaseDate)) {
            throw new RuntimeException('A valid future release date is required.');
        }

        $movieUrl = $this->movieUrl($tmdbId);
        $description = "Movie release from VYBE.\nView the movie: {$movieUrl}\n"
            .'Movie metadata and imagery are provided by TMDB. This product uses the TMDB API but is not endorsed or certified by TMDB.';
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//VYBE//Movie Release Calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.hash('sha256', 'vybe:movie-release:'.$tmdbId).'@vybe.local',
            'DTSTAMP:'.now('UTC')->format('Ymd\THis\Z'),
            'DTSTART;VALUE=DATE:'.$start->format('Ymd'),
            'DTEND;VALUE=DATE:'.$start->modify('+1 day')->format('Ymd'),
            'SUMMARY:'.$this->text('Movie release: '.$title),
            'DESCRIPTION:'.$this->text($description),
            'URL:'.$movieUrl,
            'TRANSP:TRANSPARENT',
            'STATUS:CONFIRMED',
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function movieUrl(int $tmdbId): string
    {
        $base = config('app.frontend_url');
        if (! is_string($base) || ! filter_var($base, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)
            || preg_match('/[\r\n]/', $base)) {
            throw new RuntimeException('The frontend URL is unavailable.');
        }

        return rtrim($base, '/').'/movies/'.$tmdbId;
    }

    private function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    private function fold(string $line): string
    {
        $folded = [];
        $first = true;
        while (strlen($line) > ($first ? 75 : 74)) {
            $limit = $first ? 75 : 74;
            $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
            $folded[] = ($first ? '' : ' ').$chunk;
            $line = substr($line, strlen($chunk));
            $first = false;
        }
        $folded[] = ($first ? '' : ' ').$line;

        return implode("\r\n", $folded);
    }
}

<?php
// Calendar events: their categories, and the dates they fall on. An event
// stores a day ("12", or "19-20" for a range in one month), a month name and
// a year; a range that crosses months also keeps its last day in endDate.

final class CalendarDates
{
    public const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    private const SCHOOL_YEAR_START_MONTH = 7; // the school year starts in August (January is 0)

    // Events are colour-coded by category. The colours live in
    // public/upcoming-events.css, keyed by these ids.
    public const CATEGORIES = [
        ['id' => 'academic', 'label' => 'Academics & Exams'],
        ['id' => 'holiday', 'label' => 'Holidays & Breaks'],
        ['id' => 'sports', 'label' => 'Sports'],
        ['id' => 'activities', 'label' => 'Activities'],
        ['id' => 'family', 'label' => 'Parents & Family'],
        ['id' => 'school', 'label' => 'School Events'],
    ];
    private const DEFAULT_CATEGORY = 'school';

    // First match wins, so the more specific groups come first.
    private const KEYWORDS = [
        'holiday' => "/\\b(early finish|in-service|holiday|break|no school|vacation|day off|new year|songkran|loy krathong|king|queen|mother'?s day|father'?s day|constitution|christmas|chakri|visakha|buddhist|school closed)\\b/i",
        'academic' => '/\b(exam|exams|midterm|finals?|test|quiz|assessment|ap |sat|act|report card|grades?|semester|term|registration|orientation|deadline|course|map |testing)\b/i',
        'sports' => '/\b(sport|sports|badminton|basketball|football|soccer|swim|swimming|volleyball|tennis|track|athletics|tournament|match|game|race|pe |field day|cross country|rugby|cricket)\b/i',
        'activities' => '/\b(activity|activities|life ?skills?|block|club|clubs|camp|house day|enrichment|workshop|community|volunteer|charity|fundraiser|fundraising|clean[- ]?up|concert|music|band|choir|drama|theat(re|er)|musical|talent|performance|dance|recital|exhibition|show|halloween)\b/i',
        'family' => '/\b(parent|parents|family|conference|ptc|open house|coffee|graduation|ceremony|meeting|curriculum night)\b/i',
    ];

    // Events saved before the groups were merged still say arts or service.
    public static function normalizeCategory(mixed $id): mixed
    {
        return is_string($id) ? (['arts' => 'activities', 'service' => 'activities'][$id] ?? $id) : $id;
    }

    public static function isCategory(mixed $value): bool
    {
        return in_array($value, array_column(self::CATEGORIES, 'id'), true);
    }

    public static function guessCategory(mixed $title): string
    {
        foreach (self::KEYWORDS as $id => $re) {
            if (preg_match($re, (string) $title)) return $id;
        }
        return self::DEFAULT_CATEGORY;
    }

    // Today's date at the school as [year, month index, day], so an event on
    // today's date is not "past" yet when the server's clock is on UTC.
    public static function todayAtSchool(?int $nowMs = null): array
    {
        $date = new DateTimeImmutable('@' . intdiv($nowMs ?? Util::nowMs(), 1000));
        $date = $date->setTimezone(new DateTimeZone('Asia/Bangkok'));
        return [(int) $date->format('Y'), (int) $date->format('n') - 1, (int) $date->format('j')];
    }

    public static function compare(array $a, array $b): int
    {
        return ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]);
    }

    // The school year starts in August: August to December fall in the school
    // year that is running, January to July in the one after it.
    public static function schoolYearYear(int $monthIndex, array $today): int
    {
        $start = $today[1] >= self::SCHOOL_YEAR_START_MONTH ? $today[0] : $today[0] - 1;
        return $monthIndex >= self::SCHOOL_YEAR_START_MONTH ? $start : $start + 1;
    }

    public static function monthIndex(mixed $month): int
    {
        $i = array_search($month, self::MONTHS, true);
        return $i === false ? -1 : $i;
    }

    // Number("12") for a day part: 0 when it isn't a plain number.
    private static function dayNumber(string $part): int
    {
        $part = trim($part);
        return preg_match('/^\d+$/', $part) ? (int) $part : 0;
    }

    // Events saved before years were stored get theirs from when they were created.
    public static function eventYear(array $e): int
    {
        if (is_int($e['year'] ?? null)) return $e['year'];
        return self::schoolYearYear(self::monthIndex($e['month']), self::todayAtSchool(Util::msFromIso($e['createdAt'] ?? null)));
    }

    // "2026-10-30" as [year, month index, day], or null when it is not a real date.
    public static function parseIso(mixed $text): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', is_string($text) ? trim($text) : '', $m)) return null;
        [$y, $month, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        return checkdate($month, $d, $y) ? [$y, $month - 1, $d] : null;
    }

    public static function toIso(array $date): string
    {
        return sprintf('%04d-%02d-%02d', $date[0], $date[1] + 1, $date[2]);
    }

    // First and last day of an event.
    public static function span(array $e): array
    {
        $year = self::eventYear($e);
        $month = self::monthIndex($e['month']);
        $parts = explode('-', (string) $e['day']);
        $first = self::dayNumber($parts[0]) ?: 1;
        // A ranged day like "19-20" sorts (and counts as over) by its last number.
        $last = self::dayNumber(end($parts)) ?: 1;
        $end = (!empty($e['endDate']) ? self::parseIso($e['endDate']) : null) ?? [$year, $month, max($first, $last)];
        return [[$year, $month, $first], $end];
    }

    // ---- Candidates read off a photo by the AI ----

    // An event only has a day and a month, but a photo of the school calendar
    // covers August to July, so the month says which year it is in. A range
    // like "19-20" counts as over once its last day has gone.
    public static function isPastEvent(array $event, array $today): bool
    {
        $monthIndex = self::monthIndex($event['month']);
        $parts = explode('-', (string) $event['day']);
        $lastDay = self::dayNumber(end($parts));
        if ($monthIndex < 0 || $lastDay < 1) return false;
        return self::compare([self::schoolYearYear($monthIndex, $today), $monthIndex, $lastDay], $today) < 0;
    }

    // The same day, month and title (ignoring case) as something already there.
    public static function isSameEvent(array $a, array $b): bool
    {
        return trim((string) $a['day']) === trim((string) $b['day'])
            && mb_strtolower(trim((string) $a['month'])) === mb_strtolower(trim((string) $b['month']))
            && mb_strtolower(trim((string) $a['title'])) === mb_strtolower(trim((string) $b['title']));
    }

    // Leaves out events already on the calendar and ones already past.
    public static function filterCandidates(array $candidates, array $existing): array
    {
        $today = self::todayAtSchool();
        $events = [];
        $skippedExisting = 0;
        $skippedPast = 0;
        foreach ($candidates as $candidate) {
            $onCalendar = false;
            foreach ($existing as $e) {
                if (self::isSameEvent($e, $candidate)) $onCalendar = true;
            }
            if ($onCalendar) $skippedExisting++;
            elseif (self::isPastEvent($candidate, $today)) $skippedPast++;
            else $events[] = $candidate;
        }
        return ['events' => $events, 'skippedExisting' => $skippedExisting, 'skippedPast' => $skippedPast];
    }
}

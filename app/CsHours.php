<?php
// Shared rules for community service hours: who logs them, who reviews them,
// and the graduation requirement they count toward.

final class CsHours
{
    // The school's rule: 100 approved hours over Grades 9-12 to graduate, with
    // 25 a year recommended. The coordinator can change both.
    public const DEFAULT_TARGETS = ['total' => 100, 'yearly' => 25];

    // Teacher and Staff accounts have a role instead of a grade number.
    public static function isStaffRole(?string $grade): bool
    {
        return !preg_match('/\d/', (string) $grade);
    }

    // Grades are stored as typed ("Grade 10" or just "10").
    public static function gradeNumber(?string $grade): ?int
    {
        return preg_match('/\d+/', (string) $grade, $m) ? (int) $m[0] : null;
    }

    // Community service is a high school requirement: only Grades 9-12 log hours.
    public static function logsServiceHours(?string $grade): bool
    {
        $n = self::gradeNumber($grade);
        return $n !== null && $n >= 9 && $n <= 12;
    }

    // The coordinator flag only counts on a teacher or staff account, so an
    // account whose grade is later changed to a student grade loses review
    // access without anyone switching the flag off. An admin's own account
    // (its email is the admin username) reviews hours without the flag.
    public static function isCoordinator(?array $student): bool
    {
        if (!$student || !self::isStaffRole($student['grade'])) return false;
        return !empty($student['csCoordinator']) || Db::findAdminByUsername($student['email']) !== null;
    }

    public static function targetsFrom(array $rows): array
    {
        $targets = self::DEFAULT_TARGETS;
        foreach ($rows as $row) {
            if (array_key_exists($row['id'] ?? '', $targets) && ($row['hours'] ?? 0) > 0) $targets[$row['id']] = $row['hours'];
        }
        return $targets;
    }

    // Today at the school, so a student in Bangkok can log hours from this
    // evening even though the server's clock is on UTC.
    public static function schoolToday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))->format('Y-m-d');
    }

    // The school year runs August to June; "this year" counts service dated on
    // or after the most recent August 1.
    public static function schoolYearStart(?string $today = null): string
    {
        return self::schoolYearOf($today ?? self::schoolToday()) . '-08-01';
    }

    // The school year a date falls in, named by the year it starts.
    private static function schoolYearOf(string $date): int
    {
        [$year, $month] = array_map('intval', explode('-', $date));
        return $month >= 8 ? $year : $year - 1;
    }

    // Reports do not store a grade, so the grade a project was done in is
    // worked out from the student's grade now and how many years ago it was.
    public static function gradeAtDate(?string $currentGrade, string $date, ?string $today = null): ?int
    {
        $now = self::gradeNumber($currentGrade);
        if ($now === null) return null;
        $grade = $now - (self::schoolYearOf($today ?? self::schoolToday()) - self::schoolYearOf($date));
        return min(12, max(9, $grade));
    }

    // "Gia M. Mee" becomes "GMM".
    public static function initialsOf(?string $name): string
    {
        $words = preg_split('/\s+/u', (string) $name, -1, PREG_SPLIT_NO_EMPTY);
        return implode('', array_map(fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), $words));
    }

    // The grade a project was done in: what the student chose on the report form,
    // else the grade written in the school's sheet for imported hours, else worked
    // out from the date (reports sent before the form asked).
    public static function entryGrade(array $entry, ?string $currentGrade, ?string $today = null): ?int
    {
        if (!empty($entry['serviceGrade'])) return (int) $entry['serviceGrade'];
        if (!empty($entry['grade'])) return (int) $entry['grade'];
        return !empty($entry['date']) && $currentGrade ? self::gradeAtDate($currentGrade, $entry['date'], $today) : null;
    }

    // Approved hours per grade (9 to 12), for the Running totals card.
    public static function gradeTotals(array $entries, ?string $currentGrade, ?string $today = null): array
    {
        $byGrade = [9 => 0, 10 => 0, 11 => 0, 12 => 0];
        foreach ($entries as $e) {
            if (($e['status'] ?? '') !== 'approved') continue;
            $grade = self::entryGrade($e, $currentGrade, $today);
            if ($grade && isset($byGrade[$grade])) $byGrade[$grade] += $e['hours'];
        }
        // Keys as strings so this is sent as an object, like the Node version.
        $out = [];
        foreach ($byGrade as $g => $h) $out[(string) $g] = self::round2($h);
        return $out;
    }

    // Hours are kept to quarter hours, so rounding to two places only removes
    // floating point noise.
    public static function round2(int|float $n): int|float
    {
        $r = round($n * 100) / 100;
        return floor($r) == $r ? (int) $r : $r;
    }

    public static function totals(array $entries, ?string $yearStart = null): array
    {
        $yearStart ??= self::schoolYearStart();
        $sum = fn(array $list) => self::round2(array_sum(array_map(fn($e) => $e['hours'], $list)));
        $approved = array_filter($entries, fn($e) => ($e['status'] ?? '') === 'approved');
        return [
            'approved' => $sum($approved),
            'approvedThisYear' => $sum(array_filter($approved, fn($e) => ($e['date'] ?? '') >= $yearStart)),
            'pending' => $sum(array_filter($entries, fn($e) => ($e['status'] ?? '') === 'pending')),
        ];
    }

    // The counts shown next to menu items: for a student, decisions they have
    // not opened Community Service to see yet; for the coordinator, reports
    // waiting. Only an explicit studentSeen: false counts.
    public static function navBadges(array $student, array $entries): array
    {
        $badges = ['replies' => 0, 'waiting' => 0];
        if (self::logsServiceHours($student['grade'])) {
            $badges['replies'] = count(array_filter($entries, fn($e) => ($e['studentId'] ?? null) === $student['id']
                && ($e['status'] ?? '') !== 'pending' && ($e['studentSeen'] ?? null) === false));
        }
        if (self::isCoordinator($student)) {
            $badges['waiting'] = count(array_filter($entries, fn($e) => ($e['status'] ?? '') === 'pending'));
        }
        return $badges;
    }
}

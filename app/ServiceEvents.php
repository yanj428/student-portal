<?php
// Community service events as students see them: who hosts each one, the
// ones that go on the Upcoming Events calendar, and which clubs an account
// leads (club leaders post their own club's events).

final class ServiceEvents
{
    // Events StuCo posts from the admin panel are its own (the Student Council,
    // with the school crest); club leaders' events, and older posts typed with
    // a club's name, show that club's current name and logo.
    public const STUCO_HOST = ['name' => 'Student Council', 'logoUrl' => '/assets/kpis-logo.png'];

    public const CATEGORY = ['id' => 'csevent', 'label' => 'Community Service'];

    public static function hostOf(array $event, ?array $clubs = null): array
    {
        if (($event['host'] ?? null) === 'stuco') {
            return ['isStuco' => true, 'club' => null, 'name' => self::STUCO_HOST['name'], 'logoUrl' => self::STUCO_HOST['logoUrl']];
        }
        $club = Clubs::find($clubs ?? Db::read('clubs'), $event['club'] ?? '', $event['clubId'] ?? null);
        return [
            'isStuco' => false,
            'club' => $club,
            'name' => $club ? $club['name'] : ($event['club'] ?? ''),
            'logoUrl' => $club ? ($club['logoUrl'] ?? '') : '',
        ];
    }

    // Events with a real date, in the shape the Upcoming Events calendar
    // draws, under their own Community Service colour. Each one links to the
    // Events tab, where students read more and register.
    public static function forCalendar(): array
    {
        $clubs = Db::read('clubs');
        $out = [];
        foreach (Db::read('csEvents') as $e) {
            if (empty($e['eventDay'])) continue;
            $host = self::hostOf($e, $clubs);
            [$year, $month, $day] = array_map('intval', explode('-', $e['eventDay']));
            $out[] = [
                'id' => 'cs-' . $e['id'],
                // day/month/year as the calendar's own events have them (the
                // home page's Coming up list shows these).
                'day' => (string) $day,
                'month' => CalendarDates::MONTHS[$month - 1],
                'year' => $year,
                'startDate' => $e['eventDay'],
                'endDate' => $e['eventDay'],
                'category' => self::CATEGORY['id'],
                'title' => $e['title'],
                'subtitle' => implode(' · ', array_filter([$host['name'], $e['eventTime'] ?? '', $e['location'] ?? ''], fn($v) => $v !== '' && $v !== null)),
                'logoUrl' => $host['logoUrl'],
                'link' => '/community-service#events',
            ];
        }
        return $out;
    }

    // The clubs an account leads. A club that has since been deleted no longer counts.
    public static function ledClubs(string $studentId): array
    {
        $clubs = array_column(Db::read('clubs'), null, 'id');
        $led = [];
        foreach (Db::read('clubLeaders') as $l) {
            if ($l['studentId'] === $studentId && isset($clubs[$l['clubId']])) $led[] = $clubs[$l['clubId']];
        }
        return $led;
    }
}

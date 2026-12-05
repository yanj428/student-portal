<?php
// School calendar events, plus reading them off a photo with AI.

const CALENDAR_TITLE_MAX = 200;
const CALENDAR_SUBTITLE_MAX = 300;

function public_calendar_event(array $e): array
{
    [$start, $end] = CalendarDates::span($e);
    return [
        'id' => $e['id'], 'day' => $e['day'], 'month' => $e['month'], 'year' => CalendarDates::eventYear($e),
        'startDate' => CalendarDates::toIso($start), 'endDate' => CalendarDates::toIso($end),
        'category' => CalendarDates::normalizeCategory($e['category'] ?? null) ?: CalendarDates::guessCategory($e['title']),
        'title' => $e['title'], 'subtitle' => $e['subtitle'] ?? null,
    ];
}

// Month and day are free text from older callers, so they're normalized here:
// an unrecognised month would never expire and would sort wrongly, and a
// non-numeric day would silently be treated as day 1.
function read_calendar_date(array $body): array
{
    // The admin form sends a start date and an optional end date.
    if (array_key_exists('startDate', $body)) {
        $start = CalendarDates::parseIso($body['startDate']);
        if (!$start || $start[0] < 2000 || $start[0] > 2100) return ['error' => 'Pick a valid start date.'];
        $end = $start;
        $endDate = $body['endDate'] ?? null;
        if ($endDate !== null && $endDate !== '') {
            $end = CalendarDates::parseIso($endDate);
            if (!$end || $end[0] < 2000 || $end[0] > 2100) return ['error' => 'Pick a valid end date.'];
            if (CalendarDates::compare($end, $start) < 0) return ['error' => 'The end date cannot be before the start date.'];
        }
        $sameMonth = $end[0] === $start[0] && $end[1] === $start[1];
        $dayText = $sameMonth && $end[2] > $start[2] ? "{$start[2]}-{$end[2]}" : (string) $start[2];
        return ['date' => ['day' => $dayText, 'month' => CalendarDates::MONTHS[$start[1]], 'year' => $start[0], 'endDate' => $sameMonth ? null : CalendarDates::toIso($end)]];
    }

    // The AI import (and older callers) send a day, a month and sometimes a year.
    $day = $body['day'] ?? null;
    $month = $body['month'] ?? null;
    $year = $body['year'] ?? null;
    if (!is_string($day) || !preg_match('/^\d{1,2}(-\d{1,2})?$/', trim($day))) return ['error' => 'Day must be a number like 12, or a range like 19-20.'];
    $monthName = null;
    if (is_string($month)) {
        foreach (CalendarDates::MONTHS as $m) {
            if (strtolower($m) === strtolower(substr(trim($month), 0, 3))) $monthName = $m;
        }
    }
    if (!$monthName) return ['error' => 'Month must be a month name like Sep or September.'];
    $hasYear = $year !== null && $year !== '';
    if ($hasYear && !(is_numeric($year) && (float) $year == (int) $year && (int) $year >= 2000 && (int) $year <= 2100)) {
        return ['error' => 'Year must be a 4-digit year like 2026.'];
    }
    $date = ['day' => trim($day), 'month' => $monthName, 'endDate' => null];
    if ($hasYear) $date['year'] = (int) $year;
    return ['date' => $date];
}

function read_calendar_fields(?array $body): array
{
    $body ??= [];
    $read = read_calendar_date($body);
    if (isset($read['error'])) return $read;
    $title = $body['title'] ?? null;
    $subtitle = $body['subtitle'] ?? null;
    $category = $body['category'] ?? null;
    if (!Util::isNonEmptyString($title)) return ['error' => 'Title is required.'];
    if (!is_string($subtitle)) return ['error' => 'Subtitle must be text (it can be blank).'];
    if (Util::len(trim($title)) > CALENDAR_TITLE_MAX) return ['error' => 'Title must be ' . CALENDAR_TITLE_MAX . ' characters or fewer.'];
    if (Util::len(trim($subtitle)) > CALENDAR_SUBTITLE_MAX) return ['error' => 'Subtitle must be ' . CALENDAR_SUBTITLE_MAX . ' characters or fewer.'];
    if ($category !== null && $category !== '' && !CalendarDates::isCategory($category)) return ['error' => 'Pick one of the listed categories.'];
    return ['fields' => [...$read['date'], 'title' => trim($title), 'subtitle' => trim($subtitle), 'category' => $category ?: CalendarDates::guessCategory($title)]];
}

// An end date is only stored for a range that crosses months.
function without_empty_end_date(array $item): array
{
    if (($item['endDate'] ?? null) === null) unset($item['endDate']);
    return $item;
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    // Reads a calendar or events photo with AI and hands back candidate events
    // for the admin to review. Nothing is saved here: the admin adds each
    // reviewed candidate through the normal add route below.
    $app->post('/api/admin/calendar-events/extract', $admin, RateLimit::limited('calendarAi', function (Request $req) {
        if (!CalendarAi::isConfigured()) return Response::error(CalendarAi::NOT_CONFIGURED_MESSAGE, 501);
        if ($error = Uploads::receive($req, 'image', 8, null)) return Response::error($error, 400);
        if (!$req->file) return Response::error('No image was uploaded.', 400);
        try {
            $found = CalendarAi::extract($req->file['bytes'], $req->file['mimetype']);
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage(), 502);
        }
        // Events already on the calendar and events that have passed are left out.
        $result = CalendarDates::filterCandidates($found, Db::read('calendarEvents'));
        $result['events'] = array_map(fn($e) => [...$e, 'category' => CalendarDates::guessCategory($e['title'])], $result['events']);
        return Response::json([...$result, 'categories' => CalendarDates::CATEGORIES]);
    }));

    // Past events are kept so the calendar shows the whole year; the home page
    // asks for upcoming ones only.
    $list = function (Request $req): array {
        $items = Db::read('calendarEvents');
        usort($items, function ($a, $b) {
            [$aStart, $aEnd] = CalendarDates::span($a);
            [$bStart, $bEnd] = CalendarDates::span($b);
            return CalendarDates::compare($aStart, $bStart) ?: CalendarDates::compare($aEnd, $bEnd);
        });
        if (!empty($req->query['upcoming'])) {
            $today = CalendarDates::todayAtSchool();
            $items = array_values(array_filter($items, fn($e) => CalendarDates::compare(CalendarDates::span($e)[1], $today) >= 0));
        }
        return array_map('public_calendar_event', $items);
    };
    // Students' calendar also shows community service events that have a date,
    // in their own colour, linking to where students register. (The admin list
    // is only the calendar's own events, which are what admins edit there.)
    $app->get('/api/calendar-events', [Auth::class, 'requireActiveStudent'], function (Request $req) use ($list) {
        $todayIso = CalendarDates::toIso(CalendarDates::todayAtSchool());
        $service = array_filter(ServiceEvents::forCalendar(), fn($e) => empty($req->query['upcoming']) || $e['endDate'] >= $todayIso);
        $all = [...$list($req), ...$service];
        usort($all, fn($a, $b) => strcmp($a['startDate'], $b['startDate']) ?: strcmp($a['endDate'], $b['endDate']));
        return Response::json(['calendarEvents' => $all, 'categories' => [...CalendarDates::CATEGORIES, ServiceEvents::CATEGORY]]);
    });
    $app->get('/api/admin/calendar-events', $admin, fn(Request $req) => Response::json(['calendarEvents' => $list($req), 'categories' => CalendarDates::CATEGORIES]));

    $app->post('/api/admin/calendar-events', $admin, function (Request $req) {
        $read = read_calendar_fields($req->body);
        if (isset($read['error'])) return Response::error($read['error'], 400);
        $fields = $read['fields'];
        $fields['year'] = ($fields['year'] ?? null) ?: CalendarDates::schoolYearYear(CalendarDates::monthIndex($fields['month']), CalendarDates::todayAtSchool());
        $item = without_empty_end_date(['id' => Util::uuid(), ...$fields, 'createdAt' => Util::nowIso()]);
        Db::write('calendarEvents', [...Db::read('calendarEvents'), $item]);
        return Response::json(['calendarEvent' => public_calendar_event($item)], 201);
    });

    $app->put('/api/admin/calendar-events/:id', $admin, function (Request $req) {
        $read = read_calendar_fields($req->body);
        if (isset($read['error'])) return Response::error($read['error'], 400);
        $fields = $read['fields'];
        $items = Db::read('calendarEvents');
        foreach ($items as &$item) {
            if ($item['id'] !== $req->params['id']) continue;
            // Without a year in the form, a changed date is read against today.
            $dateChanged = $fields['day'] !== $item['day'] || $fields['month'] !== $item['month'];
            if (empty($fields['year'])) {
                $fields['year'] = $dateChanged
                    ? CalendarDates::schoolYearYear(CalendarDates::monthIndex($fields['month']), CalendarDates::todayAtSchool())
                    : CalendarDates::eventYear($item);
            }
            $item = without_empty_end_date([...$item, ...$fields]);
            Db::write('calendarEvents', $items);
            return Response::json(['calendarEvent' => public_calendar_event($item)]);
        }
        return Response::error('Calendar event not found.', 404);
    });

    $app->delete('/api/admin/calendar-events/:id', $admin, Lists::delete('calendarEvents', 'Calendar event not found.'));
};

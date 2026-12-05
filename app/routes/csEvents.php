<?php
// Community service events ("Open opportunities"). StuCo posts its own in the
// admin panel; club leaders post their club's from the My Club Events page.
// Every event has a real date, and students register for them on the site.

const CS_EVENT_TEXT_MAX = ['title' => 200, 'description' => 2000, 'eventTime' => 60, 'location' => 120];
const CS_EVENT_SPOTS_MAX = 1000;
const CS_EVENT_IMAGES_MAX = 4;

function cs_event_registrations(string $eventId, ?array $all = null): array
{
    return array_values(array_filter($all ?? Db::read('csEventRegistrations'), fn($r) => $r['eventId'] === $eventId));
}

// Whether this viewer may see who registered: the coordinator, and the leaders
// of the hosting club. (Admins see it in the admin panel.)
function cs_event_can_see_registrations(?array $student, ?string $clubId): bool
{
    if (!$student) return false;
    if (CsHours::isCoordinator($student)) return true;
    foreach (ServiceEvents::ledClubs($student['id']) as $club) {
        if ($club['id'] === $clubId) return true;
    }
    return false;
}

// The hosting club's current name and logo, looked up each time so a renamed
// club or a new logo shows on its posts. $viewer is the student looking, for
// their own registration.
function public_cs_event(array $event, array $clubs, ?array $registrations = null, ?array $viewer = null): array
{
    $host = ServiceEvents::hostOf($event, $clubs);
    $club = $host['club'];
    $regs = cs_event_registrations($event['id'], $registrations);
    $count = count($regs);
    $day = $event['eventDay'] ?? '';
    $isPast = $day !== '' && $day < CsHours::schoolToday();
    $spots = !empty($event['spots']) ? $event['spots'] : null;
    $isFull = $spots && $count >= $spots;
    $registrationOpen = ($event['registrationOpen'] ?? true) !== false;
    $isRegistered = false;
    if ($viewer) {
        foreach ($regs as $r) if ($r['studentId'] === $viewer['id']) $isRegistered = true;
    }
    return [
        'id' => $event['id'],
        'title' => $event['title'],
        'club' => $host['name'],
        'clubId' => $club ? $club['id'] : null,
        'clubLogoUrl' => $host['logoUrl'],
        'host' => $host['isStuco'] ? 'stuco' : 'club',
        'eventDate' => $event['eventDate'] ?? null,
        'eventDay' => $day,
        'eventTime' => $event['eventTime'] ?? '',
        'location' => $event['location'] ?? '',
        'description' => $event['description'],
        'signupUrl' => $event['signupUrl'] ?? '',
        'images' => $event['images'] ?? [],
        'spots' => $spots,
        'registeredCount' => $count,
        'spotsLeft' => $spots ? max(0, $spots - $count) : null,
        // Why registering is not possible right now, if it is not.
        'closedReason' => !$registrationOpen ? 'Registration is closed.' : ($isPast ? 'This event has passed.' : ($isFull ? 'This event is full.' : '')),
        'registrationOpen' => $registrationOpen,
        'isPast' => $isPast,
        'isRegistered' => $isRegistered,
        'canSeeRegistrations' => cs_event_can_see_registrations($viewer, $club ? $club['id'] : null),
        'postedBy' => $event['postedBy'] ?? 'admin',
        'createdAt' => $event['createdAt'] ?? null,
    ];
}

function cs_event_registrant_list(string $eventId): array
{
    $students = array_column(Db::readStudents(), null, 'id');
    $regs = array_values(array_filter(cs_event_registrations($eventId), fn($r) => isset($students[$r['studentId']])));
    usort($regs, fn($a, $b) => strcmp($a['createdAt'], $b['createdAt']));
    return array_map(function ($r) use ($students) {
        $s = $students[$r['studentId']];
        return ['name' => Util::fullName($s), 'email' => $s['email'], 'grade' => Auth::publicStudent($s)['gradeLabel'], 'registeredAt' => $r['createdAt']];
    }, $regs);
}

// The details every event has, the same for StuCo's and club leaders'.
// Returns ['fields' => ...] or ['error' => ...].
function cs_event_details(?array $body): array
{
    $b = $body ?? [];
    if (!Util::isNonEmptyString($b['title'] ?? null)) return ['error' => 'Event title is required.'];
    if (!Util::isNonEmptyString($b['description'] ?? null)) return ['error' => 'Please describe the event.'];
    foreach (CS_EVENT_TEXT_MAX as $field => $max) {
        $value = $b[$field] ?? '';
        if (!is_string($value)) return ['error' => 'Please check the form and try again.'];
        if (Util::len(trim($value)) > $max) return ['error' => "$field must be $max characters or fewer."];
    }
    $day = $b['eventDay'] ?? null;
    if (!is_string($day) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return ['error' => 'Please choose the date of the event.'];
    }
    $spots = null;
    if (array_key_exists('spots', $b) && $b['spots'] !== null && $b['spots'] !== '') {
        if (!is_int($b['spots']) || $b['spots'] < 1 || $b['spots'] > CS_EVENT_SPOTS_MAX) {
            return ['error' => 'Spots must be a whole number from 1 to ' . CS_EVENT_SPOTS_MAX . ', or blank for no limit.'];
        }
        $spots = $b['spots'];
    }
    if ($linkError = Url::validateOptional($b['signupUrl'] ?? null, 'Extra sign-up link')) return ['error' => $linkError];

    return ['fields' => [
        'title' => trim($b['title']),
        'description' => trim($b['description']),
        'eventDay' => $day,
        'eventDate' => (new DateTimeImmutable($day))->format('M j, Y'),
        'eventTime' => trim($b['eventTime'] ?? ''),
        'location' => trim($b['location'] ?? ''),
        'spots' => $spots,
        'registrationOpen' => ($b['registrationOpen'] ?? true) !== false,
        'signupUrl' => Url::normalize($b['signupUrl'] ?? null),
    ]];
}

// A leader's event: one of the clubs they lead, plus the usual details.
function cs_leader_event(?array $body, array $ledClubs): array
{
    $club = Util::findBy($ledClubs, 'id', $body['clubId'] ?? null);
    if (!$club) return ['error' => 'Choose one of the clubs you lead.'];
    $details = cs_event_details($body);
    if (isset($details['error'])) return $details;
    return ['fields' => ['club' => $club['name'], 'clubId' => $club['id'], ...$details['fields']]];
}

// Removing an event also removes everyone's registration for it, and its pictures.
function cs_event_remove(string $id): bool
{
    $events = Db::read('csEvents');
    $removed = Util::findBy($events, 'id', $id);
    if (!$removed) return false;
    Db::write('csEvents', array_values(array_filter($events, fn($e) => $e['id'] !== $id)));
    foreach ($removed['images'] ?? [] as $img) Uploads::remove($img['url'], Uploads::EVENT_IMAGES);
    Db::write('csEventRegistrations', array_values(array_filter(Db::read('csEventRegistrations'), fn($r) => $r['eventId'] !== $id)));
    return true;
}

// The index of the event a club leader may change: one of a club they lead,
// including ones an admin posted for it. Null when there is none.
function cs_led_event_index(Request $req, array $events): ?int
{
    $ledIds = array_column(ServiceEvents::ledClubs($req->student['id']), 'id');
    foreach ($events as $i => $event) {
        if ($event['id'] !== $req->params['id']) continue;
        $club = Clubs::find(Db::read('clubs'), $event['club'] ?? '', $event['clubId'] ?? null);
        return $club && in_array($club['id'], $ledIds, true) ? $i : null;
    }
    return null;
}

function cs_any_event_index(Request $req, array $events): ?int
{
    foreach ($events as $i => $event) if ($event['id'] === $req->params['id']) return $i;
    return null;
}

function cs_by_newest(array $events): array
{
    usort($events, fn($a, $b) => (Util::msFromIso($b['createdAt'] ?? null) ?? 0) <=> (Util::msFromIso($a['createdAt'] ?? null) ?? 0));
    return $events;
}

// Up to four photos or posters per event, added one at a time, by the
// event's club leaders or by admins. $find gives the event's index or null.
function cs_event_add_image(Request $req, callable $find): Response
{
    if ($error = Uploads::receive($req, 'image', 8, Uploads::EVENT_IMAGES)) {
        return Response::error($error === 'File too large' ? 'Pictures must be 8 MB or smaller.' : $error, 400);
    }
    if (!$req->file) return Response::error('Choose a picture to upload.', 400);
    $events = Db::read('csEvents');
    $i = $find($req, $events);
    if ($i === null) {
        Uploads::discard($req);
        return Response::error('Event not found.', 404);
    }
    $images = $events[$i]['images'] ?? [];
    if (count($images) >= CS_EVENT_IMAGES_MAX) {
        Uploads::discard($req);
        return Response::error('An event can have up to ' . CS_EVENT_IMAGES_MAX . ' pictures.', 400);
    }
    $events[$i]['images'] = [...$images, ['url' => '/uploads/' . Uploads::EVENT_IMAGES . '/' . $req->file['filename']]];
    Db::write('csEvents', $events);
    return Response::json(['event' => public_cs_event($events[$i], Db::read('clubs'), null, $req->student)], 201);
}

function cs_event_remove_image(Request $req, callable $find): Response
{
    $events = Db::read('csEvents');
    $i = $find($req, $events);
    if ($i === null) return Response::error('Event not found.', 404);
    $url = is_string($req->input('url')) ? $req->input('url') : '';
    $images = $events[$i]['images'] ?? [];
    if (!in_array($url, array_column($images, 'url'), true)) return Response::error('Picture not found.', 404);
    $events[$i]['images'] = array_values(array_filter($images, fn($img) => $img['url'] !== $url));
    Db::write('csEvents', $events);
    Uploads::remove($url, Uploads::EVENT_IMAGES);
    return Response::json(['event' => public_cs_event($events[$i], Db::read('clubs'), null, $req->student)]);
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];
    $student = [Auth::class, 'requireActiveStudent'];
    $leader = function (Request $req): ?Response {
        if ($denied = Auth::requireActiveStudent($req)) return $denied;
        return ServiceEvents::ledClubs($req->student['id']) ? null : Response::error('Only club leaders can do this.', 403);
    };

    // ---- Admins (StuCo): post StuCo's own events ----

    // Students see upcoming events only: one whose date has passed drops off
    // the list (events posted with a free-text date always show).
    $app->get('/api/cs-events', $student, function (Request $req) {
        $clubs = Db::read('clubs');
        $registrations = Db::read('csEventRegistrations');
        $events = array_map(fn($e) => public_cs_event($e, $clubs, $registrations, $req->student), cs_by_newest(Db::read('csEvents')));
        return Response::json([
            'events' => array_values(array_filter($events, fn($e) => !$e['isPast'])),
            'canRegister' => !CsHours::isStaffRole($req->student['grade']),
        ]);
    });
    $app->get('/api/admin/cs-events', $admin, function () {
        $clubs = Db::read('clubs');
        $registrations = Db::read('csEventRegistrations');
        return Response::json(['events' => array_map(fn($e) => public_cs_event($e, $clubs, $registrations), cs_by_newest(Db::read('csEvents')))]);
    });

    $app->post('/api/admin/cs-events', $admin, function (Request $req) {
        $details = cs_event_details($req->body);
        if (isset($details['error'])) return Response::error($details['error'], 400);
        $fields = $details['fields'];
        if ($fields['eventDay'] < CsHours::schoolToday()) return Response::error('The event date has already passed.', 400);
        $event = [
            'id' => Util::uuid(),
            ...$fields,
            'host' => 'stuco',
            'club' => ServiceEvents::STUCO_HOST['name'],
            'clubId' => null,
            'postedBy' => 'admin',
            'createdAt' => Util::nowIso(),
        ];
        Db::write('csEvents', [...Db::read('csEvents'), $event]);
        return Response::json(['event' => public_cs_event($event, Db::read('clubs'))], 201);
    });

    $app->get('/api/admin/cs-events/:id/registrations', $admin, function (Request $req) {
        if (!Util::findBy(Db::read('csEvents'), 'id', $req->params['id'])) return Response::error('Event not found.', 404);
        return Response::json(['registrations' => cs_event_registrant_list($req->params['id'])]);
    });

    $app->put('/api/admin/cs-events/:id', $admin, function (Request $req) {
        $details = cs_event_details($req->body);
        if (isset($details['error'])) return Response::error($details['error'], 400);
        $events = Db::read('csEvents');
        $i = cs_any_event_index($req, $events);
        if ($i === null) return Response::error('Event not found.', 404);
        // A club leader's event belongs to their club; they change it from My
        // Club Events (admins can still remove it).
        if (($events[$i]['postedBy'] ?? null) === 'leader') {
            return Response::error("This is a club leader's event; they change it from My Club Events.", 409);
        }
        // Saving from the admin panel makes it StuCo's own event, including one
        // an admin first posted under a club's name before club leaders could post.
        $events[$i] = [...$events[$i], ...$details['fields'], 'host' => 'stuco', 'club' => ServiceEvents::STUCO_HOST['name'], 'clubId' => null];
        Db::write('csEvents', $events);
        return Response::json(['event' => public_cs_event($events[$i], Db::read('clubs'))]);
    });

    $app->delete('/api/admin/cs-events/:id', $admin, function (Request $req) {
        if (!cs_event_remove($req->params['id'])) return Response::error('Event not found.', 404);
        return Response::json(['ok' => true]);
    });

    // ---- Students: register for an event ----

    $app->post('/api/cs-events/:id/register', $student, RateLimit::limited('csHours', function (Request $req) {
        if (CsHours::isStaffRole($req->student['grade'])) return Response::error('Only student accounts register for events.', 403);
        $event = Util::findBy(Db::read('csEvents'), 'id', $req->params['id']);
        if (!$event) return Response::error('Event not found.', 404);
        $view = public_cs_event($event, Db::read('clubs'), null, $req->student);
        if ($view['isRegistered']) return Response::json(['event' => $view]);
        if ($view['closedReason']) return Response::error($view['closedReason'], 409);

        $registration = ['id' => Util::uuid(), 'eventId' => $event['id'], 'studentId' => $req->student['id'], 'createdAt' => Util::nowIso()];
        Db::write('csEventRegistrations', [...Db::read('csEventRegistrations'), $registration]);
        return Response::json(['event' => public_cs_event($event, Db::read('clubs'), null, $req->student)], 201);
    }));

    $app->delete('/api/cs-events/:id/register', $student, function (Request $req) {
        $event = Util::findBy(Db::read('csEvents'), 'id', $req->params['id']);
        if (!$event) return Response::error('Event not found.', 404);
        if (!empty($event['eventDay']) && $event['eventDay'] < CsHours::schoolToday()) return Response::error('This event has passed.', 409);
        $kept = array_filter(Db::read('csEventRegistrations'), fn($r) => !($r['eventId'] === $event['id'] && $r['studentId'] === $req->student['id']));
        Db::write('csEventRegistrations', array_values($kept));
        return Response::json(['event' => public_cs_event($event, Db::read('clubs'), null, $req->student)]);
    });

    // Who registered: for the coordinator and the hosting club's leaders.
    $app->get('/api/cs-events/:id/registrations', $student, function (Request $req) {
        $event = Util::findBy(Db::read('csEvents'), 'id', $req->params['id']);
        $club = $event ? Clubs::find(Db::read('clubs'), $event['club'] ?? '', $event['clubId'] ?? null) : null;
        if (!$event || !cs_event_can_see_registrations($req->student, $club ? $club['id'] : null)) {
            return Response::error('Event not found.', 404);
        }
        return Response::json(['registrations' => cs_event_registrant_list($event['id'])]);
    });

    // ---- Club leaders: post and manage their own club's events ----

    $app->get('/api/club-events', $leader, function (Request $req) {
        $ledClubs = ServiceEvents::ledClubs($req->student['id']);
        $ids = array_column($ledClubs, 'id');
        $clubs = Db::read('clubs');
        $registrations = Db::read('csEventRegistrations');
        $events = array_map(fn($e) => public_cs_event($e, $clubs, $registrations, $req->student), Db::read('csEvents'));
        $events = array_values(array_filter($events, fn($e) => in_array($e['clubId'], $ids, true)));
        usort($events, fn($a, $b) => strcmp($b['eventDay'] ?: $b['createdAt'], $a['eventDay'] ?: $a['createdAt']));
        return Response::json([
            'clubs' => array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'logoUrl' => $c['logoUrl'] ?? ''], $ledClubs),
            'events' => array_map(fn($e) => [...$e, 'registrations' => cs_event_registrant_list($e['id'])], $events),
            'today' => CsHours::schoolToday(),
        ]);
    });

    $app->post('/api/club-events', $leader, RateLimit::limited('csHours', function (Request $req) {
        $result = cs_leader_event($req->body, ServiceEvents::ledClubs($req->student['id']));
        if (isset($result['error'])) return Response::error($result['error'], 400);
        if ($result['fields']['eventDay'] < CsHours::schoolToday()) return Response::error('The event date has already passed.', 400);
        $event = ['id' => Util::uuid(), ...$result['fields'], 'postedBy' => 'leader', 'postedById' => $req->student['id'], 'createdAt' => Util::nowIso()];
        Db::write('csEvents', [...Db::read('csEvents'), $event]);
        return Response::json(['event' => public_cs_event($event, Db::read('clubs'), null, $req->student)], 201);
    }));

    $app->put('/api/club-events/:id', $leader, RateLimit::limited('csHours', function (Request $req) {
        $events = Db::read('csEvents');
        $i = cs_led_event_index($req, $events);
        if ($i === null) return Response::error('Event not found.', 404);
        $result = cs_leader_event($req->body, ServiceEvents::ledClubs($req->student['id']));
        if (isset($result['error'])) return Response::error($result['error'], 400);
        $events[$i] = [...$events[$i], ...$result['fields']];
        Db::write('csEvents', $events);
        return Response::json(['event' => public_cs_event($events[$i], Db::read('clubs'), null, $req->student)]);
    }));

    $app->post('/api/club-events/:id/images', $leader, RateLimit::limited('csHours', fn(Request $req) => cs_event_add_image($req, 'cs_led_event_index')));
    $app->delete('/api/club-events/:id/images', $leader, fn(Request $req) => cs_event_remove_image($req, 'cs_led_event_index'));
    $app->post('/api/admin/cs-events/:id/images', $admin, fn(Request $req) => cs_event_add_image($req, 'cs_any_event_index'));
    $app->delete('/api/admin/cs-events/:id/images', $admin, fn(Request $req) => cs_event_remove_image($req, 'cs_any_event_index'));

    $app->delete('/api/club-events/:id', $leader, function (Request $req) {
        $events = Db::read('csEvents');
        $i = cs_led_event_index($req, $events);
        if ($i === null) return Response::error('Event not found.', 404);
        cs_event_remove($events[$i]['id']);
        return Response::json(['ok' => true]);
    });

    // ---- Admins: who leads which club ----

    $app->get('/api/admin/club-leaders', $admin, function () {
        $students = array_column(Db::readStudents(), null, 'id');
        $clubs = array_column(Db::read('clubs'), null, 'id');
        $leaders = [];
        foreach (Db::read('clubLeaders') as $l) {
            if (!isset($students[$l['studentId']], $clubs[$l['clubId']])) continue;
            $s = $students[$l['studentId']];
            $leaders[] = ['studentId' => $l['studentId'], 'clubId' => $l['clubId'], 'name' => Util::fullName($s), 'email' => $s['email'], 'club' => $clubs[$l['clubId']]['name']];
        }
        $collator = new Collator('en');
        usort($leaders, fn($a, $b) => $collator->compare($a['club'], $b['club']) ?: $collator->compare($a['name'], $b['name']));
        return Response::json(['leaders' => $leaders]);
    });

    $app->post('/api/admin/club-leaders', $admin, function (Request $req) {
        $email = is_string($req->input('email')) ? trim($req->input('email')) : '';
        $student = $email !== '' ? Db::findByEmail($email) : null;
        if (!$student) return Response::error('No account has that email. Create the account first.', 404);
        $club = Util::findBy(Db::read('clubs'), 'id', $req->input('clubId'));
        if (!$club) return Response::error('Choose a club.', 400);
        $leaders = Db::read('clubLeaders');
        $exists = array_filter($leaders, fn($l) => $l['studentId'] === $student['id'] && $l['clubId'] === $club['id']);
        if (!$exists) {
            $leaders[] = ['id' => "{$student['id']}:{$club['id']}", 'studentId' => $student['id'], 'clubId' => $club['id'], 'createdAt' => Util::nowIso()];
            Db::write('clubLeaders', $leaders);
            Db::logAuditEvent(Auth::adminUsername(), 'club_leader.add', ['email' => $student['email'], 'club' => $club['name']]);
        }
        return Response::json(['ok' => true], 201);
    });

    $app->delete('/api/admin/club-leaders/:studentId/:clubId', $admin, function (Request $req) {
        ['studentId' => $studentId, 'clubId' => $clubId] = $req->params;
        $leaders = Db::read('clubLeaders');
        $kept = array_values(array_filter($leaders, fn($l) => !($l['studentId'] === $studentId && $l['clubId'] === $clubId)));
        if (count($kept) === count($leaders)) return Response::error('Not found.', 404);
        Db::write('clubLeaders', $kept);
        $student = Db::findById($studentId);
        Db::logAuditEvent(Auth::adminUsername(), 'club_leader.remove', ['email' => $student ? $student['email'] : null, 'clubId' => $clubId]);
        return Response::json(['ok' => true]);
    });
};

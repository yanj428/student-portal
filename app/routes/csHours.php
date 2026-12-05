<?php
// Community service hours: students' project reports, their evidence files,
// and the coordinator's review.

// A report follows the school's Project Report form: what the need was, the
// goal, how it was investigated and planned (for a project the student
// planned themselves), what they did with evidence, a reflection, the hours
// broken down by task, and the advisor who can confirm it.
const CS_LIMITS = ['title' => 120, 'organization' => 120, 'need' => 2000, 'goal' => 2000, 'investigationSummary' => 2000, 'investigationEvidence' => 2000, 'planningSummary' => 2000, 'actionSummary' => 3000, 'reflection' => 3000, 'advisorName' => 100, 'advisorContact' => 200, 'task' => 120];
const CS_SDGS_MAX = 3;
const CS_LINKS_MAX = 5;
const CS_EVIDENCE_MAX = 10;
const CS_TASKS_MAX = 30;
const CS_REPORT_HOURS_MAX = 300;
const CS_NOTE_MAX = 500;
const CS_TARGET_MAX = 1000;
const CS_BULK_MAX = 100;
const CS_QUESTION = [
    'title' => 'the project title',
    'need' => 'what the need in the community is',
    'goal' => 'the goal of the project',
    'investigationSummary' => 'the investigation summary',
    'planningSummary' => 'the planning summary',
    'actionSummary' => 'what you did',
    'reflection' => 'your reflection',
    'advisorName' => 'your advisor',
];
const CS_STATUS_LABEL = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Not approved'];

function cs_targets(): array
{
    return CsHours::targetsFrom(Db::read('csHourTargets'));
}

function cs_clubs(): array
{
    return array_values(array_filter(Db::read('clubs'), fn($c) => $c['type'] === 'community-service'));
}

function is_quarter_hours(mixed $n): bool
{
    return (is_int($n) || is_float($n)) && is_finite($n) && round($n * 4) == $n * 4;
}

function is_whole_number(mixed $n): bool
{
    return is_int($n) || (is_float($n) && is_finite($n) && floor($n) == $n);
}

function cs_valid_date(mixed $value): bool
{
    return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

// Returns ['report' => ...] or ['error' => ...]. $studentId is whose evidence may be attached.
function read_cs_report(mixed $body, string $studentId): array
{
    if (!is_array($body)) return ['error' => 'Please fill in the form.'];
    $report = [];

    $planned = ($body['planned'] ?? null) === true;
    $textFields = [
        ['title', true], ['organization', false], ['need', true], ['goal', true],
        ['investigationSummary', $planned], ['investigationEvidence', false], ['planningSummary', $planned],
        ['actionSummary', true], ['reflection', true], ['advisorName', true], ['advisorContact', false],
    ];
    foreach ($textFields as [$key, $required]) {
        $value = $body[$key] ?? '';
        if (!is_string($value)) return ['error' => 'Please check the form and try again.'];
        $value = trim($value);
        if ($required && $value === '') return ['error' => 'Please fill in ' . CS_QUESTION[$key] . '.'];
        if (Util::len($value) > CS_LIMITS[$key]) return ['error' => 'One of your answers is too long (max ' . CS_LIMITS[$key] . ' characters).'];
        $report[$key] = $value;
    }
    $report['planned'] = $planned;
    if (!$planned) {
        $report['investigationSummary'] = '';
        $report['investigationEvidence'] = '';
        $report['planningSummary'] = '';
    }

    // Who it was with: one of the school's community service clubs, another
    // organization (typed), or neither for the student's own project.
    $report['clubId'] = '';
    if (!empty($body['clubId'])) {
        $club = Util::findBy(cs_clubs(), 'id', $body['clubId']);
        if (!$club) return ['error' => 'Please choose one of the community service clubs.'];
        $report['clubId'] = $club['id'];
        $report['clubName'] = $club['name'];
        $report['organization'] = '';
    }

    $startDate = $body['startDate'] ?? null;
    if (!cs_valid_date($startDate)) return ['error' => 'Please choose the date of the project.'];
    $endDate = !empty($body['endDate']) ? $body['endDate'] : '';
    if ($endDate !== '' && !cs_valid_date($endDate)) return ['error' => 'Please check the end date.'];
    $today = CsHours::schoolToday();
    if ($startDate > $today || ($endDate !== '' && $endDate > $today)) return ['error' => 'Project dates cannot be in the future.'];
    if ($startDate < '2000-01-01') return ['error' => 'Please check the project date.'];
    if ($endDate !== '' && $endDate < $startDate) return ['error' => 'The end date is before the start date.'];
    $report['date'] = $startDate;
    $report['endDate'] = $endDate === $startDate ? '' : $endDate;

    $sdgs = is_array($body['sdgs'] ?? null) && array_is_list($body['sdgs']) ? $body['sdgs'] : [];
    if (!$sdgs) return ['error' => 'Choose at least one cause (UN goal) your project helped.'];
    $validSdg = fn($n) => is_whole_number($n) && $n >= 1 && $n <= count(Sdgs::NAMES);
    if (count($sdgs) > CS_SDGS_MAX || array_filter($sdgs, fn($n) => !$validSdg($n))) return ['error' => 'Choose up to ' . CS_SDGS_MAX . ' causes.'];
    $report['sdgs'] = array_values(array_unique(array_map('intval', $sdgs)));

    $links = is_array($body['links'] ?? null) ? array_values(array_filter($body['links'], 'Util::isNonEmptyString')) : [];
    if (count($links) > CS_LINKS_MAX) return ['error' => 'Add up to ' . CS_LINKS_MAX . ' links.'];
    foreach ($links as $link) {
        if ($error = Url::validateOptional($link, 'Each evidence link', allowHttp: true)) return ['error' => $error];
    }
    $report['links'] = array_map([Url::class, 'normalize'], $links);

    $evidence = is_array($body['evidence'] ?? null) && array_is_list($body['evidence']) ? $body['evidence'] : [];
    if (count($evidence) > CS_EVIDENCE_MAX) return ['error' => 'Attach up to ' . CS_EVIDENCE_MAX . ' files.'];
    $report['evidence'] = [];
    foreach ($evidence as $item) {
        $stored = is_array($item) && is_string($item['id'] ?? null) ? CsEvidence::find($item['id']) : null;
        if (!$stored || $stored['studentId'] !== $studentId) return ['error' => 'One of the attached files could not be found. Please attach it again.'];
        $section = ($item['section'] ?? null) === 'planning' && $planned ? 'planning' : 'action';
        if (!Util::findBy($report['evidence'], 'id', $stored['id'])) $report['evidence'][] = ['id' => $stored['id'], 'section' => $section];
    }
    if (!$report['links'] && !Util::findBy($report['evidence'], 'section', 'action')) {
        return ['error' => 'Add evidence of what you did: a photo, a certificate or a link.'];
    }

    $tasks = is_array($body['tasks'] ?? null) && array_is_list($body['tasks']) ? $body['tasks'] : [];
    if (!$tasks) return ['error' => 'Break your hours down into at least one task.'];
    if (count($tasks) > CS_TASKS_MAX) return ['error' => 'Add up to ' . CS_TASKS_MAX . ' tasks.'];
    $report['tasks'] = [];
    foreach ($tasks as $task) {
        $name = is_array($task) && is_string($task['task'] ?? null) ? trim($task['task']) : '';
        if ($name === '') return ['error' => 'Each task needs a short description.'];
        if (Util::len($name) > CS_LIMITS['task']) return ['error' => 'Task descriptions must be ' . CS_LIMITS['task'] . ' characters or fewer.'];
        $hours = $task['hours'] ?? null;
        if (!is_quarter_hours($hours) || $hours <= 0) {
            return ['error' => "Check the hours for \"$name\": they must be more than 0, in whole, half or quarter hours (for example 1.5)."];
        }
        $report['tasks'][] = ['task' => $name, 'hours' => $hours];
    }
    $report['hours'] = CsHours::round2(array_sum(array_column($report['tasks'], 'hours')));
    // Only there to catch a typo like 600 instead of 60.
    if ($report['hours'] > CS_REPORT_HOURS_MAX) {
        return ['error' => 'One report can have at most ' . CS_REPORT_HOURS_MAX . ' hours. Please check the numbers, or split a longer project into separate reports.'];
    }
    return ['report' => $report];
}

// The full report as the student or coordinator sees it. The coordinator's
// note is only shown to the student once there is a decision to explain.
function cs_report_view(array $entry, bool $forStudent, ?string $currentGrade = null): array
{
    $club = !empty($entry['clubId']) ? Util::findBy(cs_clubs(), 'id', $entry['clubId']) : null;
    $evidence = [];
    foreach ($entry['evidence'] ?? [] as $ref) {
        $stored = CsEvidence::find($ref['id']);
        if ($stored) $evidence[] = ['id' => $stored['id'], 'section' => $ref['section'], 'name' => $stored['name'], 'mimetype' => $stored['mimetype'], 'url' => "/api/cs-hours/evidence/{$stored['id']}"];
    }
    $view = [
        'id' => $entry['id'],
        'title' => $entry['title'] ?? null,
        'clubId' => $entry['clubId'] ?? '',
        'clubName' => $club ? $club['name'] : ($entry['clubName'] ?? ''),
        'organization' => $entry['organization'] ?? '',
        'date' => $entry['date'] ?? null,
        'endDate' => $entry['endDate'] ?? '',
        'sdgs' => array_map(fn($n) => ['number' => $n, 'name' => Sdgs::NAMES[$n - 1] ?? null, 'url' => Sdgs::badges([$n])[0]['url'] ?? ''], $entry['sdgs'] ?? []),
        'need' => $entry['need'] ?? null,
        'goal' => $entry['goal'] ?? null,
        'planned' => !empty($entry['planned']),
        'investigationSummary' => $entry['investigationSummary'] ?? '',
        'investigationEvidence' => $entry['investigationEvidence'] ?? '',
        'planningSummary' => $entry['planningSummary'] ?? '',
        'actionSummary' => $entry['actionSummary'] ?? null,
        'links' => $entry['links'] ?? [],
        'evidence' => $evidence,
        'reflection' => $entry['reflection'] ?? null,
        'tasks' => $entry['tasks'] ?? [],
        'hours' => $entry['hours'],
        'advisorName' => $entry['advisorName'] ?? null,
        'advisorContact' => $entry['advisorContact'] ?? '',
        // Hours the coordinator recorded without a project report have nothing to open.
        'hasReport' => !empty($entry['need']) || !empty($entry['actionSummary']) || !empty($entry['reflection']),
        'status' => $entry['status'],
        'grade' => $currentGrade ? CsHours::entryGrade($entry, $currentGrade) : null,
        'approvedBy' => $entry['status'] === 'approved' ? (($entry['approvedBy'] ?? '') ?: CsHours::initialsOf($entry['reviewedBy'] ?? '')) : '',
        // A decision the student has not seen yet (cleared when they open Community Service).
        'isNew' => $forStudent && $entry['status'] !== 'pending' && ($entry['studentSeen'] ?? null) === false,
        'note' => $forStudent && $entry['status'] === 'pending' ? '' : ($entry['note'] ?? ''),
        'createdAt' => $entry['createdAt'] ?? null,
    ];
    if (!$forStudent) {
        $view['reviewedBy'] = $entry['reviewedBy'] ?? '';
        $view['reviewedAt'] = $entry['reviewedAt'] ?? '';
        $view['studentId'] = $entry['studentId'];
    }
    return $view;
}

// Only high school students (Grades 9-12) log hours; teachers, staff and
// Grades 6-8 have none to log.
function require_hour_logger(Request $req): ?Response
{
    if ($denied = Auth::requireActiveStudent($req)) return $denied;
    if (!CsHours::logsServiceHours($req->student['grade'])) return Response::error('Service hours are logged by students in Grades 9 to 12.', 403);
    return null;
}

function require_cs_coordinator(Request $req): ?Response
{
    if ($denied = Auth::requireActiveStudent($req)) return $denied;
    if (!CsHours::isCoordinator($req->student)) return Response::error('Only the community service coordinator can do this.', 403);
    return null;
}

// An approved report is the coordinator's record and stays as approved. A
// pending or not-approved one can be fixed, which sends it back for review.
// Returns the index of the entry in $entries, or the response to send.
function find_own_changeable(Request $req, array $entries): int|Response
{
    foreach ($entries as $i => $e) {
        if ($e['id'] !== $req->params['id'] || $e['studentId'] !== $req->student['id']) continue;
        if ($e['status'] === 'approved') {
            return Response::error('Approved reports cannot be changed. Ask the community service coordinator if something is wrong.', 409);
        }
        return $i;
    }
    return Response::error('Report not found.', 404);
}

// A spreadsheet cell starting with one of these runs as a formula when the
// file is opened in Excel or Sheets, so a student typing "=HYPERLINK(...)" as
// their project title would otherwise end up run on the teacher's computer.
function csv_cell(mixed $value): string
{
    $cell = match (true) {
        $value === null => '',
        is_bool($value) => $value ? 'true' : 'false',
        default => (string) $value,
    };
    if (preg_match('/^[=+\-@\t\r]/', $cell)) $cell = "'$cell";
    return preg_match('/[",\r\n]/', $cell) ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
}

return function (App $app): void {
    $student = [Auth::class, 'requireActiveStudent'];
    $logger = 'require_hour_logger';
    $coordinator = 'require_cs_coordinator';
    $collator = Collator::create('en');

    // ---- The report form's choices ----

    $app->get('/api/cs-hours/options', $student, function () use ($collator) {
        $clubs = cs_clubs();
        usort($clubs, fn($a, $b) => $collator->compare($a['name'], $b['name']));
        return Response::json([
            'clubs' => array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'sdgs' => $c['sdgs'] ?? [], 'advisor' => $c['advisor'] ?? '', 'logoUrl' => $c['logoUrl'] ?? ''], $clubs),
            'sdgs' => Sdgs::all(),
            'today' => CsHours::schoolToday(),
        ]);
    });

    // ---- Evidence files ----

    $app->post('/api/cs-hours/evidence', $logger, RateLimit::limited('csHours', function (Request $req) {
        $received = CsEvidence::receive();
        if ($received instanceof Response) return $received;
        $item = CsEvidence::save($req->student['id'], ...$received);
        return Response::json(['evidence' => ['id' => $item['id'], 'name' => $item['name'], 'mimetype' => $item['mimetype'], 'url' => "/api/cs-hours/evidence/{$item['id']}"]], 201);
    }));

    // Only the student who uploaded a file and the coordinator can open it.
    $app->get('/api/cs-hours/evidence/:id', $student, function (Request $req) {
        $item = CsEvidence::find($req->params['id']);
        if (!$item || ($item['studentId'] !== $req->student['id'] && !CsHours::isCoordinator($req->student))) {
            return Response::error('File not found.', 404);
        }
        $path = CsEvidence::fileFor($item);
        if (!is_file($path)) return Response::error('File not found.', 404);
        $isPdf = $item['mimetype'] === 'application/pdf';
        // A PDF is downloaded rather than opened on our own site, and nothing in
        // either kind of file may run as part of our pages.
        return Response::file($path, $item['mimetype'])
            ->header('Content-Disposition', ($isPdf ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^\w.\- ]/', '_', $item['name']) . '"')
            ->header('Content-Security-Policy', "default-src 'none'; sandbox")
            ->header('Cache-Control', 'private, max-age=3600');
    });

    // ---- Students: their own reports ----

    // ?seen=1 is sent by the Community Service page: once the student has seen
    // a decision there, it no longer counts as new. The home page widget reads
    // the same data without it, so a reply stays "new" until it is really read.
    $app->get('/api/cs-hours', $logger, function (Request $req) {
        $all = Db::read('csHours');
        $mine = array_filter($all, fn($e) => $e['studentId'] === $req->student['id']);
        usort($mine, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? '') ?: strcmp($b['createdAt'] ?? '', $a['createdAt'] ?? ''));
        $views = array_map(fn($e) => cs_report_view($e, true, $req->student['grade']), $mine);
        if (($req->query['seen'] ?? null) === '1' && array_filter($mine, fn($e) => ($e['studentSeen'] ?? null) === false)) {
            Db::write('csHours', array_map(fn($e) => $e['studentId'] === $req->student['id'] ? [...$e, 'studentSeen' => true] : $e, $all));
        }
        return Response::json([
            'entries' => $views,
            'totals' => CsHours::totals($mine),
            'gradeTotals' => CsHours::gradeTotals($mine, $req->student['grade']),
            'targets' => cs_targets(),
            'today' => CsHours::schoolToday(),
        ]);
    });

    $app->post('/api/cs-hours', $logger, RateLimit::limited('csHours', function (Request $req) {
        $read = read_cs_report($req->body, $req->student['id']);
        if (isset($read['error'])) return Response::error($read['error'], 400);
        $now = Util::nowIso();
        $entry = ['id' => Util::uuid(), 'studentId' => $req->student['id'], ...$read['report'], 'status' => 'pending', 'note' => '', 'createdAt' => $now, 'updatedAt' => $now];
        Db::write('csHours', [...Db::read('csHours'), $entry]);
        CsEvidence::syncAttached($req->student['id'], array_column($entry['evidence'], 'id'), []);
        return Response::json(['entry' => cs_report_view($entry, true)], 201);
    }));

    $app->put('/api/cs-hours/:id', $logger, RateLimit::limited('csHours', function (Request $req) {
        $entries = Db::read('csHours');
        $i = find_own_changeable($req, $entries);
        if ($i instanceof Response) return $i;
        $read = read_cs_report($req->body, $req->student['id']);
        if (isset($read['error'])) return Response::error($read['error'], 400);

        $before = array_column($entries[$i]['evidence'] ?? [], 'id');
        $entry = [...$entries[$i], ...$read['report'], 'status' => 'pending', 'note' => '', 'reviewedBy' => '', 'reviewedAt' => '', 'updatedAt' => Util::nowIso()];
        if (!$read['report']['clubId']) unset($entry['clubName']);
        $entries[$i] = $entry;
        Db::write('csHours', $entries);
        CsEvidence::syncAttached($req->student['id'], array_column($entry['evidence'], 'id'), $before);
        return Response::json(['entry' => cs_report_view($entry, true)]);
    }));

    $app->delete('/api/cs-hours/:id', $logger, function (Request $req) {
        $entries = Db::read('csHours');
        $i = find_own_changeable($req, $entries);
        if ($i instanceof Response) return $i;
        $entry = $entries[$i];
        unset($entries[$i]);
        Db::write('csHours', array_values($entries));
        CsEvidence::syncAttached($req->student['id'], [], array_column($entry['evidence'] ?? [], 'id'));
        return Response::json(['ok' => true]);
    });

    // ---- The coordinator: review everyone's reports ----

    $app->get('/api/cs-hours/review', $coordinator, function () {
        $yearStart = CsHours::schoolYearStart();
        $students = array_values(array_filter(Db::readStudents(), fn($s) => CsHours::logsServiceHours($s['grade'])));
        $gradeOf = array_column($students, 'grade', 'id');
        $entries = array_values(array_filter(Db::read('csHours'), fn($e) => isset($gradeOf[$e['studentId']])));
        return Response::json([
            'students' => array_map(function ($s) use ($entries, $yearStart) {
                $pub = Auth::publicStudent($s);
                $own = array_filter($entries, fn($e) => $e['studentId'] === $s['id']);
                return [
                    'id' => $s['id'], 'fullName' => $pub['fullName'], 'email' => $s['email'], 'grade' => $s['grade'],
                    'gradeLabel' => $pub['gradeLabel'], 'gradeNumber' => CsHours::gradeNumber($s['grade']), ...CsHours::totals($own, $yearStart),
                ];
            }, $students),
            'entries' => array_map(fn($e) => cs_report_view($e, false, $gradeOf[$e['studentId']]), $entries),
            'targets' => cs_targets(),
            'yearStart' => $yearStart,
        ]);
    });

    // Approves several reports at once. Body: { items: [{ id, note }] }; each
    // report keeps whatever note the coordinator typed on its own card.
    $app->post('/api/cs-hours/review/approve-many', $coordinator, function (Request $req) {
        $items = $req->input('items');
        if (!is_array($items) || !array_is_list($items) || !$items) return Response::error('Choose at least one report.', 400);
        if (count($items) > CS_BULK_MAX) return Response::error('Approve up to ' . CS_BULK_MAX . ' reports at a time.', 400);

        $entries = Db::read('csHours');
        $indexById = array_flip(array_column($entries, 'id'));
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !isset($indexById[$item['id']])) {
                return Response::error('One of the reports was not found. Reload the page and try again.', 404);
            }
            if (array_key_exists('note', $item) && (!is_string($item['note']) || Util::len(trim($item['note'])) > CS_NOTE_MAX)) {
                return Response::error('Notes must be ' . CS_NOTE_MAX . ' characters or fewer.', 400);
            }
        }
        $reviewedBy = Util::fullName($req->student);
        $reviewedAt = Util::nowIso();
        foreach ($items as $item) {
            $i = $indexById[$item['id']];
            $entries[$i] = [...$entries[$i], 'status' => 'approved', 'note' => trim($item['note'] ?? ''), 'approvedBy' => '', 'reviewedBy' => $reviewedBy, 'reviewedAt' => $reviewedAt, 'studentSeen' => false];
        }
        Db::write('csHours', $entries);
        return Response::json(['approved' => count($items)]);
    });

    // The coordinator can also change a decision later, for example after
    // hearing back from the advisor.
    foreach (['approve' => 'approved', 'reject' => 'rejected'] as $action => $status) {
        $app->post("/api/cs-hours/review/:id/$action", $coordinator, function (Request $req) use ($status) {
            $note = $req->input('note');
            $note = is_string($note) ? trim($note) : '';
            if (Util::len($note) > CS_NOTE_MAX) return Response::error('The note must be ' . CS_NOTE_MAX . ' characters or fewer.', 400);
            $entries = Db::read('csHours');
            foreach ($entries as &$entry) {
                if ($entry['id'] !== $req->params['id']) continue;
                $entry = [...$entry, 'status' => $status, 'note' => $note, 'approvedBy' => '', 'reviewedBy' => Util::fullName($req->student), 'reviewedAt' => Util::nowIso(), 'studentSeen' => false];
                Db::write('csHours', $entries);
                return Response::json(['ok' => true]);
            }
            return Response::error('Report not found.', 404);
        });
    }

    // Body: { total: 100, yearly: 25 }: the hours needed to graduate and the
    // hours recommended each school year.
    $app->put('/api/cs-hours/review/targets', $coordinator, function (Request $req) {
        $labels = ['total' => 'Hours to graduate', 'yearly' => 'Recommended hours per year'];
        $rows = [];
        foreach ($labels as $key => $label) {
            $value = $req->input($key);
            if (!is_quarter_hours($value) || $value <= 0 || $value > CS_TARGET_MAX) {
                return Response::error("$label must be a number of hours from 1 to " . CS_TARGET_MAX . '.', 400);
            }
            $rows[] = ['id' => $key, 'hours' => $value];
        }
        Db::write('csHourTargets', $rows);
        return Response::json(['targets' => CsHours::targetsFrom($rows)]);
    });

    $app->get('/api/cs-hours/export.csv', $coordinator, function () use ($collator) {
        $students = array_column(Db::readStudents(), null, 'id');
        $rows = [];
        foreach (Db::read('csHours') as $e) {
            $s = $students[$e['studentId']] ?? null;
            if ($s) $rows[] = ['e' => cs_report_view($e, false, $s['grade']), 's' => $s];
        }
        usort($rows, fn($a, $b) => $collator->compare(Util::fullName($a['s']), Util::fullName($b['s'])) ?: strcmp($a['e']['date'] ?? '', $b['e']['date'] ?? ''));

        $header = ['Student', 'Email', 'Grade', 'Project title', 'Club or organization', 'Start date', 'End date', 'Hours', 'UN goals',
            'Need in the community', 'Goal', 'Action summary', 'Reflection', 'Hours by task', 'Advisor', 'Advisor contact',
            'Status', 'Note', 'Reviewed by', 'Admin initials', 'Reviewed on', 'Submitted on', 'Grade at project'];
        $lines = [$header];
        foreach ($rows as ['e' => $e, 's' => $s]) {
            $lines[] = [
                Util::fullName($s), $s['email'], $s['grade'], $e['title'], ($e['clubName'] ?: $e['organization']) ?: 'Own project', $e['date'], $e['endDate'], $e['hours'],
                implode('; ', array_map(fn($g) => "{$g['number']}. {$g['name']}", $e['sdgs'])), $e['need'], $e['goal'], $e['actionSummary'], $e['reflection'],
                implode('; ', array_map(fn($t) => "{$t['task']} ({$t['hours']})", $e['tasks'])), $e['advisorName'], $e['advisorContact'],
                CS_STATUS_LABEL[$e['status']] ?? $e['status'], $e['note'], $e['reviewedBy'], $e['approvedBy'],
                $e['reviewedAt'] ? substr($e['reviewedAt'], 0, 10) : '', substr((string) $e['createdAt'], 0, 10), $e['grade'],
            ];
        }
        $res = new Response();
        $res->headers['Content-Type'] = 'text/csv; charset=utf-8';
        $res->headers['Content-Disposition'] = 'attachment; filename="service-hours-' . CsHours::schoolToday() . '.csv"';
        // The BOM makes Excel read Thai names and other non-English text correctly.
        $res->body = "\u{FEFF}" . implode("\r\n", array_map(fn($cells) => implode(',', array_map('csv_cell', $cells)), $lines)) . "\r\n";
        return $res;
    });
};

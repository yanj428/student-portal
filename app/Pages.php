<?php
// The student pages, drawn on the server so the right name, menu and badges
// are there from the first paint.

final class Pages
{
    private const PAGES = [
        '/' => 'home',
        '/announcements' => 'announcements',
        '/upcoming-events' => 'upcoming-events',
        '/community-service' => 'community-service',
        '/lunch-schedule' => 'lunch-schedule',
        '/student-voice' => 'student-voice',
        '/school-calendar' => 'school-calendar',
        '/clubs' => 'clubs',
        '/quick-links' => 'quick-links',
        '/meet-council' => 'meet-council',
        // The community service project report form (new, or ?id= to fix one).
        '/service-report' => 'service-report',
        // Only the coordinator has this page.
        '/service-hours' => 'service-hours',
        // Club leaders post and manage their club's community service events here.
        '/club-events' => 'club-events',
    ];

    // The page for this request, or null when it isn't one of these pages.
    public static function render(Request $req): ?Response
    {
        if (!in_array($req->method, ['GET', 'HEAD'], true) || !isset(self::PAGES[$req->path])) return null;
        $view = self::PAGES[$req->path];

        $gate = self::signedInStudent();
        if ($gate instanceof Response) return $gate;
        [$row, $student] = $gate;

        $logsHours = CsHours::logsServiceHours($student['grade']);
        // Anyone else who follows a link to these lands on Community Service.
        if ($view === 'service-report' && !$logsHours) return Response::redirect('/community-service');
        if ($view === 'service-hours' && !$student['csCoordinator']) return Response::redirect('/community-service');
        $ledClubs = self::ledClubs($student['id']);
        if ($view === 'club-events' && !$ledClubs) return Response::redirect('/community-service');

        $vars = ['student' => $student, 'navBadges' => CsHours::navBadges($row, Db::read('csHours')), 'logsHours' => $logsHours, 'ledClubs' => $ledClubs];
        if ($view === 'home') $vars['homeLayout'] = HomeLayout::resolve(Db::getHomeLayout($student['id']));
        return Response::html(View::render("pages/$view", $vars));
    }

    // Club leaders get a My Club Events page for posting their club's events.
    public static function ledClubs(string $studentId): array
    {
        return array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name']], ServiceEvents::ledClubs($studentId));
    }

    // Gates a page before any HTML is sent: to the sign-in page without a
    // session, or to the change-password page if the account still needs
    // one, so there's no flash of page content to hide afterwards. Returns
    // [account row, public account] or the redirect.
    public static function signedInStudent(): array|Response
    {
        $studentId = Session::get('studentId');
        if (!$studentId) return Response::redirect('/login');
        if (Auth::sessionExpired(Config::$studentSessionAbsoluteMinutes, 'studentLoginAt')) {
            Session::endRole('student');
            return Response::redirect('/login');
        }
        $row = Db::findById($studentId);
        $student = $row ? Auth::publicStudent($row) : null;
        if (!$student || $student['locked']) {
            Session::endRole('student');
            return Response::redirect('/login');
        }
        if ($student['mustChangePassword']) return Response::redirect('/change-password');
        return [$row, $student];
    }
}

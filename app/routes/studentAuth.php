<?php
// Student sign-in, sign-out, "who am I" and changing your own password.

return function (App $app): void {
    $app->post('/api/login', fn(Request $req) => RateLimit::wrap('studentLogin', $req, function () use ($req) {
        $email = $req->input('email');
        $password = $req->input('password');
        $ip = $req->ip;

        if (!is_string($email) || !is_string($password) || $email === '' || $password === '') {
            return Response::error('Email and password are required.', 400);
        }

        // Checked before looking the account up, with the same response either
        // way, so a lockout can't be used to find out which emails have accounts.
        $lock = Db::getLockStatus($email);
        if ($lock['locked']) return Auth::lockedResponse($email, $ip, $lock['lockedUntil']);

        $student = Db::findByEmail($email);
        // A real bcrypt comparison even for an unknown email, so both cases
        // take the same time and timing can't reveal which emails exist.
        $matches = password_verify($password, $student ? $student['passwordHash'] : Auth::DUMMY_PASSWORD_HASH);

        // An admin account (its username is the school email) signs in here
        // too, with its admin password. The first time, it gets an account of
        // its own (Staff) so it can use the site like anyone else. Checked with
        // a second comparison either way so timing doesn't reveal admins.
        if (!$student || !$matches) {
            $admin = Db::findAdminByUsername($email);
            $adminMatches = password_verify($password, $admin ? $admin['passwordHash'] : Auth::DUMMY_PASSWORD_HASH);
            if ($admin && $adminMatches) {
                $student = $student ?: Db::createStudentForAdmin($admin);
                $matches = true;
            }
        }
        if (!$student || !$matches) {
            $throttle = Db::recordFailedAttempt($email);
            Db::recordLoginAttempt($email, $ip, false, $student ? 'bad_password' : 'unknown_email');
            if ($throttle['lockedUntil']) return Auth::lockedResponse($email, $ip, $throttle['lockedUntil']);
            return Response::error('Incorrect email or password.', 401);
        }

        Db::clearThrottle($email);
        Db::recordLoginAttempt($email, $ip, true);
        // An admin signed in on this same browser stays signed in.
        $admin = Session::snapshotRole('admin');
        Session::regenerate($admin);
        Session::set('studentId', $student['id']);
        Session::set('studentLoginAt', Util::nowMs());
        $minutes = max(Config::$studentSessionIdleMinutes, !empty($admin['isAdmin']) ? Config::$adminSessionIdleMinutes : 0);
        Session::setMaxAgeMs($minutes * 60 * 1000);
        return Response::json(['student' => Auth::publicStudent($student)]);
    }));

    // Signs out the student only; an admin signed in on this browser stays.
    $app->post('/api/logout', function () {
        Session::endRole('student');
        return Response::json(['ok' => true]);
    });

    $app->get('/api/me', function (Request $req) {
        if ($denied = Auth::requireStudent($req)) return $denied;
        return Response::json(['student' => Auth::publicStudent($req->student)]);
    });

    $app->post('/api/change-password', function (Request $req) {
        if ($denied = Auth::requireStudent($req)) return $denied;
        return RateLimit::wrap('passwordChange', $req, function () use ($req) {
            $current = $req->input('currentPassword');
            $new = $req->input('newPassword');
            if (!is_string($current) || !is_string($new) || $current === '' || $new === '') {
                return Response::error('Current and new password are required.', 400);
            }
            if (Util::len($new) < 8) return Response::error('New password must be at least 8 characters.', 400);
            $defaults = [Config::DEFAULT_STUDENT_PASSWORD, Config::DEFAULT_TEACHER_PASSWORD, Config::DEFAULT_STAFF_PASSWORD, Config::DEFAULT_ADMIN_PASSWORD];
            if (in_array($new, $defaults, true)) {
                return Response::error("You can't use the default password. Please choose a different password.", 400);
            }
            $student = $req->student;
            if (!password_verify($current, $student['passwordHash'])) return Response::error('Current password is incorrect.', 401);
            if (password_verify($new, $student['passwordHash'])) {
                return Response::error('New password must be different from your current password.', 400);
            }
            Db::updateStudentPasswordHash($student['id'], Auth::hashPassword($new));
            Db::destroyOtherStudentSessions($student['id'], Session::$id);
            return Response::json(['ok' => true]);
        });
    });
};

<?php
// Admin sign-in, sign-out, session check and changing your own password.

// Admin lockout state shares the student login tables, keyed under an
// "admin:" prefix so an admin username can never borrow the lockout state of a
// student whose email happens to be the same text.
function admin_throttle_key(string $username): string
{
    return 'admin:' . strtolower(trim($username));
}

return function (App $app): void {
    $app->post('/api/admin/login', fn(Request $req) => RateLimit::wrap('adminLogin', $req, function () use ($req) {
        $username = $req->input('username');
        $password = $req->input('password');
        $ip = $req->ip;
        if (!is_string($password) || ($username !== null && !is_string($username))) {
            return Response::error('Incorrect username or password.', 401);
        }

        // With no username and exactly one admin account, that one is meant:
        // this keeps the original single-password login working.
        $admin = null;
        if ($username) $admin = Db::findAdminByUsername($username);
        elseif (Db::adminCount() === 1) $admin = Db::findAdminById(Db::listAdmins()[0]['id']);

        // A real username even when none was sent, so both ways of reaching
        // the same admin share one lock.
        $key = admin_throttle_key($admin ? $admin['username'] : ($username ?: 'unknown'));
        $lock = Db::getLockStatus($key);
        if ($lock['locked']) return Auth::lockedResponse($key, $ip, $lock['lockedUntil']);

        // Always a real bcrypt comparison, so timing can't reveal whether a
        // username has an admin account.
        $matches = password_verify($password, $admin ? $admin['passwordHash'] : Auth::DUMMY_PASSWORD_HASH);
        if (!$admin || !$matches) {
            $throttle = Db::recordFailedAttempt($key);
            Db::recordLoginAttempt($key, $ip, false, $admin ? 'bad_password' : 'unknown_username');
            if ($throttle['lockedUntil']) return Auth::lockedResponse($key, $ip, $throttle['lockedUntil']);
            return Response::error('Incorrect username or password.', 401);
        }

        Db::clearThrottle($key);
        Db::recordLoginAttempt($key, $ip, true);
        Db::logAuditEvent($admin['username'], 'admin.login');

        // A student signed in on this same browser stays signed in.
        $student = Session::snapshotRole('student');
        Session::regenerate($student);
        Session::set('isAdmin', true);
        Session::set('adminId', $admin['id']);
        Session::set('adminUsername', $admin['username']);
        Session::set('adminLoginAt', Util::nowMs());
        $minutes = max(Config::$adminSessionIdleMinutes, !empty($student['studentId']) ? Config::$studentSessionIdleMinutes : 0);
        Session::setMaxAgeMs($minutes * 60 * 1000);
        return Response::json(['ok' => true, 'username' => $admin['username'], 'mustChangePassword' => (bool) $admin['mustChangePassword']]);
    }));

    // Signs out the admin only; a student signed in on this browser stays.
    $app->post('/api/admin/logout', function () {
        Session::endRole('admin');
        return Response::json(['ok' => true]);
    });

    $app->get('/api/admin/session', function () {
        $signedOut = ['isAdmin' => false, 'username' => null, 'id' => null, 'role' => null];
        if (empty(Session::get('isAdmin')) || Auth::sessionExpired(Config::$adminSessionAbsoluteMinutes, 'adminLoginAt')) {
            return Response::json($signedOut);
        }
        $admin = Db::findAdminById(Session::get('adminId'));
        if (!$admin) return Response::json($signedOut);
        return Response::json([
            'isAdmin' => true, 'username' => $admin['username'], 'id' => $admin['id'], 'role' => $admin['role'],
            'mustChangePassword' => (bool) $admin['mustChangePassword'],
        ]);
    });

    // An admin chooses their own password: required at the first sign-in of an
    // account made with a temporary one. The first admin's password is the
    // ADMIN_PASSWORD setting, so that one is changed there instead.
    $app->post('/api/admin/change-password', function (Request $req) {
        if ($denied = Auth::requireAdmin($req, allowMustChange: true)) return $denied;
        return RateLimit::wrap('passwordChange', $req, function () use ($req) {
            $current = $req->input('currentPassword');
            $new = $req->input('newPassword');
            if (!is_string($current) || !is_string($new) || $current === '' || $new === '') {
                return Response::error('Current and new password are required.', 400);
            }
            $admin = $req->admin;
            if ($admin['id'] === Db::firstAdminId()) {
                return Response::error("This account's password is set by the site's ADMIN_PASSWORD setting, so it can't be changed here.", 400);
            }
            if (Util::len($new) < 8) return Response::error('New password must be at least 8 characters.', 400);
            $name = strtolower($admin['username']);
            $typed = strtolower($new);
            if ($typed === $name || $typed === explode('@', $name)[0]) {
                return Response::error('Choose a password that is not your username.', 400);
            }
            if ($new === Config::DEFAULT_ADMIN_PASSWORD) {
                return Response::error("You can't use the default password. Please choose a different password.", 400);
            }
            if (!password_verify($current, $admin['passwordHash'])) return Response::error('Current password is incorrect.', 401);
            if (password_verify($new, $admin['passwordHash'])) {
                return Response::error('New password must be different from your current password.', 400);
            }
            Db::updateAdminPasswordHash($admin['id'], Auth::hashPassword($new));
            Db::destroyAdminSessions($admin['id'], Session::$id); // every other sign-in of this admin ends
            Db::logAuditEvent($admin['username'], 'admin.password_change');
            return Response::json(['ok' => true]);
        });
    });
};

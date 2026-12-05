<?php
// Who is signed in, and the checks every protected endpoint runs first.

final class Auth
{
    // A fixed hash with no matching password, compared against on every login
    // for an account that doesn't exist, so that path costs the same bcrypt
    // work as a real one. Otherwise an unknown account would fail measurably
    // faster, which alone reveals which emails have accounts.
    public const DUMMY_PASSWORD_HASH = '$2y$10$rVLp5VwoUwKVjdVAczU6zOUh4f8Fdlq24mUfna0ux3KEHfqefXDSC';

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
    }

    public static function isValidSchoolEmail(mixed $email): bool
    {
        return is_string($email) && str_ends_with(strtolower(trim($email)), Config::SCHOOL_DOMAIN);
    }

    // The hard cap from sign-in that activity can't extend. `field` is the
    // role's own sign-in time; older sessions only have the shared `loginAt`.
    public static function sessionExpired(float $absoluteMinutes, string $field): bool
    {
        $loginAt = Session::get($field) ?? Session::get('loginAt');
        return $loginAt && Util::nowMs() - $loginAt > $absoluteMinutes * 60 * 1000;
    }

    // Re-checks the account on every request, not just at login, so a locked
    // or deleted account's existing session stops working immediately.
    public static function requireStudent(Request $req): ?Response
    {
        $studentId = Session::get('studentId');
        if (!$studentId) return Response::error('Not logged in.', 401);
        if (self::sessionExpired(Config::$studentSessionAbsoluteMinutes, 'studentLoginAt')) {
            return self::expire('Your session has expired. Please log in again.', 'student');
        }
        $student = Db::findById($studentId);
        if (!$student) return self::expire('This account no longer exists.', 'student');
        if (Db::getLockStatus($student['email'])['locked']) {
            return self::expire('This account has been locked. Please contact the Student Council.', 'student');
        }
        $req->student = $student;
        return null;
    }

    // requireStudent, and refuses access while the account still needs a
    // password change. Not used by /api/me or /api/change-password, which must
    // keep working for an account in that state so it can fix it.
    public static function requireActiveStudent(Request $req): ?Response
    {
        if ($denied = self::requireStudent($req)) return $denied;
        if ($req->student['mustChangePassword']) return Response::error('Please change your password before continuing.', 403);
        return null;
    }

    // An admin who signed in with a temporary password may do nothing but
    // choose a new one until they have ($allowMustChange is only set there).
    public static function requireAdmin(Request $req, bool $allowMustChange = false): ?Response
    {
        if (empty(Session::get('isAdmin'))) return Response::error('Admin login required.', 401);
        if (self::sessionExpired(Config::$adminSessionAbsoluteMinutes, 'adminLoginAt')) {
            return self::expire('Your admin session has expired. Please log in again.', 'admin');
        }
        $admin = Db::findAdminById(Session::get('adminId'));
        if (!$admin) return self::expire('This admin account no longer exists.', 'admin');
        if ($admin['mustChangePassword'] && !$allowMustChange) {
            return Response::error('Choose a new password first.', 403, ['mustChangePassword' => true]);
        }
        $req->admin = $admin;
        return null;
    }

    // Admin-account management and the Security tab decide who can use the
    // portal at all, so they are for owners only.
    public static function requireOwnerAdmin(Request $req): ?Response
    {
        if ($denied = self::requireAdmin($req)) return $denied;
        if ($req->admin['role'] !== 'owner') return Response::error('Only an owner admin can do this.', 403);
        return null;
    }

    public static function adminUsername(): ?string
    {
        return Session::get('adminUsername');
    }

    // Ends only that role's sign-in, so an expired student session can't take
    // an admin login on the same browser down with it.
    private static function expire(string $message, string $role): Response
    {
        Session::endRole($role);
        return Response::error($message, 401);
    }

    public static function publicStudent(array $s): array
    {
        $grade = $s['grade'];
        return [
            'id' => $s['id'],
            'firstName' => $s['firstName'],
            'lastName' => $s['lastName'],
            'middleName' => $s['middleName'] ?? '',
            'nickname' => $s['nickname'] ?? '',
            'fullName' => Util::fullName($s),
            'email' => $s['email'],
            'grade' => $grade,
            // Grades are stored as typed ("Grade 12" or just "12"); roles like
            // "Teacher" or "Staff" have no number and stay as they are.
            'gradeLabel' => preg_match('/^grade( |$)/i', $grade) || !preg_match('/\d/', $grade) ? $grade : "Grade $grade",
            'createdAt' => $s['createdAt'],
            'mustChangePassword' => (bool) $s['mustChangePassword'],
            'locked' => Db::getLockStatus($s['email'])['locked'],
            'csCoordinator' => CsHours::isCoordinator($s),
        ];
    }

    // The same 403 body for a timed lockout and a manual lock, shared by the
    // student and admin login. `key` is the throttle key the attempt is logged
    // under (an email, or "admin:<username>").
    public static function lockedResponse(string $key, string $ip, ?string $lockedUntil): Response
    {
        Db::recordLoginAttempt($key, $ip, false, 'locked');
        $minutes = $lockedUntil ? max(1, (int) ceil((Util::msFromIso($lockedUntil) - Util::nowMs()) / 60000)) : null;
        return Response::json([
            'error' => $minutes
                ? Config::ACCOUNT_LOCKED_MESSAGE . " You can try again in about $minutes minute" . ($minutes === 1 ? '' : 's') . '.'
                : Config::ACCOUNT_LOCKED_MESSAGE,
            'locked' => true,
            'retryAfterMinutes' => $minutes,
        ], 403);
    }
}

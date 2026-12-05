<?php
// Student, teacher and staff accounts, managed by admins.

const STUDENT_NAME_MAX = 60;
const STUDENT_GRADE_MAX = 20;

// Shared by create and edit. Middle name and nickname are optional; everything
// else is required. Returns ['fields' => ...] or ['error' => ...].
function read_student_fields(?array $body): array
{
    $body ??= [];
    $firstName = $body['firstName'] ?? null;
    $middleName = $body['middleName'] ?? '';
    $lastName = $body['lastName'] ?? null;
    $nickname = $body['nickname'] ?? '';
    $email = $body['email'] ?? null;
    $grade = $body['grade'] ?? null;

    foreach ([$firstName, $lastName, $email, $grade] as $v) {
        if (!Util::isNonEmptyString($v)) return ['error' => 'First name, last name, email and grade are required.'];
    }
    if (!is_string($middleName)) return ['error' => 'Middle name must be text.'];
    if (!is_string($nickname)) return ['error' => 'Nickname must be text.'];
    if (preg_match('/[()]/', $nickname)) return ['error' => 'Nickname cannot contain parentheses: they are added automatically.'];
    $tooLong = array_filter([$firstName, $middleName, $lastName, $nickname], fn($v) => Util::len(trim($v)) > STUDENT_NAME_MAX);
    if ($tooLong || Util::len(trim($grade)) > STUDENT_GRADE_MAX) {
        return ['error' => 'Names must be ' . STUDENT_NAME_MAX . ' characters or fewer and grade ' . STUDENT_GRADE_MAX . ' or fewer.'];
    }
    if (!Auth::isValidSchoolEmail($email) || Util::len(trim($email)) <= strlen(Config::SCHOOL_DOMAIN)) {
        return ['error' => 'Email must end with ' . Config::SCHOOL_DOMAIN . '.'];
    }
    return ['fields' => [
        'firstName' => trim($firstName),
        'middleName' => trim($middleName),
        'lastName' => trim($lastName),
        'nickname' => trim($nickname),
        'email' => strtolower(trim($email)),
        'grade' => trim($grade),
    ]];
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    $app->get('/api/admin/students', $admin, fn() => Response::json(['students' => array_map([Auth::class, 'publicStudent'], Db::readStudents())]));

    $app->post('/api/admin/students', $admin, function (Request $req) {
        $read = read_student_fields($req->body);
        if (isset($read['error'])) return Response::error($read['error'], 400);
        $fields = $read['fields'];
        if (Db::findByEmail($fields['email'])) return Response::error('An account with this email already exists.', 409);

        $password = Config::defaultPasswordFor($fields['grade']);
        $student = [
            'id' => Util::uuid(),
            ...$fields,
            'passwordHash' => Auth::hashPassword($password),
            'mustChangePassword' => true,
            'createdAt' => Util::nowIso(),
        ];
        Db::addStudent($student);
        Db::logAuditEvent(Auth::adminUsername(), 'student.create', ['email' => $student['email']]);
        return Response::json(['student' => Auth::publicStudent(Db::findById($student['id'])), 'password' => $password], 201);
    });

    // Edits an account's details (not its password: use reset-password for
    // that). A student stays signed in through an edit, since sessions follow
    // the account id.
    $app->put('/api/admin/students/:id', $admin, function (Request $req) {
        $existing = Db::findById($req->params['id']);
        if (!$existing) return Response::error('Student not found.', 404);
        $read = read_student_fields($req->body);
        if (isset($read['error'])) return Response::error($read['error'], 400);
        $sameEmailOwner = Db::findByEmail($read['fields']['email']);
        if ($sameEmailOwner && $sameEmailOwner['id'] !== $existing['id']) {
            return Response::error('Another account already uses this email.', 409);
        }
        $updated = Db::updateStudent($existing['id'], $read['fields']) ?? Db::findById($existing['id']);
        Db::logAuditEvent(Auth::adminUsername(), 'student.update', ['email' => $updated['email']]);
        return Response::json(['student' => Auth::publicStudent($updated)]);
    });

    $app->delete('/api/admin/students/:id', $admin, function (Request $req) {
        $student = Db::findById($req->params['id']);
        if ($student) CsEvidence::removeOfStudent($student['id']);
        if (!Db::removeStudent($req->params['id'])) return Response::error('Student not found.', 404);
        Db::logAuditEvent(Auth::adminUsername(), 'student.delete', ['email' => $student['email'] ?? null]);
        return Response::json(['ok' => true]);
    });

    $app->post('/api/admin/students/:id/reset-password', $admin, function (Request $req) {
        $existing = Db::findById($req->params['id']);
        if (!$existing) return Response::error('Student not found.', 404);
        $password = Config::defaultPasswordFor($existing['grade']);
        $student = Db::updateStudentPasswordHash($existing['id'], Auth::hashPassword($password), true);
        Db::destroyOtherStudentSessions($student['id']);
        Db::logAuditEvent(Auth::adminUsername(), 'student.reset_password', ['email' => $student['email']]);
        return Response::json(['ok' => true, 'password' => $password]);
    });

    // Manual, permanent lock: separate from the automatic timed lockout, for a
    // staff decision (e.g. a student leaves mid-year) rather than too many
    // failed passwords.
    $app->post('/api/admin/students/:id/lock', $admin, function (Request $req) {
        $student = Db::findById($req->params['id']);
        if (!$student || !Db::setAdminLocked($req->params['id'], true)) return Response::error('Student not found.', 404);
        Db::logAuditEvent(Auth::adminUsername(), 'student.lock', ['email' => $student['email']]);
        return Response::json(['ok' => true]);
    });

    $app->post('/api/admin/students/:id/unlock', $admin, function (Request $req) {
        $student = Db::findById($req->params['id']);
        if (!$student) return Response::error('Student not found.', 404);
        Db::setAdminLocked($student['id'], false);
        Db::clearThrottle($student['email']);
        Db::logAuditEvent(Auth::adminUsername(), 'student.unlock', ['email' => $student['email']]);
        return Response::json(['ok' => true]);
    });

    // Makes a teacher or staff account the community service coordinator (or
    // takes that away). The coordinator reviews every student's service hours
    // on the student site, so it is never given to a student account.
    $app->post('/api/admin/students/:id/cs-coordinator', $admin, function (Request $req) {
        $student = Db::findById($req->params['id']);
        if (!$student) return Response::error('Account not found.', 404);
        $on = $req->input('on') === true;
        if ($on && !CsHours::isStaffRole($student['grade'])) {
            return Response::error('Only a Teacher or Staff account can be the community service coordinator.', 400);
        }
        Db::setCsCoordinator($student['id'], $on);
        Db::logAuditEvent(Auth::adminUsername(), $on ? 'student.cs_coordinator_on' : 'student.cs_coordinator_off', ['email' => $student['email']]);
        return Response::json(['student' => Auth::publicStudent(Db::findById($student['id']))]);
    });
};

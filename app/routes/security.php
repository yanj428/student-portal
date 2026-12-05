<?php
// The Security tab: locked accounts, sign-in attempts and the audit log (owners only).

function public_locked_entry(array $entry): array
{
    return [
        'email' => $entry['email'],
        'lockedUntil' => $entry['lockedUntil'],
        'lockoutCount' => $entry['lockoutCount'],
        'adminLocked' => $entry['adminLocked'],
        'student' => $entry['student'] ? ['id' => $entry['student']['id'], 'fullName' => Util::fullName($entry['student'])] : null,
    ];
}

// A negative LIMIT means "no limit" to SQLite, so anything below 1 is ignored.
function parse_limit(mixed $value): ?int
{
    $n = is_string($value) && preg_match('/^\s*[+-]?\d+/', $value, $m) ? (int) $m[0] : 0;
    return $n >= 1 ? $n : null;
}

return function (App $app): void {
    $owner = [Auth::class, 'requireOwnerAdmin'];

    $app->get('/api/admin/security/locked', $owner, fn() => Response::json(['locked' => array_map('public_locked_entry', Db::listLockedAccounts())]));

    $app->post('/api/admin/security/unlock', $owner, function (Request $req) {
        $email = $req->input('email');
        if (!Util::isNonEmptyString($email)) return Response::error('Email is required.', 400);
        Db::unlockEmail($email);
        Db::logAuditEvent(Auth::adminUsername(), 'security.unlock', ['email' => $email]);
        return Response::json(['ok' => true]);
    });

    $app->post('/api/admin/security/unlock-all', $owner, function () {
        Db::unlockAllLocked();
        Db::logAuditEvent(Auth::adminUsername(), 'security.unlock_all', null);
        return Response::json(['ok' => true]);
    });

    $app->get('/api/admin/security/attempts', $owner, function (Request $req) {
        $email = is_string($req->query['email'] ?? null) ? $req->query['email'] : null;
        $ip = is_string($req->query['ip'] ?? null) ? $req->query['ip'] : null;
        return Response::json(['attempts' => Db::listLoginAttempts($email, $ip, parse_limit($req->query['limit'] ?? null))]);
    });

    $app->get('/api/admin/security/audit-log', $owner, fn(Request $req) => Response::json(['auditLog' => Db::listAuditLog(parse_limit($req->query['limit'] ?? null))]));
};

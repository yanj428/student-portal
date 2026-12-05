<?php
// Request limits on top of the per-account lockout (Db::recordFailedAttempt):
// the lockout protects one account, these protect the site from one device or
// one account hammering it. Counts are kept in the database because PHP keeps
// nothing in memory between requests. Overridable from the environment so
// tests don't need hundreds of requests to prove a limit works.

final class RateLimit
{
    private const LIMITS = [
        // Only failed attempts count for the logins: a school's shared wifi has
        // many students legitimately signing in within the same 15 minutes.
        'studentLogin' => ['windowEnv' => 'STUDENT_LOGIN_RATE_WINDOW_MINUTES', 'minutes' => 15, 'limitEnv' => 'STUDENT_LOGIN_RATE_LIMIT', 'limit' => 30, 'failedOnly' => true, 'byAccount' => false, 'message' => 'Too many login attempts from this device. Please try again later.'],
        'adminLogin' => ['windowEnv' => 'ADMIN_LOGIN_RATE_WINDOW_MINUTES', 'minutes' => 15, 'limitEnv' => 'ADMIN_LOGIN_RATE_LIMIT', 'limit' => 5, 'failedOnly' => true, 'byAccount' => false, 'message' => 'Too many admin login attempts from this device. Please try again later.'],
        // The rest run after sign-in and are counted per account, not per
        // device, so one school network isn't throttled together.
        'passwordChange' => ['windowEnv' => 'PASSWORD_CHANGE_RATE_WINDOW_MINUTES', 'minutes' => 60, 'limitEnv' => 'PASSWORD_CHANGE_RATE_LIMIT', 'limit' => 10, 'failedOnly' => false, 'byAccount' => true, 'message' => 'Too many password change attempts. Please try again later.'],
        'voicePost' => ['windowEnv' => null, 'minutes' => 60, 'limitEnv' => 'VOICE_POST_RATE_LIMIT', 'limit' => 5, 'failedOnly' => false, 'byAccount' => true, 'message' => 'Too many posts submitted. Please try again later.'],
        // Saving reports and uploading their evidence (a report can have ten
        // files), so this only stops a script flooding the review list.
        'csHours' => ['windowEnv' => null, 'minutes' => 60, 'limitEnv' => 'CS_HOURS_RATE_LIMIT', 'limit' => 80, 'failedOnly' => false, 'byAccount' => true, 'message' => 'Too many reports or files saved. Please try again later.'],
        // Keeps one admin from burning through the Gemini free-tier quota.
        'calendarAi' => ['windowEnv' => null, 'minutes' => 60, 'limitEnv' => 'CALENDAR_AI_RATE_LIMIT', 'limit' => 20, 'failedOnly' => false, 'byAccount' => true, 'message' => 'Too many AI extraction requests. Please try again later.'],
    ];

    // Runs $handler under the named limit and returns its response, or a 429
    // once the limit is used up.
    public static function wrap(string $name, Request $req, callable $handler): Response
    {
        $cfg = self::LIMITS[$name];
        $windowMinutes = $cfg['windowEnv'] ? Config::floatEnv($cfg['windowEnv'], $cfg['minutes']) : $cfg['minutes'];
        $windowMs = (int) ($windowMinutes * 60 * 1000);
        $limit = Config::intEnv($cfg['limitEnv'], $cfg['limit']);
        $who = $cfg['byAccount'] ? (Session::get('studentId') ?: Session::get('adminId') ?: $req->ip) : $req->ip;
        $key = "$name:$who";
        $now = Util::nowMs();

        Db::run('DELETE FROM rate_limits WHERE resetAt <= ?', [$now]);
        $row = Db::one('SELECT hits, resetAt FROM rate_limits WHERE key = ?', [$key]);
        $hits = $row ? (int) $row['hits'] : 0;
        $resetAt = $row ? (int) $row['resetAt'] : $now + $windowMs;

        if ($hits >= $limit) {
            return self::withHeaders(Response::error($cfg['message'], 429), $limit, 0, $resetAt, $now, $windowMs);
        }

        if (!$cfg['failedOnly']) self::count($key, $resetAt);
        $res = $handler();
        if ($cfg['failedOnly'] && $res->status >= 400) self::count($key, $resetAt);

        $used = $hits + ($cfg['failedOnly'] && $res->status < 400 ? 0 : 1);
        return self::withHeaders($res, $limit, max(0, $limit - $used), $resetAt, $now, $windowMs);
    }

    // A route handler run under the named limit.
    public static function limited(string $name, callable $handler): Closure
    {
        return fn(Request $req) => self::wrap($name, $req, fn() => $handler($req));
    }

    private static function count(string $key, int $resetAt): void
    {
        Db::run(
            'INSERT INTO rate_limits (key, hits, resetAt) VALUES (?, 1, ?) ON CONFLICT(key) DO UPDATE SET hits = hits + 1',
            [$key, $resetAt]
        );
    }

    // The standard RateLimit headers browsers and tools understand.
    private static function withHeaders(Response $res, int $limit, int $remaining, int $resetAt, int $now, int $windowMs): Response
    {
        $res->header('RateLimit-Policy', $limit . ';w=' . intdiv($windowMs, 1000));
        $res->header('RateLimit-Limit', (string) $limit);
        $res->header('RateLimit-Remaining', (string) $remaining);
        $res->header('RateLimit-Reset', (string) max(0, (int) ceil(($resetAt - $now) / 1000)));
        return $res;
    }
}

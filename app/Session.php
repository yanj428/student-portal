<?php
// Sign-in sessions, stored in the database's sessions table. The cookie
// (kpis.sid, signed with SESSION_SECRET) and the stored data use the exact
// format the Node version used, so people stay signed in through the switch.
//
// One browser has one session, but it can hold an admin sign-in and a student
// sign-in side by side. Signing in or out as one leaves the other alone.

final class Session
{
    private const ROLE_KEYS = [
        'admin' => ['isAdmin', 'adminId', 'adminUsername', 'adminLoginAt'],
        'student' => ['studentId', 'studentLoginAt'],
    ];
    // A brand-new session's lifetime until a sign-in sets the role's own.
    private const DEFAULT_MAX_AGE_MS = 8 * 60 * 60 * 1000;

    public static ?string $id = null;
    private static array $data = [];
    private static bool $exists = false;
    private static bool $destroyed = false;

    public static function start(): void
    {
        self::$id = null;
        self::$data = [];
        self::$exists = false;
        self::$destroyed = false;

        $sid = self::unsign(self::cookieValue());
        if ($sid === null) return;
        Db::run('DELETE FROM sessions WHERE expiresAt < ?', [Util::nowMs()]);
        $row = Db::one('SELECT data, expiresAt FROM sessions WHERE sid = ?', [$sid]);
        if (!$row) return;
        $data = Util::decode($row['data']);
        if (!is_array($data)) return;
        self::$id = $sid;
        self::$data = $data;
        self::$exists = true;
    }

    public static function get(string $key): mixed
    {
        return self::$data[$key] ?? null;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$data[$key] = $value;
    }

    public static function setMaxAgeMs(int|float $ms): void
    {
        self::$data['cookie']['originalMaxAge'] = (int) $ms;
    }

    public static function isSignedIn(string $role): bool
    {
        return $role === 'admin' ? !empty(self::$data['isAdmin']) : !empty(self::$data['studentId']);
    }

    // The other role's sign-in, to put back after the session is regenerated
    // at login (a fresh id protects against session fixation but starts empty).
    public static function snapshotRole(string $role): array
    {
        $snapshot = [];
        foreach (self::ROLE_KEYS[$role] as $key) {
            if (array_key_exists($key, self::$data)) $snapshot[$key] = self::$data[$key];
        }
        return $snapshot;
    }

    public static function regenerate(array $keep = []): void
    {
        if (self::$exists && self::$id !== null) Db::run('DELETE FROM sessions WHERE sid = ?', [self::$id]);
        self::$id = self::newId();
        self::$data = $keep;
        self::$exists = false;
        self::$destroyed = false;
    }

    // Signs out just this role. The whole session (and cookie) only goes once
    // nobody is signed in on it any more.
    public static function endRole(string $role): void
    {
        foreach (self::ROLE_KEYS[$role] as $key) unset(self::$data[$key]);
        $other = $role === 'admin' ? 'student' : 'admin';
        if (!self::isSignedIn($other)) self::destroy();
    }

    public static function destroy(): void
    {
        if (self::$id !== null) Db::run('DELETE FROM sessions WHERE sid = ?', [self::$id]);
        self::$data = [];
        self::$exists = false;
        self::$destroyed = true;
    }

    // Saves the session at the end of the request and sends its cookie. Like
    // express-session with rolling: true and saveUninitialized: false, an
    // empty new session is never stored, and an active one has its idle
    // timeout pushed back on every request.
    public static function commit(Response $res): void
    {
        if (self::$destroyed) {
            $res->clearCookie(Config::SESSION_COOKIE_NAME);
            return;
        }
        $hasData = count(array_diff_key(self::$data, ['cookie' => true])) > 0;
        if (!self::$exists && !$hasData) return;
        if (self::$id === null) self::$id = self::newId();

        $maxAge = (int) (self::$data['cookie']['originalMaxAge'] ?? self::DEFAULT_MAX_AGE_MS);
        $expiresMs = Util::nowMs() + $maxAge;
        self::$data['cookie'] = [
            'originalMaxAge' => $maxAge,
            'expires' => Util::isoFromMs($expiresMs),
            'secure' => Config::$cookieSecure,
            'httpOnly' => true,
            'path' => '/',
            'sameSite' => 'lax',
        ];
        Db::run(
            'INSERT INTO sessions (sid, data, expiresAt) VALUES (?, ?, ?) ON CONFLICT(sid) DO UPDATE SET data = excluded.data, expiresAt = excluded.expiresAt',
            [self::$id, Util::json(self::$data), $expiresMs]
        );
        $res->setCookie(Config::SESSION_COOKIE_NAME, self::sign(self::$id), intdiv($expiresMs, 1000), Config::$cookieSecure);
    }

    // 24 random bytes, URL-safe: the same kind of id express-session makes.
    private static function newId(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    // "s:<id>.<signature>", the cookie-signature format, so either version can
    // read a cookie the other set.
    private static function sign(string $sid): string
    {
        return 's:' . $sid . '.' . rtrim(base64_encode(hash_hmac('sha256', $sid, Config::$sessionSecret, true)), '=');
    }

    // Read from the raw header: PHP renames a cookie with a dot in its name
    // ("kpis.sid" arrives in $_COOKIE as "kpis_sid"). The first one wins, as
    // in the Node version.
    private static function cookieValue(): ?string
    {
        foreach (explode(';', $_SERVER['HTTP_COOKIE'] ?? '') as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (trim($name) === Config::SESSION_COOKIE_NAME) return rawurldecode(trim(trim($value), '"'));
        }
        return null;
    }

    private static function unsign(?string $cookie): ?string
    {
        if (!is_string($cookie) || !str_starts_with($cookie, 's:')) return null;
        $value = substr($cookie, 2);
        $dot = strrpos($value, '.');
        if ($dot === false) return null;
        $sid = substr($value, 0, $dot);
        return hash_equals(self::sign($sid), $cookie) ? $sid : null;
    }
}

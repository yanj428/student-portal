<?php
// The database: the same SQLite file and the same tables the Node version
// used, so an existing data/portal.db (accounts, password hashes, service
// hours, everything) works here unchanged.

final class Db
{
    private static ?PDO $pdo = null;

    // Text shown on the homepage that isn't a manageable collection.
    public const DEFAULT_CONTENT = [
        'weeklySlide' => ['weekLabel' => '', 'canvaEmbedUrl' => '', 'embedUrl' => ''],
        'calendarImage' => ['label' => '', 'imageUrl' => ''],
        'lunchSchedule' => ['weekLabel' => '', 'imageUrl' => ''],
    ];

    // The Community Service page's Resources list used to be typed into the
    // page. These are those links, added once as the starting list so admins
    // can edit it. The flag means a list an admin later empties stays empty.
    private const DEFAULT_CS_RESOURCES = [
        ['title' => 'Community Service Guidelines', 'url' => 'https://drive.google.com/file/d/1RPMj-o6DTyChbQo3NS_cy1ap-ux9FNws/view?usp=sharing'],
        ['title' => 'Process Slides Summary', 'url' => 'https://docs.google.com/presentation/d/1ngQhffVHjNJEwxqflLvJFHYbAnNwHgMUcTil5ItpVjk/edit?usp=sharing'],
        ['title' => 'Proposal Form Template', 'url' => 'https://docs.google.com/document/d/1g2i9S0nWOXvtIZdQy22v6b3N-eokPe49mBfWUNXdkRk/edit?usp=sharing'],
        ['title' => 'Project Report Template', 'url' => 'https://docs.google.com/document/d/1jVvXJ2AypF27KLk3fcAaf8EkrO9eCSprBaeduGbWeS4/edit?usp=sharing'],
        ['title' => 'Submit Your Proposal or Project', 'url' => 'https://docs.google.com/forms/d/e/1FAIpQLSfIrDAQIR-Eeu-oERg4Qo6DSINCOdzxzqR6uZ8y33b2Mk9Vhw/viewform?usp=publish-editor'],
    ];

    // Collections whose writes feed the checked-in content seed during a
    // local dev run (see SeedWriter). Accounts, hours and Voice never do.
    private const SEEDED_COLLECTIONS = ['slideArchive', 'clubs', 'csEvents', 'calendarEvents', 'council', 'quickLinks', 'csResources'];

    public static function pdo(): PDO
    {
        if (self::$pdo === null) self::open();
        return self::$pdo;
    }

    public static function open(): void
    {
        if (!is_dir(Config::$dataDir)) mkdir(Config::$dataDir, 0775, true);
        $pdo = new PDO('sqlite:' . Config::$dataDir . '/portal.db');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Several requests (and the Node test runner) may use the file at once.
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        self::$pdo = $pdo;
        self::migrate();
    }

    private static function migrate(): void
    {
        $pdo = self::$pdo;
        $pdo->exec(<<<SQL
          CREATE TABLE IF NOT EXISTS students (
            id TEXT PRIMARY KEY,
            firstName TEXT NOT NULL,
            lastName TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            grade TEXT NOT NULL,
            passwordHash TEXT NOT NULL,
            mustChangePassword INTEGER NOT NULL DEFAULT 0,
            failedLoginAttempts INTEGER NOT NULL DEFAULT 0,
            locked INTEGER NOT NULL DEFAULT 0,
            createdAt TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS content (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            data TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS collection_items (
            collection TEXT NOT NULL,
            id TEXT NOT NULL,
            position INTEGER NOT NULL,
            data TEXT NOT NULL,
            PRIMARY KEY (collection, id)
          );
          CREATE INDEX IF NOT EXISTS idx_collection_items_collection_position ON collection_items (collection, position);
          CREATE TABLE IF NOT EXISTS login_throttle (
            email TEXT PRIMARY KEY,
            failedAttempts INTEGER NOT NULL DEFAULT 0,
            firstFailedAt TEXT,
            lockoutCount INTEGER NOT NULL DEFAULT 0,
            lockedUntil TEXT
          );
          CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            ip TEXT NOT NULL DEFAULT '',
            success INTEGER NOT NULL,
            reason TEXT,
            createdAt TEXT NOT NULL
          );
          CREATE INDEX IF NOT EXISTS idx_login_attempts_created ON login_attempts (createdAt);
          CREATE INDEX IF NOT EXISTS idx_login_attempts_email ON login_attempts (email);
          CREATE TABLE IF NOT EXISTS admins (
            id TEXT PRIMARY KEY,
            username TEXT NOT NULL UNIQUE,
            passwordHash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'editor',
            createdAt TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS admin_audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            adminUsername TEXT NOT NULL,
            action TEXT NOT NULL,
            details TEXT,
            createdAt TEXT NOT NULL
          );
          CREATE INDEX IF NOT EXISTS idx_admin_audit_log_created ON admin_audit_log (createdAt);
          CREATE TABLE IF NOT EXISTS app_flags (name TEXT PRIMARY KEY);
          CREATE TABLE IF NOT EXISTS student_home_layouts (
            studentId TEXT PRIMARY KEY,
            layout TEXT NOT NULL
          );
          CREATE TABLE IF NOT EXISTS sessions (
            sid TEXT PRIMARY KEY,
            data TEXT NOT NULL,
            expiresAt INTEGER NOT NULL
          );
          CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions (expiresAt);
          -- Request counts for the rate limits. The Node version kept these in
          -- memory; PHP keeps nothing between requests, so they live here.
          CREATE TABLE IF NOT EXISTS rate_limits (
            key TEXT PRIMARY KEY,
            hits INTEGER NOT NULL,
            resetAt INTEGER NOT NULL
          );
        SQL);

        self::renameColumnIfNeeded('admins', 'email', 'username');
        self::renameColumnIfNeeded('admin_audit_log', 'adminEmail', 'adminUsername');
        self::ensureColumn('students', 'nickname', "nickname TEXT NOT NULL DEFAULT ''");
        self::ensureColumn('students', 'middleName', "middleName TEXT NOT NULL DEFAULT ''");
        // A teacher or staff account an admin has made the community service
        // coordinator: it can review every student's service hours.
        self::ensureColumn('students', 'csCoordinator', 'csCoordinator INTEGER NOT NULL DEFAULT 0');
        $roleColumnJustAdded = self::ensureColumn('admins', 'role', "role TEXT NOT NULL DEFAULT 'editor'");
        // An admin account made with a temporary password must choose its own
        // at the first sign-in.
        self::ensureColumn('admins', 'mustChangePassword', 'mustChangePassword INTEGER NOT NULL DEFAULT 0');
        // Admins that existed before roles did become owners rather than being
        // silently downgraded.
        if ($roleColumnJustAdded) $pdo->exec("UPDATE admins SET role = 'owner'");

        self::syncFirstAdminPassword();
        self::ensureDefaultCsResources();
        self::markMediaClubForServiceHours();
    }

    // Media Club is an after-school club whose members also log community
    // service hours, so it starts out marked that way. Done once: if an admin
    // later unticks it, it stays unticked. Waits until a club with that name exists.
    private static function markMediaClubForServiceHours(): void
    {
        if (self::one("SELECT 1 AS x FROM app_flags WHERE name = 'mediaClubServiceHours'")) return;
        $all = self::read('clubs');
        foreach ($all as $i => $club) {
            if (($club['type'] ?? null) === 'after-school' && strtolower(trim((string) ($club['name'] ?? ''))) === 'media club') {
                $all[$i]['serviceHours'] = true;
                self::write('clubs', $all);
                self::run("INSERT INTO app_flags (name) VALUES ('mediaClubServiceHours')");
                return;
            }
        }
    }

    private static function ensureColumn(string $table, string $column, string $ddl): bool
    {
        $columns = array_column(self::all("PRAGMA table_info($table)"), 'name');
        if (in_array($column, $columns, true)) return false;
        self::$pdo->exec("ALTER TABLE $table ADD COLUMN $ddl");
        return true;
    }

    private static function renameColumnIfNeeded(string $table, string $old, string $new): void
    {
        $columns = array_column(self::all("PRAGMA table_info($table)"), 'name');
        if (in_array($new, $columns, true)) return;
        if (in_array($old, $columns, true)) self::$pdo->exec("ALTER TABLE $table RENAME COLUMN $old TO $new");
    }

    // The first (oldest) admin's password is whatever ADMIN_PASSWORD says, and
    // the only way to change it is to change that setting: there is
    // deliberately no change-password screen for it. The sync only runs when
    // ADMIN_PASSWORD is explicitly set, so removing it can never reset the
    // account to the insecure default.
    private static function syncFirstAdminPassword(): void
    {
        $first = self::one('SELECT id, passwordHash FROM admins ORDER BY createdAt LIMIT 1');
        if (!$first) {
            self::run(
                "INSERT INTO admins (id, username, passwordHash, role, createdAt) VALUES (?, ?, ?, 'owner', ?)",
                [Util::uuid(), strtolower(Config::$adminBootstrapUsername), Auth::hashPassword(Config::$adminPassword), Util::nowIso()]
            );
            return;
        }
        if (Config::$adminPasswordSet && !password_verify(Config::$adminPassword, $first['passwordHash'])) {
            self::run('UPDATE admins SET passwordHash = ? WHERE id = ?', [Auth::hashPassword(Config::$adminPassword), $first['id']]);
            self::destroySessionsMatching(fn($s) => ($s['adminId'] ?? null) === $first['id']);
        }
    }

    private static function ensureDefaultCsResources(): void
    {
        if (self::one("SELECT 1 AS x FROM app_flags WHERE name = 'csResourcesDefaults'")) return;
        if (count(self::read('csResources')) === 0) {
            $now = Util::nowIso();
            self::write('csResources', array_map(
                fn($r) => ['id' => Util::uuid(), 'title' => $r['title'], 'url' => $r['url'], 'createdAt' => $now],
                self::DEFAULT_CS_RESOURCES
            ));
        }
        self::run("INSERT INTO app_flags (name) VALUES ('csResourcesDefaults')");
    }

    // ---- Query helpers ----

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---- Students ----

    private static function rowToStudent(?array $row): ?array
    {
        if (!$row) return null;
        return [
            'id' => $row['id'],
            'firstName' => $row['firstName'],
            'lastName' => $row['lastName'],
            'middleName' => $row['middleName'] ?? '',
            'nickname' => $row['nickname'] ?? '',
            'email' => $row['email'],
            'grade' => $row['grade'],
            'passwordHash' => $row['passwordHash'],
            'mustChangePassword' => (bool) $row['mustChangePassword'],
            'failedLoginAttempts' => (int) $row['failedLoginAttempts'],
            'locked' => (bool) $row['locked'],
            'csCoordinator' => (bool) ($row['csCoordinator'] ?? 0),
            'createdAt' => $row['createdAt'],
        ];
    }

    public static function readStudents(): array
    {
        return array_map([self::class, 'rowToStudent'], self::all('SELECT * FROM students ORDER BY createdAt'));
    }

    public static function findByEmail(string $email): ?array
    {
        return self::rowToStudent(self::one('SELECT * FROM students WHERE lower(email) = ?', [self::normalizeEmail($email)]));
    }

    public static function findById(string $id): ?array
    {
        return self::rowToStudent(self::one('SELECT * FROM students WHERE id = ?', [$id]));
    }

    public static function addStudent(array $s): array
    {
        self::run(
            'INSERT INTO students (id, firstName, middleName, lastName, nickname, email, grade, passwordHash, mustChangePassword, failedLoginAttempts, locked, createdAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $s['id'], $s['firstName'], $s['middleName'] ?? '', $s['lastName'], $s['nickname'] ?? '', $s['email'], $s['grade'],
                $s['passwordHash'], !empty($s['mustChangePassword']) ? 1 : 0, $s['failedLoginAttempts'] ?? 0, !empty($s['locked']) ? 1 : 0, $s['createdAt'],
            ]
        );
        return $s;
    }

    // Edits the details an admin can change. The password, lock state and
    // creation date are deliberately not touched here.
    public static function updateStudent(string $id, array $f): ?array
    {
        $changed = self::run(
            'UPDATE students SET firstName = ?, middleName = ?, lastName = ?, nickname = ?, email = ?, grade = ? WHERE id = ?',
            [$f['firstName'], $f['middleName'], $f['lastName'], $f['nickname'], $f['email'], $f['grade'], $id]
        )->rowCount();
        return $changed > 0 ? self::findById($id) : null;
    }

    public static function removeStudent(string $id): bool
    {
        self::run('DELETE FROM student_home_layouts WHERE studentId = ?', [$id]);
        $hours = self::read('csHours');
        $kept = array_values(array_filter($hours, fn($e) => ($e['studentId'] ?? null) !== $id));
        if (count($kept) !== count($hours)) self::write('csHours', $kept);
        // Their own hours target, event registrations and club leader roles go too.
        foreach (['csStudentTargets' => 'id', 'csEventRegistrations' => 'studentId', 'clubLeaders' => 'studentId'] as $collection => $field) {
            $items = self::read($collection);
            $kept = array_values(array_filter($items, fn($e) => ($e[$field] ?? null) !== $id));
            if (count($kept) !== count($items)) self::write($collection, $kept);
        }
        return self::run('DELETE FROM students WHERE id = ?', [$id])->rowCount() > 0;
    }

    public static function setCsCoordinator(string $id, bool $on): bool
    {
        return self::run('UPDATE students SET csCoordinator = ? WHERE id = ?', [$on ? 1 : 0, $id])->rowCount() > 0;
    }

    public static function getHomeLayout(string $studentId): ?array
    {
        $row = self::one('SELECT layout FROM student_home_layouts WHERE studentId = ?', [$studentId]);
        if (!$row) return null;
        $layout = Util::decode($row['layout']);
        return is_array($layout) ? $layout : null;
    }

    public static function setHomeLayout(string $studentId, array $layout): void
    {
        self::run(
            'INSERT INTO student_home_layouts (studentId, layout) VALUES (?, ?) ON CONFLICT(studentId) DO UPDATE SET layout = excluded.layout',
            [$studentId, Util::json($layout)]
        );
    }

    public static function clearHomeLayout(string $studentId): void
    {
        self::run('DELETE FROM student_home_layouts WHERE studentId = ?', [$studentId]);
    }

    // A password change or an admin reset is also a full unlock: it clears the
    // permanent admin lock and any timed lockout in progress.
    public static function updateStudentPasswordHash(string $id, string $hash, bool $mustChange = false): ?array
    {
        $student = self::findById($id);
        if (!$student) return null;
        self::run(
            'UPDATE students SET passwordHash = ?, mustChangePassword = ?, failedLoginAttempts = 0, locked = 0 WHERE id = ?',
            [$hash, $mustChange ? 1 : 0, $id]
        );
        self::clearThrottle($student['email']);
        return self::findById($id);
    }

    // ---- Login throttling (timed lockout, doubling on repeat offenses) ----
    //
    // Keyed by email rather than student id so a nonexistent email throttles
    // exactly like a real one: a lockout must never reveal which emails exist.

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private static function getThrottle(string $email): array
    {
        $key = self::normalizeEmail($email);
        $row = self::one('SELECT * FROM login_throttle WHERE email = ?', [$key]);
        return $row ?: ['email' => $key, 'failedAttempts' => 0, 'firstFailedAt' => null, 'lockoutCount' => 0, 'lockedUntil' => null];
    }

    private static function isThrottleLocked(array $t): bool
    {
        return !empty($t['lockedUntil']) && Util::msFromIso($t['lockedUntil']) > Util::nowMs();
    }

    // Records one failed login and returns the updated throttle state. Failed
    // attempts roll off after the window; reaching the threshold inside it
    // locks the email for the base time, doubling on each later lockout (up to
    // the maximum) until a successful login clears it.
    public static function recordFailedAttempt(string $email): array
    {
        $key = self::normalizeEmail($email);
        $now = Util::nowMs();
        $t = self::getThrottle($key);

        $windowMs = Config::$loginLockoutWindowMinutes * 60 * 1000;
        $windowExpired = $t['firstFailedAt'] && $now - Util::msFromIso($t['firstFailedAt']) > $windowMs;
        $fresh = $windowExpired || !$t['firstFailedAt'];

        $failed = $fresh ? 1 : (int) $t['failedAttempts'] + 1;
        $firstFailedAt = $fresh ? Util::isoFromMs($now) : $t['firstFailedAt'];
        $lockoutCount = (int) $t['lockoutCount'];
        $lockedUntil = null;

        if ($failed >= Config::$loginLockoutThreshold) {
            $lockoutCount += 1;
            $minutes = min(Config::$loginLockoutBaseMinutes * (2 ** ($lockoutCount - 1)), Config::$loginLockoutMaxMinutes);
            $lockedUntil = Util::isoFromMs($now + $minutes * 60 * 1000);
            $failed = 0;
            $firstFailedAt = null;
        }

        self::run(
            'INSERT INTO login_throttle (email, failedAttempts, firstFailedAt, lockoutCount, lockedUntil) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(email) DO UPDATE SET failedAttempts = excluded.failedAttempts, firstFailedAt = excluded.firstFailedAt,
               lockoutCount = excluded.lockoutCount, lockedUntil = excluded.lockedUntil',
            [$key, $failed, $firstFailedAt, $lockoutCount, $lockedUntil]
        );
        return self::getThrottle($key);
    }

    public static function clearThrottle(string $email): void
    {
        self::run(
            'INSERT INTO login_throttle (email, failedAttempts, firstFailedAt, lockoutCount, lockedUntil) VALUES (?, 0, NULL, 0, NULL)
             ON CONFLICT(email) DO UPDATE SET failedAttempts = 0, firstFailedAt = NULL, lockoutCount = 0, lockedUntil = NULL',
            [self::normalizeEmail($email)]
        );
    }

    // The timed lockout and the permanent admin lock combined into the one
    // "is this account blocked" answer.
    public static function getLockStatus(string $email): array
    {
        $key = self::normalizeEmail($email);
        $student = self::findByEmail($key);
        $throttle = self::getThrottle($key);
        $timed = self::isThrottleLocked($throttle);
        $adminLocked = (bool) ($student['locked'] ?? false);
        return ['locked' => $timed || $adminLocked, 'lockedUntil' => $timed ? $throttle['lockedUntil'] : null, 'adminLocked' => $adminLocked];
    }

    public static function setAdminLocked(string $id, bool $locked): bool
    {
        return self::run('UPDATE students SET locked = ? WHERE id = ?', [$locked ? 1 : 0, $id])->rowCount() > 0;
    }

    public static function recordLoginAttempt(string $email, string $ip, bool $success, ?string $reason = null): void
    {
        self::run(
            'INSERT INTO login_attempts (email, ip, success, reason, createdAt) VALUES (?, ?, ?, ?, ?)',
            [self::normalizeEmail($email), $ip, $success ? 1 : 0, $reason, Util::nowIso()]
        );
        $cutoff = Util::isoFromMs(Util::nowMs() - Config::$loginAttemptLogRetentionDays * 86400000);
        self::run('DELETE FROM login_attempts WHERE createdAt < ?', [$cutoff]);
    }

    public static function listLoginAttempts(?string $email = null, ?string $ip = null, ?int $limit = null): array
    {
        $sql = 'SELECT * FROM login_attempts WHERE 1=1';
        $params = [];
        if ($email) {
            $sql .= ' AND email = ?';
            $params[] = self::normalizeEmail($email);
        }
        if ($ip) {
            $sql .= ' AND ip = ?';
            $params[] = $ip;
        }
        $sql .= ' ORDER BY createdAt DESC LIMIT ?';
        $params[] = min($limit ?: 100, 500);
        return array_map(fn($r) => [...$r, 'id' => (int) $r['id'], 'success' => (int) $r['success']], self::all($sql, $params));
    }

    // Everything currently locked, timed or permanent, keyed by email since a
    // timed lock can exist for an email with no matching student.
    public static function listLockedAccounts(): array
    {
        $now = Util::nowIso();
        $byEmail = [];
        foreach (self::all('SELECT * FROM login_throttle WHERE lockedUntil IS NOT NULL AND lockedUntil > ?', [$now]) as $t) {
            $byEmail[$t['email']] = [
                'email' => $t['email'], 'lockedUntil' => $t['lockedUntil'], 'lockoutCount' => (int) $t['lockoutCount'],
                'adminLocked' => false, 'student' => self::findByEmail($t['email']),
            ];
        }
        foreach (self::all('SELECT * FROM students WHERE locked = 1') as $row) {
            $s = self::rowToStudent($row);
            $key = self::normalizeEmail($s['email']);
            if (isset($byEmail[$key])) $byEmail[$key]['adminLocked'] = true;
            else $byEmail[$key] = ['email' => $key, 'lockedUntil' => null, 'lockoutCount' => 0, 'adminLocked' => true, 'student' => $s];
        }
        return array_values($byEmail);
    }

    public static function unlockEmail(string $email): void
    {
        $key = self::normalizeEmail($email);
        self::clearThrottle($key);
        $student = self::findByEmail($key);
        if ($student) self::run('UPDATE students SET locked = 0 WHERE id = ?', [$student['id']]);
    }

    public static function unlockAllLocked(): void
    {
        self::run('UPDATE login_throttle SET failedAttempts = 0, firstFailedAt = NULL, lockoutCount = 0, lockedUntil = NULL WHERE lockedUntil IS NOT NULL');
        self::run('UPDATE students SET locked = 0 WHERE locked = 1');
    }

    // ---- Homepage content ----

    public static function readContent(): array
    {
        $row = self::one('SELECT data FROM content WHERE id = 1');
        $content = $row ? Util::decode($row['data']) : null;
        if (!is_array($content)) $content = self::DEFAULT_CONTENT;
        foreach (self::DEFAULT_CONTENT as $key => $default) {
            if (!array_key_exists($key, $content)) $content[$key] = $default;
        }
        return $content;
    }

    public static function writeContent(array $content): void
    {
        self::run('INSERT INTO content (id, data) VALUES (1, ?) ON CONFLICT(id) DO UPDATE SET data = excluded.data', [Util::json($content)]);
        SeedWriter::schedule();
    }

    // ---- Collections ----
    //
    // Every admin-manageable list is a JSON blob per row in one shared table,
    // keyed by collection name and kept in order by position.

    public static function read(string $collection): array
    {
        return array_map(
            fn($r) => Util::decode($r['data']),
            self::all('SELECT data FROM collection_items WHERE collection = ? ORDER BY position', [$collection])
        );
    }

    public static function write(string $collection, array $items): void
    {
        self::transaction(function () use ($collection, $items) {
            self::run('DELETE FROM collection_items WHERE collection = ?', [$collection]);
            $insert = self::pdo()->prepare('INSERT INTO collection_items (collection, id, position, data) VALUES (?, ?, ?, ?)');
            foreach (array_values($items) as $index => $item) {
                $insert->execute([$collection, (string) $item['id'], $index, Util::json($item)]);
            }
        });
        if (in_array($collection, self::SEEDED_COLLECTIONS, true)) SeedWriter::schedule();
    }

    // ---- Admin accounts ----

    public static function findAdminByUsername(string $username): ?array
    {
        return self::one('SELECT * FROM admins WHERE lower(username) = ?', [strtolower(trim($username))]);
    }

    public static function findAdminById(?string $id): ?array
    {
        return $id === null ? null : self::one('SELECT * FROM admins WHERE id = ?', [$id]);
    }

    // The account an admin uses on the student site, made the first time they
    // sign in there with their admin password: a Staff account named from the
    // email (joel.gar@... becomes Joel Gar). Only for usernames that are emails.
    public static function createStudentForAdmin(array $admin): ?array
    {
        if (!str_contains($admin['username'], '@')) return null;
        $parts = array_values(array_filter(preg_split('/[._-]+/', explode('@', $admin['username'])[0]), fn($p) => $p !== ''));
        $cap = fn($s) => $s === '' ? '' : strtoupper($s[0]) . substr($s, 1);
        $first = $parts[0] ?? '';
        return self::addStudent([
            'id' => Util::uuid(),
            'firstName' => $cap($first) ?: 'Admin',
            'lastName' => implode(' ', array_map($cap, array_slice($parts, 1))) ?: 'Admin',
            'email' => strtolower(trim($admin['username'])),
            'grade' => 'Staff',
            'passwordHash' => $admin['passwordHash'],
            'mustChangePassword' => false,
            'createdAt' => Util::nowIso(),
        ]);
    }

    public static function listAdmins(): array
    {
        return self::all('SELECT id, username, role, createdAt FROM admins ORDER BY createdAt');
    }

    public static function adminCount(): int
    {
        return (int) self::one('SELECT COUNT(*) AS c FROM admins')['c'];
    }

    public static function ownerCount(): int
    {
        return (int) self::one("SELECT COUNT(*) AS c FROM admins WHERE role = 'owner'")['c'];
    }

    public static function createAdmin(string $username, string $passwordHash, string $role, bool $mustChange = false): array
    {
        $admin = [
            'id' => Util::uuid(),
            'username' => strtolower(trim($username)),
            'passwordHash' => $passwordHash,
            'role' => $role === 'owner' ? 'owner' : 'editor',
            'mustChangePassword' => $mustChange ? 1 : 0,
            'createdAt' => Util::nowIso(),
        ];
        self::run(
            'INSERT INTO admins (id, username, passwordHash, role, mustChangePassword, createdAt) VALUES (?, ?, ?, ?, ?, ?)',
            [$admin['id'], $admin['username'], $admin['passwordHash'], $admin['role'], $admin['mustChangePassword'], $admin['createdAt']]
        );
        return $admin;
    }

    public static function firstAdminId(): ?string
    {
        $row = self::one('SELECT id FROM admins ORDER BY createdAt LIMIT 1');
        return $row['id'] ?? null;
    }

    public static function updateAdminPasswordHash(string $id, string $hash): bool
    {
        return self::run('UPDATE admins SET passwordHash = ?, mustChangePassword = 0 WHERE id = ?', [$hash, $id])->rowCount() > 0;
    }

    // An admin reset to a temporary password must choose their own again.
    public static function resetAdminPassword(string $id, string $hash): bool
    {
        return self::run('UPDATE admins SET passwordHash = ?, mustChangePassword = 1 WHERE id = ?', [$hash, $id])->rowCount() > 0;
    }

    public static function updateAdminRole(string $id, string $role): bool
    {
        return self::run('UPDATE admins SET role = ? WHERE id = ?', [$role === 'owner' ? 'owner' : 'editor', $id])->rowCount() > 0;
    }

    public static function deleteAdmin(string $id): bool
    {
        return self::run('DELETE FROM admins WHERE id = ?', [$id])->rowCount() > 0;
    }

    // ---- Admin audit log ----

    // Falls back to "unknown" rather than failing: an audit entry that says
    // "unknown" is far better than an error on the action it records.
    public static function logAuditEvent(?string $adminUsername, string $action, mixed $details = null): void
    {
        self::run(
            'INSERT INTO admin_audit_log (adminUsername, action, details, createdAt) VALUES (?, ?, ?, ?)',
            [$adminUsername ?: 'unknown', $action, $details === null ? null : Util::json($details), Util::nowIso()]
        );
    }

    public static function listAuditLog(?int $limit = null): array
    {
        return array_map(
            fn($r) => [...$r, 'id' => (int) $r['id'], 'details' => $r['details'] ? Util::decode($r['details']) : null],
            self::all('SELECT * FROM admin_audit_log ORDER BY createdAt DESC LIMIT ?', [min($limit ?: 100, 500)])
        );
    }

    // ---- Sessions owned by an account ----

    // Logs a student out everywhere except (optionally) the session making the
    // call, so a password change or reset can't be undone by someone who
    // already has a session with the old password.
    public static function destroyOtherStudentSessions(string $studentId, ?string $exceptSid = null): void
    {
        self::destroySessionsMatching(fn($s) => ($s['studentId'] ?? null) === $studentId, $exceptSid);
    }

    public static function destroyAdminSessions(string $adminId, ?string $exceptSid = null): void
    {
        self::destroySessionsMatching(fn($s) => ($s['adminId'] ?? null) === $adminId, $exceptSid);
    }

    private static function destroySessionsMatching(callable $predicate, ?string $exceptSid = null): void
    {
        foreach (self::all('SELECT sid, data FROM sessions WHERE sid != ?', [$exceptSid ?? '']) as $row) {
            $data = Util::decode($row['data']);
            if (is_array($data) && $predicate($data)) self::run('DELETE FROM sessions WHERE sid = ?', [$row['sid']]);
        }
    }
}

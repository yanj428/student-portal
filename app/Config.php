<?php
// Settings, read once per request from the environment and .env (the same
// file and names the Node version used, so an existing .env keeps working).

final class Config
{
    public const SCHOOL_DOMAIN = '@kpis.ac.th';
    public const SESSION_COOKIE_NAME = 'kpis.sid';
    public const INSECURE_DEFAULT_ADMIN_PASSWORD = 'kpis-admin';
    public const INSECURE_DEFAULT_SESSION_SECRET = 'dev-only-secret-change-me';

    public const DEFAULT_STUDENT_PASSWORD = 'keerapat';
    // Teachers use the same kind of account as students and must also choose
    // their own password at the first sign-in.
    public const DEFAULT_TEACHER_PASSWORD = 'kpisteacher';
    public const DEFAULT_STAFF_PASSWORD = 'kpisstaff';
    public const DEFAULT_ADMIN_PASSWORD = 'kpisadmin';

    public const ACCOUNT_LOCKED_MESSAGE = 'This account has been locked after too many failed login attempts. Please contact the Student Council to regain access.';

    public static string $rootDir;
    public static string $dataDir;
    public static string $uploadsDir;
    public static string $adminPassword;
    public static bool $adminPasswordSet;
    public static string $adminBootstrapUsername;
    public static string $sessionSecret;
    public static bool $cookieSecure;
    public static string|false $trustProxy;
    public static string $geminiApiKey;
    // Google's address for Gemini; tests point it at a stand-in.
    public static string $geminiApiUrl;
    // A local run without DATA_DIR in development, where the content seed is
    // kept in step with the database (see SeedWriter).
    public static bool $isLocalDev;

    public static int $loginLockoutThreshold;
    public static float $loginLockoutWindowMinutes;
    public static float $loginLockoutBaseMinutes;
    public static float $loginLockoutMaxMinutes;
    public static int $loginAttemptLogRetentionDays;

    // "Idle" resets on every request; "absolute" is a hard cap from sign-in.
    public static float $studentSessionIdleMinutes;
    public static float $studentSessionAbsoluteMinutes;
    public static float $adminSessionIdleMinutes;
    public static float $adminSessionAbsoluteMinutes;

    public static function load(string $rootDir): void
    {
        self::$rootDir = $rootDir;
        self::loadDotEnv($rootDir . '/.env');

        $dataDirEnv = self::env('DATA_DIR');
        self::$dataDir = $dataDirEnv !== '' ? self::absolute($dataDirEnv) : $rootDir . '/data';
        // Kept next to the database whenever DATA_DIR is set, so uploads live
        // wherever the data does and tests never write into the project.
        self::$uploadsDir = $dataDirEnv !== '' ? self::$dataDir . '/uploads' : $rootDir . '/uploads';
        $production = self::env('NODE_ENV') === 'production' || self::env('APP_ENV') === 'production';
        self::$isLocalDev = $dataDirEnv === '' && !$production;

        self::$adminPasswordSet = self::env('ADMIN_PASSWORD') !== '';
        self::$adminPassword = self::$adminPasswordSet ? self::env('ADMIN_PASSWORD') : self::INSECURE_DEFAULT_ADMIN_PASSWORD;
        self::$adminBootstrapUsername = self::env('ADMIN_BOOTSTRAP_USERNAME') ?: 'admin';
        self::$sessionSecret = self::env('SESSION_SECRET') ?: self::INSECURE_DEFAULT_SESSION_SECRET;
        // Cookies are only sent over HTTPS once the site is really served that way.
        self::$cookieSecure = $production;
        $trust = self::env('TRUST_PROXY');
        self::$trustProxy = in_array($trust, ['', 'false', '0'], true) ? false : $trust;
        self::$geminiApiKey = self::env('GEMINI_API_KEY');
        self::$geminiApiUrl = self::env('GEMINI_API_URL') ?: 'https://generativelanguage.googleapis.com';

        self::$loginLockoutThreshold = self::intEnv('LOGIN_LOCKOUT_THRESHOLD', 5);
        self::$loginLockoutWindowMinutes = self::floatEnv('LOGIN_LOCKOUT_WINDOW_MINUTES', 15);
        self::$loginLockoutBaseMinutes = self::floatEnv('LOGIN_LOCKOUT_BASE_MINUTES', 15);
        self::$loginLockoutMaxMinutes = self::floatEnv('LOGIN_LOCKOUT_MAX_MINUTES', 1440);
        self::$loginAttemptLogRetentionDays = self::intEnv('LOGIN_ATTEMPT_LOG_RETENTION_DAYS', 90);

        self::$studentSessionIdleMinutes = self::floatEnv('STUDENT_SESSION_IDLE_MINUTES', 43200); // 30 days: sign in once per device
        self::$studentSessionAbsoluteMinutes = self::floatEnv('STUDENT_SESSION_ABSOLUTE_MINUTES', 43200);
        self::$adminSessionIdleMinutes = self::floatEnv('ADMIN_SESSION_IDLE_MINUTES', 1440);
        self::$adminSessionAbsoluteMinutes = self::floatEnv('ADMIN_SESSION_ABSOLUTE_MINUTES', 43200);

        if ($production) {
            // Both of these protect everything built on top of them; their
            // defaults are written in this file, so starting with either one
            // unset would make every other protection pointless.
            if (!self::$adminPasswordSet || self::$adminPassword === self::INSECURE_DEFAULT_ADMIN_PASSWORD) {
                throw new RuntimeException('Refusing to start in production with no real ADMIN_PASSWORD set in .env.');
            }
            if (self::$sessionSecret === self::INSECURE_DEFAULT_SESSION_SECRET) {
                throw new RuntimeException('Refusing to start in production with no real SESSION_SECRET set in .env.');
            }
        }
    }

    // Which temporary password a new or reset account gets, by its grade/role.
    public static function defaultPasswordFor(?string $grade): string
    {
        $role = strtolower(trim((string) $grade));
        if ($role === 'staff') return self::DEFAULT_STAFF_PASSWORD;
        if ($role === 'teacher') return self::DEFAULT_TEACHER_PASSWORD;
        return self::DEFAULT_STUDENT_PASSWORD;
    }

    public static function env(string $name): string
    {
        $value = getenv($name);
        return $value === false ? '' : $value;
    }

    // Like parseInt(...) || default in the Node version: anything that isn't a
    // positive-looking number falls back to the default.
    public static function intEnv(string $name, int $default): int
    {
        $value = (int) self::env($name);
        return $value ?: $default;
    }

    public static function floatEnv(string $name, float $default): float
    {
        $value = (float) self::env($name);
        return $value ?: $default;
    }

    private static function absolute(string $path): string
    {
        // A Windows drive path (C:\... or C:/...) is absolute too: the school's
        // server may be Windows, and so is the computer this is developed on.
        $isAbsolute = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $path);
        return $isAbsolute ? rtrim($path, '/\\') : getcwd() . '/' . rtrim($path, '/\\');
    }

    // Values already in the environment win, as with dotenv.
    private static function loadDotEnv(string $file): void
    {
        if (!is_readable($file)) return;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (str_starts_with($key, 'export ')) $key = trim(substr($key, 7));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                $value = substr($value, 1, -1);
            } else {
                $value = trim(preg_replace('/\s+#.*$/', '', $value));
            }
            if (getenv($key) === false) putenv("$key=$value");
        }
    }
}

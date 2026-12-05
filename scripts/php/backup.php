<?php
// Makes a consistent, point-in-time copy of the database (VACUUM INTO is
// safe while the site is in use: it doesn't just copy the file, which could
// catch it mid-write), then deletes old backups beyond the count below.
//
//   php scripts/php/backup.php
//
// Schedule it once a day (cron on the school's server). A copy that only
// exists on the same machine doesn't survive that machine failing, so point
// BACKUP_DIR at, or also copy it to, storage somewhere else.

require dirname(__DIR__, 2) . '/app/bootstrap.php';

$dbFile = Config::$dataDir . '/portal.db';
$backupDir = Config::env('BACKUP_DIR') ?: Config::$rootDir . '/backups';
// Keeps the newest N backups, however many were made per day (the setting
// keeps its old name so existing setups don't break).
$keep = Config::intEnv('BACKUP_KEEP_DAILY', 14) ?: 14;

if (!is_file($dbFile)) {
    fwrite(STDERR, "No database found at $dbFile - nothing to back up.\n");
    exit(1);
}
if (!is_dir($backupDir)) mkdir($backupDir, 0775, true);

// Microseconds too, so two backups in the same second don't collide.
$stamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH-i-s-u\Z');
$destination = "$backupDir/portal-$stamp.db";
$pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->prepare('VACUUM INTO ?')->execute([$destination]);
echo "Backed up to $destination\n";

// Filenames are timestamps, so sorting them sorts by age.
$backups = array_values(array_filter(scandir($backupDir), fn($f) => str_starts_with($f, 'portal-') && str_ends_with($f, '.db')));
sort($backups);
foreach (array_slice($backups, 0, max(0, count($backups) - $keep)) as $file) {
    // Opening a backup (even to check it) can leave WAL/SHM files beside it.
    foreach (['', '-wal', '-shm'] as $suffix) {
        if (is_file("$backupDir/$file$suffix")) unlink("$backupDir/$file$suffix");
    }
    echo "Removed old backup $file\n";
}

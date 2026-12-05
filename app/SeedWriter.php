<?php
// Keeps server/seed/content.json (and copies of the images it references) in
// step with the content in the local database, so a commit always carries an
// up-to-date snapshot that someone else can load with the seed script.
//
// Only during a local development run (no DATA_DIR, not production): tests
// set DATA_DIR and the live site runs in production, and neither may ever
// overwrite the seed this project ships. Writes are collected and the
// snapshot is made once, when the request finishes.

final class SeedWriter
{
    private const UPLOAD_URL_FIELDS = [['clubs', 'logoUrl'], ['quickLinks', 'logoUrl'], ['council', 'photoUrl']];
    private static bool $scheduled = false;

    public static function schedule(): void
    {
        if (!Config::$isLocalDev || self::$scheduled) return;
        self::$scheduled = true;
        register_shutdown_function(function () {
            self::$scheduled = false;
            try {
                self::writeNow();
            } catch (Throwable $e) {
                error_log('[seedWriter] Failed to update server/seed/content.json: ' . $e->getMessage());
            }
        });
    }

    public static function writeNow(): void
    {
        $seedDir = Config::$rootDir . '/server/seed';
        $assetsDir = "$seedDir/assets";
        $content = Db::readContent();
        $seed = [
            'content' => [
                'weeklySlide' => $content['weeklySlide'],
                'lunchSchedule' => $content['lunchSchedule'],
                'calendarImage' => $content['calendarImage'],
            ],
            'clubs' => Db::read('clubs'),
            'council' => Db::read('council'),
            'calendarEvents' => Db::read('calendarEvents'),
            'quickLinks' => Db::read('quickLinks'),
            'csResources' => Db::read('csResources'),
            'csEvents' => Db::read('csEvents'),
            'slideArchive' => Db::read('slideArchive'),
        ];

        self::removeDir($assetsDir);
        mkdir($assetsDir, 0775, true);
        $uploadsReal = realpath(Config::$uploadsDir);

        $copy = function (?string $url) use ($assetsDir, $uploadsReal) {
            if (!$url || !str_starts_with($url, '/uploads/') || $uploadsReal === false) return;
            $relative = substr($url, strlen('/uploads/'));
            $source = realpath(Config::$uploadsDir . '/' . $relative);
            // A stored value like "/uploads/../data/portal.db" must never copy
            // files from outside the uploads folder into the committed seed.
            if ($source === false || !str_starts_with($source, $uploadsReal . DIRECTORY_SEPARATOR)) return;
            $destination = "$assetsDir/$relative";
            if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0775, true);
            copy($source, $destination);
        };
        foreach (self::UPLOAD_URL_FIELDS as [$collection, $field]) {
            foreach ($seed[$collection] as $item) $copy($item[$field] ?? null);
        }
        $copy($content['lunchSchedule']['imageUrl'] ?? null);
        $copy($content['calendarImage']['imageUrl'] ?? null);

        $json = json_encode($seed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Two-space indents, as the Node version wrote it, so the file doesn't
        // show every line as changed.
        $json = preg_replace_callback('/^ +/m', fn($m) => str_repeat(' ', intdiv(strlen($m[0]), 2)), $json);
        file_put_contents("$seedDir/content.json", $json);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($dir);
    }
}

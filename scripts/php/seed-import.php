<?php
// Loads server/seed/content.json (and the images it refers to) into the
// database and uploads folder: this is what makes the real content (clubs,
// council, calendar, etc.) show up for anyone who sets the site up fresh,
// without any account or session data ever being in git.
//
//   php scripts/php/seed-import.php
//
// Refuses to overwrite existing content, so it's safe to run again by
// accident. Never touches accounts, sessions or security logs; those belong
// to each copy of the site.

require dirname(__DIR__, 2) . '/app/bootstrap.php';

$seedDir = Config::$rootDir . '/server/seed';
$seedFile = "$seedDir/content.json";
if (!is_file($seedFile)) {
    fwrite(STDERR, "No seed found at $seedFile - nothing to load.\n");
    exit(1);
}
$seed = json_decode(file_get_contents($seedFile), true, 512, JSON_THROW_ON_ERROR);

$collections = ['clubs', 'council', 'calendarEvents', 'quickLinks', 'csResources', 'csEvents', 'slideArchive'];
// A collection that already has anything in it is left alone: this fills a
// fresh database, it doesn't replace content an admin has added since.
$populated = array_values(array_filter($collections, fn($c) => Db::read($c)));
if ($populated) echo 'Skipping collections that already have data: ' . implode(', ', $populated) . "\n";
foreach (array_diff($collections, $populated) as $name) {
    Db::write($name, $seed[$name] ?? []);
    echo 'Loaded ' . count($seed[$name] ?? []) . " $name item(s).\n";
}

$content = Db::readContent();
$contentIsDefault = !$content['weeklySlide']['canvaEmbedUrl'] && !$content['lunchSchedule']['imageUrl'] && !$content['calendarImage']['imageUrl'];
if ($contentIsDefault && !empty($seed['content'])) {
    Db::writeContent([...$content, ...$seed['content']]);
    echo "Loaded weekly slide / lunch schedule / calendar image.\n";
} elseif (!$contentIsDefault) {
    echo "Skipping weekly slide / lunch schedule - content already set.\n";
}

$assets = "$seedDir/assets";
if (is_dir($assets)) {
    $copied = 0;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($assets, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $destination = Config::$uploadsDir . substr($file->getPathname(), strlen($assets));
        if (is_file($destination)) continue;
        if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0775, true);
        copy($file->getPathname(), $destination);
        $copied++;
    }
    echo "Copied $copied seed image(s) into " . Config::$uploadsDir . ".\n";
}
echo "Seed load complete.\n";

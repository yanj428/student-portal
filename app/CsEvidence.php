<?php
// Evidence for community service reports (photos of students, certificates)
// is kept out of the public uploads folder: only the student who uploaded it
// and the coordinator may see it, so it is only ever served through
// GET /api/cs-hours/evidence/:id, which checks who is asking.

final class CsEvidence
{
    public const MAX_MB = 8;
    private const NAME_MAX = 100;
    // An upload that never made it onto a saved report (the student closed
    // the form) is removed after this long.
    private const UNATTACHED_TTL_MS = 24 * 60 * 60 * 1000;

    private static function dir(): string
    {
        $dir = Config::$dataDir . '/cs-evidence';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        return $dir;
    }

    public static function fileFor(array $item): string
    {
        return self::dir() . "/{$item['id']}{$item['ext']}";
    }

    private static function deleteFiles(array $items): void
    {
        foreach ($items as $item) @unlink(self::fileFor($item));
    }

    // The uploaded file and its real type, or a 400 the student can act on.
    public static function receive(): array|Response
    {
        $file = Uploads::incoming('file', self::MAX_MB);
        if (!$file) return Response::error('Choose a file to upload.', 400);
        if (isset($file['error'])) {
            return Response::error(!empty($file['tooBig']) ? 'Files must be ' . self::MAX_MB . ' MB or smaller.' : 'Could not read that file.', 400);
        }
        $detected = Uploads::detectImageType($file['bytes']) ?? Uploads::detectPdf($file['bytes']);
        if (!$detected) return Response::error('Upload a photo (JPEG, PNG, WEBP or GIF) or a PDF.', 400);
        return [$file, $detected];
    }

    public static function save(string $studentId, array $file, array $detected): array
    {
        $name = $file['originalname'] !== '' ? $file['originalname'] : "evidence{$detected['ext']}";
        $item = [
            'id' => Util::uuid(),
            'studentId' => $studentId,
            'ext' => $detected['ext'],
            'mimetype' => $detected['mimetype'],
            'name' => Util::slice(preg_replace('/[\r\n"]/', '', $name), 0, self::NAME_MAX),
            'size' => $file['size'],
            'attached' => false,
            'createdAt' => Util::nowIso(),
        ];
        file_put_contents(self::fileFor($item), $file['bytes']);

        $now = Util::nowMs();
        $all = Db::read('csEvidence');
        $isStale = fn($e) => empty($e['attached']) && $now - Util::msFromIso($e['createdAt']) > self::UNATTACHED_TTL_MS;
        self::deleteFiles(array_filter($all, $isStale));
        Db::write('csEvidence', [...array_values(array_filter($all, fn($e) => !$isStale($e))), $item]);
        return $item;
    }

    // Marks the evidence a saved report uses as attached and deletes whatever
    // the student removed from it, so files never outlive their report.
    public static function syncAttached(string $studentId, array $keptIds, array $droppedIds): void
    {
        $all = Db::read('csEvidence');
        $isDropped = fn($e) => $e['studentId'] === $studentId && in_array($e['id'], $droppedIds, true) && !in_array($e['id'], $keptIds, true);
        self::deleteFiles(array_filter($all, $isDropped));
        $kept = array_values(array_filter($all, fn($e) => !$isDropped($e)));
        Db::write('csEvidence', array_map(
            fn($e) => in_array($e['id'], $keptIds, true) && $e['studentId'] === $studentId ? [...$e, 'attached' => true] : $e,
            $kept
        ));
    }

    public static function removeOfStudent(string $studentId): void
    {
        $all = Db::read('csEvidence');
        self::deleteFiles(array_filter($all, fn($e) => $e['studentId'] === $studentId));
        Db::write('csEvidence', array_values(array_filter($all, fn($e) => $e['studentId'] !== $studentId)));
    }

    public static function find(string $id): ?array
    {
        return Util::findBy(Db::read('csEvidence'), 'id', $id);
    }
}

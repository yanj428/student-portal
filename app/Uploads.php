<?php
// Uploaded images (and lunch menu PDFs). Kept next to the database when
// DATA_DIR is set (tests, and a deployment where only the data folder
// survives an update), so uploads are never lost with the code and tests
// never write into the project.

final class Uploads
{
    public const LUNCH = 'lunch';
    public const CLUB_LOGOS = 'club-logos';
    public const COUNCIL_PHOTOS = 'council-photos';
    public const QUICK_LINK_LOGOS = 'quick-link-logos';
    public const CALENDAR = 'calendar';
    // Photos and posters attached to community service events. They are meant
    // for every student to see, so they live in the public uploads.
    public const EVENT_IMAGES = 'event-images';

    // Identifies a file by its actual bytes (the "magic number" every image
    // format starts with), not by the Content-Type the browser sent: that is
    // just a claim the uploader makes, so checking only it would let someone
    // upload e.g. an .html file that lies about being a PNG and have it
    // served back, as-is, from our own domain.
    public static function detectImageType(string $bytes): ?array
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return ['ext' => '.png', 'mimetype' => 'image/png'];
        if (str_starts_with($bytes, "\xff\xd8\xff")) return ['ext' => '.jpg', 'mimetype' => 'image/jpeg'];
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) return ['ext' => '.gif', 'mimetype' => 'image/gif'];
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return ['ext' => '.webp', 'mimetype' => 'image/webp'];
        }
        return null;
    }

    // A PDF always starts with "%PDF-", checked the same way as the images.
    public static function detectPdf(string $bytes): ?array
    {
        return str_starts_with($bytes, '%PDF-') ? ['ext' => '.pdf', 'mimetype' => 'application/pdf'] : null;
    }

    // The uploaded file in form field $field, or null when none was sent.
    // Returns ['error' => message] when one was sent but can't be used.
    public static function incoming(string $field, int $maxMb): ?array
    {
        $upload = $_FILES[$field] ?? null;
        if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || is_array($upload['error'])) return null;
        $tooBig = in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $upload['size'] > $maxMb * 1024 * 1024;
        if ($tooBig) return ['error' => 'File too large', 'tooBig' => true];
        if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) return ['error' => 'Could not read that file.'];
        return [
            'bytes' => file_get_contents($upload['tmp_name']),
            'originalname' => (string) $upload['name'],
            'size' => (int) $upload['size'],
        ];
    }

    // Checks the real type of an upload and saves it under $subdir, with an
    // extension based on what the file actually is. With no $subdir the
    // image is only sent on to an outside service (the calendar extractor)
    // and never saved or served from our own domain. Sets $req->file and
    // returns an error message, or null when it worked or nothing was sent.
    public static function receive(Request $req, string $field, int $maxMb, ?string $subdir, bool $allowPdf = false): ?string
    {
        $file = self::incoming($field, $maxMb);
        if (!$file) return null;
        if (isset($file['error'])) return $file['error'];
        $detected = self::detectImageType($file['bytes']) ?? ($allowPdf ? self::detectPdf($file['bytes']) : null);
        if (!$detected) return $allowPdf ? 'Only JPEG, PNG, WEBP, GIF or PDF files are allowed.' : 'Only JPEG, PNG, WEBP, or GIF images are allowed.';
        $file['mimetype'] = $detected['mimetype'];
        if ($subdir) {
            $dir = Config::$uploadsDir . "/$subdir";
            if (!is_dir($dir)) mkdir($dir, 0775, true);
            $file['filename'] = Util::nowMs() . '-' . bin2hex(random_bytes(6)) . $detected['ext'];
            $file['path'] = "$dir/{$file['filename']}";
            file_put_contents($file['path'], $file['bytes']);
        }
        $req->file = $file;
        return null;
    }

    // Deletes a previously saved upload by its public URL, ignoring anything
    // that isn't a file this site saved under /uploads/<subdir>/.
    public static function remove(mixed $url, string $subdir): void
    {
        $prefix = "/uploads/$subdir/";
        if (is_string($url) && str_starts_with($url, $prefix)) {
            @unlink(Config::$uploadsDir . "/$subdir/" . basename($url));
        }
    }

    // For a request that already saved its upload but then failed
    // validation, so the file isn't left behind.
    public static function discard(Request $req): void
    {
        if (!empty($req->file['path'])) @unlink($req->file['path']);
    }
}

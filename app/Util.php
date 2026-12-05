<?php
// Small helpers the Node version got from JavaScript itself: ids, ISO dates
// in the same format as Date#toISOString, and JSON that round-trips the way
// the browser scripts expect.

final class Util
{
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    // Milliseconds since 1970, like Date.now().
    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // "2026-12-04T09:30:00.123Z", exactly what Date#toISOString gives.
    public static function isoFromMs(int|float $ms): string
    {
        $ms = (int) floor($ms);
        $seconds = intdiv($ms, 1000);
        $fraction = $ms - $seconds * 1000;
        if ($fraction < 0) {
            $seconds -= 1;
            $fraction += 1000;
        }
        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $fraction);
    }

    public static function nowIso(): string
    {
        return self::isoFromMs(self::nowMs());
    }

    // Date.parse for the ISO strings this app stores. Returns null when unreadable.
    public static function msFromIso(?string $iso): ?int
    {
        if ($iso === null || $iso === '') return null;
        try {
            $date = new DateTimeImmutable($iso, new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }
        return (int) $date->format('Uv');
    }

    // JSON as JSON.stringify writes it: no escaped slashes or unicode.
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // Stored blobs are decoded to arrays. An empty JSON object comes back as an
    // empty PHP array, so code that must send `{}` back says so with (object) [].
    public static function decode(?string $json): mixed
    {
        if ($json === null || $json === '') return null;
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    // JavaScript's String#trim on a value that may not be a string.
    public static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    public static function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    // String#length counts UTF-16 units; for the length limits here counting
    // characters is what matters (Thai names are not cut short).
    public static function len(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    public static function slice(string $value, int $start, ?int $length = null): string
    {
        return mb_substr($value, $start, $length, 'UTF-8');
    }

    // "First Middle (Nickname) Last": the middle name and the nickname are each
    // optional and simply left out when blank.
    public static function fullName(array $student): string
    {
        $middle = trim($student['middleName'] ?? '');
        $nickname = trim($student['nickname'] ?? '');
        $parts = [$student['firstName'] ?? '', $middle, $nickname !== '' ? "($nickname)" : '', $student['lastName'] ?? ''];
        return implode(' ', array_values(array_filter($parts, fn($p) => $p !== '')));
    }

    // array.find: the first item whose $key equals $value.
    public static function findBy(array $items, string $key, mixed $value): ?array
    {
        foreach ($items as $item) {
            if (($item[$key] ?? null) === $value) return $item;
        }
        return null;
    }
}

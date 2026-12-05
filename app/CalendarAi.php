<?php
// Reads a calendar or events photo with Google's Gemini and returns candidate
// {day, month, title, subtitle} events for an admin to review before adding
// any of them. Talks to Gemini's REST API directly (the Node version used
// Google's SDK, which sends the same request).

final class CalendarAi
{
    private const MODEL = 'gemini-3.1-flash-lite';
    private const MAX_EVENTS = 40;
    public const NOT_CONFIGURED_MESSAGE = 'AI event extraction is not set up yet. Add GEMINI_API_KEY to the server .env file.';

    private const PROMPT = <<<'TXT'
This image shows a school calendar, events list, or announcement with dates on it. Find every distinct event you can identify.

Respond with ONLY a raw JSON array of objects, one per event, each shaped exactly like this:
{"day": "12", "month": "Sep", "title": "Midterm Exams Begin", "subtitle": "All grades - Main building"}

Rules:
- "day" is the day-of-month as a plain number string (no leading zero, no "th"/"st"/"nd"). If an event spans multiple consecutive days in the same month, write it as "start-end", e.g. "19-20".
- "month" is a 3-letter English abbreviation: one of Jan, Feb, Mar, Apr, May, Jun, Jul, Aug, Sep, Oct, Nov, Dec.
- "title" is the short event name.
- "subtitle" is any extra detail shown (grade level, location, time) - use an empty string if none is visible.
- Skip anything without a clear date attached to it.
- Do not include markdown code fences, explanation, or any text outside the JSON array.
TXT;

    // Gemini's flash models return a 503 "high demand" error fairly often for
    // brief spells that clear within a couple of seconds: worth a couple of
    // quick automatic retries before making the admin click again.
    private const MAX_ATTEMPTS = 3;
    private const RETRY_DELAY_MS = 1500;

    public static function isConfigured(): bool
    {
        return Config::$geminiApiKey !== '';
    }

    // Throws with a message safe to show an admin directly.
    public static function extract(string $bytes, string $mimeType): array
    {
        if (!self::isConfigured()) throw new RuntimeException(self::NOT_CONFIGURED_MESSAGE);
        try {
            $response = self::generateWithRetry($bytes, $mimeType);
        } catch (RuntimeException $e) {
            error_log('[calendarAi] Gemini request failed: ' . $e->getMessage());
            throw new RuntimeException(self::friendlyError($e->getMessage()));
        }

        $trimmed = trim(preg_replace(['/^```(json)?/i', '/```$/'], '', trim($response)));
        $parsed = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) throw new RuntimeException('The AI could not read any events from this image. Try a clearer photo.');

        $events = self::normalizeEvents($parsed);
        if (!$events) throw new RuntimeException('No events with a clear date were found in this image.');
        return $events;
    }

    private static function generateWithRetry(string $bytes, string $mimeType): string
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return self::generate($bytes, $mimeType);
            } catch (RuntimeException $e) {
                $retryable = preg_match('/503|overloaded|high demand/i', $e->getMessage());
                if (!$retryable || $attempt === self::MAX_ATTEMPTS) throw $e;
                error_log("[calendarAi] Gemini request failed (attempt $attempt/" . self::MAX_ATTEMPTS . ', retrying): ' . $e->getMessage());
                usleep(self::RETRY_DELAY_MS * 1000);
            }
        }
    }

    private static function generate(string $bytes, string $mimeType): string
    {
        $body = Util::json(['contents' => [['parts' => [
            ['inlineData' => ['data' => base64_encode($bytes), 'mimeType' => $mimeType]],
            ['text' => self::PROMPT],
        ]]]]);
        $ch = curl_init(Config::$geminiApiUrl . '/v1beta/models/' . self::MODEL . ':generateContent');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . Config::$geminiApiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) throw new RuntimeException(curl_error($ch));
        $data = json_decode($raw, true);
        // "[503] The model is overloaded" carries both the status and Google's
        // own wording, which is what friendlyError reads.
        if ($status !== 200) throw new RuntimeException("[$status] " . ($data['error']['status'] ?? '') . ' ' . ($data['error']['message'] ?? $raw));
        $parts = $data['candidates'][0]['content']['parts'] ?? [];
        return implode('', array_map(fn($p) => $p['text'] ?? '', $parts));
    }

    // What to tell the admin when the AI service refuses or fails. The real
    // error is in the server log; this turns the common causes into something
    // they can act on.
    private static function friendlyError(string $message): string
    {
        if (preg_match('/API_KEY_INVALID|API key not valid|API key expired/i', $message)) {
            return 'The AI service key is not valid. The site owner needs to replace GEMINI_API_KEY.';
        }
        if (preg_match('/429|RESOURCE_EXHAUSTED|quota/i', $message)) return 'The AI service has reached its limit for now. Please try again later.';
        if (preg_match('/404|is not found|not supported for generateContent/i', $message)) {
            return 'The AI model this site uses is no longer available. The site needs an update.';
        }
        return 'Could not reach the AI service. Please try again in a moment.';
    }

    private static function normalizeEvents(mixed $parsed): array
    {
        if (!is_array($parsed) || !array_is_list($parsed)) throw new RuntimeException('The AI could not read any events from this image. Try a clearer photo.');
        $text = fn($e, $key) => is_array($e) && is_string($e[$key] ?? null) ? trim($e[$key]) : '';
        $events = [];
        foreach (array_slice($parsed, 0, self::MAX_EVENTS) as $e) {
            // Keeps a "19-20" range intact while stripping ordinal suffixes
            // ("19th-20th") and anything but digits and the range hyphen.
            $day = trim(preg_replace('/[^\d-]/', '', $text($e, 'day')), '-');
            $month = substr($text($e, 'month'), 0, 3);
            $monthNormalized = '';
            foreach (CalendarDates::MONTHS as $m) {
                if (strtolower($m) === strtolower($month)) $monthNormalized = $m;
            }
            $event = ['day' => $day, 'month' => $monthNormalized, 'title' => Util::slice($text($e, 'title'), 0, 200), 'subtitle' => Util::slice($text($e, 'subtitle'), 0, 200)];
            // A day, month or title the model couldn't really read is worse
            // than not offering that row at all.
            if ($event['day'] !== '' && $event['month'] !== '' && $event['title'] !== '') $events[] = $event;
        }
        return self::mergeConsecutiveDuplicates($events);
    }

    // The model is asked to write a multi-day event as one "19-20" range, but
    // sometimes lists it once per day instead, so same month/title/subtitle
    // events on consecutive days are joined back into one.
    private static function mergeConsecutiveDuplicates(array $events): array
    {
        $first = fn($day) => (int) explode('-', $day)[0];
        $last = fn($day) => (int) array_slice(explode('-', $day), -1)[0];
        usort($events, fn($a, $b) => (array_search($a['month'], CalendarDates::MONTHS) <=> array_search($b['month'], CalendarDates::MONTHS)) ?: $first($a['day']) <=> $first($b['day']));

        $merged = [];
        foreach ($events as $e) {
            $i = count($merged) - 1;
            if ($i >= 0 && $merged[$i]['month'] === $e['month'] && $merged[$i]['title'] === $e['title'] && $merged[$i]['subtitle'] === $e['subtitle']
                && $first($e['day']) === $last($merged[$i]['day']) + 1) {
                $merged[$i]['day'] = explode('-', $merged[$i]['day'])[0] . '-' . $last($e['day']);
                continue;
            }
            $merged[] = $e;
        }
        return $merged;
    }
}

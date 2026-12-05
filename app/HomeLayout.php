<?php
// Every part of the home page a student can show, hide and reorder, and the
// content options each one has.

final class HomeLayout
{
    public const WIDGETS = [
        ['id' => 'hero', 'title' => 'Welcome banner'],
        ['id' => 'jump', 'title' => 'Jump to'],
        ['id' => 'links', 'title' => 'Quick links'],
        ['id' => 'events', 'title' => 'Coming up'],
        ['id' => 'clubs', 'title' => 'Clubs'],
        ['id' => 'service', 'title' => 'Community service'],
    ];

    // The tiles the "Jump to" section can show, in the order they are drawn.
    public const JUMP_TILES = [
        ['id' => 'announcements', 'title' => 'Announcements'],
        ['id' => 'lunch', 'title' => 'Lunch'],
        ['id' => 'calendar', 'title' => 'Calendar'],
        ['id' => 'clubs', 'title' => 'Clubs'],
        ['id' => 'voice', 'title' => 'Student Voice'],
        ['id' => 'links', 'title' => 'Quick Links'],
        ['id' => 'community', 'title' => 'Community Service'],
        ['id' => 'council', 'title' => 'Meet Your Council'],
    ];

    // The buttons the welcome banner can show (up to four): this week's
    // slide, plus the same pages as the Jump to tiles.
    public const HERO_BUTTON_MAX = 4;
    private const CLUB_TYPES = ['all', 'community-service', 'after-school'];

    // order lists hold ids in the order the student dragged them into. An id
    // that is not in the list (a link or club added later) simply goes after
    // the ones that are.
    public const DEFAULT_SETTINGS = [
        // Buttons in the order shown (this week's slide is the Announcements page's job now).
        'hero' => ['showDate' => true, 'showButtons' => true, 'showCrest' => true, 'buttons' => ['lunch']],
        'jump' => ['tiles' => ['announcements', 'lunch', 'calendar', 'clubs', 'voice', 'links']],
        'events' => ['count' => 3, 'showSubtitle' => true],
        'clubs' => ['type' => 'all', 'count' => 5, 'showNames' => true, 'showMore' => true, 'order' => []],
        // showHours: the Grade 9-12 hours progress at the top.
        'service' => ['count' => 3, 'showDescription' => true, 'showHours' => true],
        // ids: null means every quick link.
        'links' => ['ids' => null, 'order' => []],
    ];

    public static function heroButtons(): array
    {
        return [['id' => 'slide', 'title' => "This week's slide"], ...self::JUMP_TILES];
    }

    private static function ids(): array
    {
        return array_column(self::WIDGETS, 'id');
    }

    private static function isKnown(mixed $id): bool
    {
        return is_string($id) && in_array($id, self::ids(), true);
    }

    private static function title(string $id): string
    {
        return Util::findBy(self::WIDGETS, 'id', $id)['title'];
    }

    private static function isList(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    private static function isIdList(mixed $v): bool
    {
        if (!self::isList($v) || count($v) > 200) return false;
        foreach ($v as $id) {
            if (!is_string($id) || $id === '' || Util::len($id) > 64) return false;
        }
        return count(array_unique($v)) === count($v);
    }

    private static function isIntBetween(mixed $v, int $min, int $max): bool
    {
        return (is_int($v) || (is_float($v) && floor($v) == $v)) && $v >= $min && $v <= $max;
    }

    // The base options with whatever of $keys was sent laid over them.
    private static function pick(array $base, mixed $input, array $keys): array
    {
        if (is_array($input)) {
            foreach ($keys as $k) {
                if (array_key_exists($k, $input)) $base[$k] = $input[$k];
            }
        }
        return $base;
    }

    // One validator per widget. Each takes what was sent, fills anything
    // missing from $base, and returns ['settings' => ...] or ['error' => ...].
    // Anything it does not know about is dropped, so only these options can
    // ever be stored.
    private static function validate(string $id, mixed $input, array $base): array
    {
        $bool = 'is_bool';
        switch ($id) {
            case 'hero':
                $s = self::pick($base, $input, ['showDate', 'showButtons', 'showCrest', 'buttons']);
                if (!$bool($s['showDate']) || !$bool($s['showButtons']) || !$bool($s['showCrest'])) return ['error' => 'The banner options must be on or off.'];
                $allowed = array_column(self::heroButtons(), 'id');
                if (!self::isIdList($s['buttons']) || array_diff($s['buttons'], $allowed) || count($s['buttons']) > self::HERO_BUTTON_MAX) {
                    return ['error' => 'Choose up to ' . self::HERO_BUTTON_MAX . ' banner buttons from the list.'];
                }
                return ['settings' => ['showDate' => $s['showDate'], 'showButtons' => $s['showButtons'], 'showCrest' => $s['showCrest'], 'buttons' => $s['buttons']]];
            case 'jump':
                $tiles = is_array($input) && array_key_exists('tiles', $input) ? $input['tiles'] : $base['tiles'];
                $tileIds = array_column(self::JUMP_TILES, 'id');
                if (!self::isList($tiles) || array_filter($tiles, fn($t) => !in_array($t, $tileIds, true)) || count(array_unique($tiles)) !== count($tiles)) {
                    return ['error' => 'Choose tiles from the list, each at most once.'];
                }
                if (!$tiles) return ['error' => 'Keep at least one tile, or hide the section instead.'];
                return ['settings' => ['tiles' => $tiles]];
            case 'events':
                $s = self::pick($base, $input, ['count', 'showSubtitle']);
                if (!self::isIntBetween($s['count'], 1, 10)) return ['error' => 'Show between 1 and 10 events.'];
                if (!$bool($s['showSubtitle'])) return ['error' => 'The event details must be on or off.'];
                return ['settings' => ['count' => (int) $s['count'], 'showSubtitle' => $s['showSubtitle']]];
            case 'clubs':
                $s = self::pick($base, $input, ['type', 'count', 'showNames', 'showMore', 'order']);
                if (!in_array($s['type'], self::CLUB_TYPES, true)) return ['error' => 'Choose all clubs, community service clubs or after school clubs.'];
                if (!self::isIntBetween($s['count'], 3, 12)) return ['error' => 'Show between 3 and 12 clubs.'];
                if (!$bool($s['showNames']) || !$bool($s['showMore'])) return ['error' => 'The club options must be on or off.'];
                if (!self::isIdList($s['order'])) return ['error' => 'The club order must be a list of clubs.'];
                return ['settings' => ['type' => $s['type'], 'count' => (int) $s['count'], 'showNames' => $s['showNames'], 'showMore' => $s['showMore'], 'order' => $s['order']]];
            case 'service':
                $s = self::pick($base, $input, ['count', 'showDescription', 'showHours']);
                if (!self::isIntBetween($s['count'], 1, 5)) return ['error' => 'Show between 1 and 5 posts.'];
                if (!$bool($s['showDescription']) || !$bool($s['showHours'])) return ['error' => 'The community service options must be on or off.'];
                return ['settings' => ['count' => (int) $s['count'], 'showDescription' => $s['showDescription'], 'showHours' => $s['showHours']]];
            case 'links':
                $s = self::pick($base, $input, ['ids', 'order']);
                if (!self::isIdList($s['order'])) return ['error' => 'The quick link order must be a list of links.'];
                if ($s['ids'] === null) return ['settings' => ['ids' => null, 'order' => $s['order']]];
                if (!self::isIdList($s['ids']) || count($s['ids']) > 100) return ['error' => 'Choose quick links from the list.'];
                return ['settings' => ['ids' => $s['ids'], 'order' => $s['order']]];
        }
        throw new LogicException("Unknown widget $id");
    }

    // Saved settings turned into the full set: anything missing or no longer
    // valid falls back to the standard value for that widget.
    private static function resolveSettings(mixed $saved): array
    {
        $out = [];
        foreach (self::ids() as $id) {
            $result = self::validate($id, is_array($saved) ? ($saved[$id] ?? null) : null, self::DEFAULT_SETTINGS[$id]);
            $out[$id] = $result['settings'] ?? self::DEFAULT_SETTINGS[$id];
        }
        return $out;
    }

    // A saved layout turned into the full, safe picture: every widget appears
    // once in the saved order, and any widget added to the site later is
    // appended in its standard place instead of silently missing.
    public static function resolve(?array $saved): array
    {
        $savedOrder = self::isList($saved['order'] ?? null) ? array_filter($saved['order'], [self::class, 'isKnown']) : [];
        $order = array_values(array_unique($savedOrder));
        foreach (self::ids() as $id) {
            if (!in_array($id, $order, true)) $order[] = $id;
        }
        $hidden = self::isList($saved['hidden'] ?? null) ? array_values(array_unique(array_filter($saved['hidden'], [self::class, 'isKnown']))) : [];
        return ['order' => $order, 'hidden' => $hidden, 'settings' => self::resolveSettings($saved['settings'] ?? null)];
    }

    // One section's options checked on their own, for the live preview in
    // edit mode. $saved is the student's saved settings, used for anything
    // the request leaves out.
    public static function validateWidgetSettings(mixed $id, mixed $input, mixed $saved): array
    {
        if (!self::isKnown($id)) return ['error' => 'Unknown section.'];
        $result = self::validate($id, $input, self::resolveSettings($saved)[$id]);
        return isset($result['error']) ? ['error' => self::title($id) . ': ' . $result['error']] : $result;
    }

    // What a student sends when saving. $current is their saved layout; any
    // content option the request leaves out stays as it was.
    // $settingsIsObject: whether `settings` was sent as a JSON object.
    public static function validateInput(mixed $body, ?array $current, bool $settingsIsObject): array
    {
        $order = $body['order'] ?? null;
        $hidden = $body['hidden'] ?? null;
        $ids = self::ids();
        if (!self::isList($order) || !self::isList($hidden)) return ['error' => 'Send the widget order and the hidden widgets as lists.'];
        if (count($order) !== count($ids) || array_filter($order, fn($id) => !self::isKnown($id)) || count(array_unique($order)) !== count($ids)) {
            return ['error' => 'The order must list every widget exactly once.'];
        }
        if (array_filter($hidden, fn($id) => !self::isKnown($id)) || count(array_unique($hidden)) !== count($hidden)) {
            return ['error' => 'The hidden widgets must be known widgets, listed once each.'];
        }

        $hasSettings = is_array($body) && array_key_exists('settings', $body);
        $settings = $hasSettings ? $body['settings'] : null;
        if ($hasSettings && !$settingsIsObject) {
            return ['error' => 'The content options must be an object.'];
        }
        if ($settings && array_filter(array_keys($settings), fn($k) => !self::isKnown($k))) return ['error' => 'Unknown section in the content options.'];

        $base = self::resolveSettings($current['settings'] ?? null);
        $merged = [];
        foreach ($ids as $id) {
            $result = self::validate($id, $settings[$id] ?? null, $base[$id]);
            if (isset($result['error'])) return ['error' => self::title($id) . ': ' . $result['error']];
            $merged[$id] = $result['settings'];
        }
        return ['layout' => ['order' => $order, 'hidden' => $hidden, 'settings' => $merged]];
    }
}

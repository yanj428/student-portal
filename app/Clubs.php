<?php
// Works out which club a typed name means, so a community service post can
// show that club's exact name and logo even when it was typed a bit
// differently ("betterworld thailand", "Pawservation").

final class Clubs
{
    private static function normalize(mixed $s): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower((string) $s));
    }

    // The club, or null when nothing fits or more than one club could. A wrong
    // guess would put the wrong logo on a post, so no match is better.
    public static function find(array $clubs, mixed $text, ?string $preferredId = null): ?array
    {
        if ($preferredId) {
            $kept = Util::findBy($clubs, 'id', $preferredId);
            if ($kept) return $kept;
        }
        $wanted = self::normalize($text);
        if (strlen($wanted) < 3) return null;

        $exact = array_values(array_filter($clubs, fn($c) => self::normalize($c['name']) === $wanted));
        if (count($exact) === 1) return $exact[0];
        if (count($exact) > 1) return null;

        // One name inside the other: "Pawservation" for "Pawservation Club",
        // or the club's name inside a longer phrase.
        $partial = array_values(array_filter($clubs, function ($c) use ($wanted) {
            $name = self::normalize($c['name']);
            return strlen($name) >= 3 && (str_contains($name, $wanted) || str_contains($wanted, $name));
        }));
        return count($partial) === 1 ? $partial[0] : null;
    }
}

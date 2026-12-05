<?php
// Reads a Canva embed from what an admin pasted: either the embed link itself
// (https://www.canva.com/design/.../view?embed) or the whole embed code Canva
// gives out. Only the frame's address is kept, never any of the pasted HTML.

use Uri\WhatWg\Url as WhatWgUrl;

final class Canva
{
    private static function decodeEntities(string $text): string
    {
        $text = preg_replace('/&amp;/i', '&', $text);
        $text = preg_replace('/&#x2F;/i', '/', $text);
        $text = str_replace('&#47;', '/', $text);
        return preg_replace('/&quot;/i', '"', $text);
    }

    // The query's parameter names, decoded as URLSearchParams would.
    private static function queryNames(?string $query): array
    {
        if ($query === null || $query === '') return [];
        return array_map(fn($pair) => urldecode(explode('=', $pair, 2)[0]), explode('&', $query));
    }

    // Returns ['url' => ...] (always ending in ?embed) or ['error' => ...].
    public static function extractEmbed(mixed $input): array
    {
        $text = is_string($input) ? trim($input) : '';
        if ($text === '') return ['url' => ''];

        // Pasted embed code: take the address from the <iframe src="...">.
        if (str_contains($text, '<')) {
            if (!preg_match('/<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1/is', $text, $m)) {
                return ['error' => 'That embed code has no frame address in it. Paste the embed link, or the whole embed code from Canva.'];
            }
            $text = trim(self::decodeEntities($m[2]));
        }

        $urlError = Url::validateOptional($text, 'Embed link', ['canva.com']);
        if ($urlError) return ['error' => str_replace('must be a canva.com link', 'must be a Canva (canva.com) link', $urlError)];
        $url = WhatWgUrl::parse(Url::normalize($text));
        if (!str_starts_with($url->getPath(), '/design/')) return ['error' => 'That is not a link to a Canva design.'];
        if (!in_array('embed', self::queryNames($url->getQuery()), true)) $url = $url->withQuery('embed');
        return ['url' => $url->toAsciiString()];
    }

    // The normal "open it" link for an embed address: the same design without ?embed.
    public static function viewUrlFromEmbed(string $embedUrl): string
    {
        $url = WhatWgUrl::parse($embedUrl);
        if (!$url) return '';
        $query = $url->getQuery();
        $kept = $query === null || $query === '' ? [] : array_values(array_filter(
            explode('&', $query),
            fn($pair) => urldecode(explode('=', $pair, 2)[0]) !== 'embed'
        ));
        return $url->withQuery($kept ? implode('&', $kept) : null)->toAsciiString();
    }
}

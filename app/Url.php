<?php
// Shared link validation for every admin-editable URL field. Rejects
// anything that isn't a genuine http(s):// link: this is what stops a
// `javascript:` URL from being saved as a "quick link" or embed and then
// executed when a student clicks it (the pages that render these already
// escape the text itself, but escaping doesn't stop a link's own scheme
// from doing something dangerous when followed). Defaults to https-only;
// pass allowHttp for the few fields (Quick Links, evidence links) where a
// plain http:// link is a real, legitimate case.
//
// Parsed with PHP's WHATWG URL class, the same standard as Node's `new URL`,
// so a link is accepted, rejected and rewritten exactly as before.

use Uri\WhatWg\Url as WhatWgUrl;

final class Url
{
    private static function parse(mixed $value): ?WhatWgUrl
    {
        if (!is_string($value) || trim($value) === '') return null;
        return WhatWgUrl::parse(trim($value));
    }

    private static function isHttpsUrl(mixed $value, bool $allowHttp): bool
    {
        $scheme = self::parse($value)?->getScheme();
        return $scheme === 'https' || ($allowHttp && $scheme === 'http');
    }

    private static function hostMatches(string $value, array $allowedHosts): bool
    {
        $host = strtolower((string) self::parse($value)?->getAsciiHost());
        foreach ($allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, ".$allowed")) return true;
        }
        return false;
    }

    // For a URL field that's allowed to be blank (most of these links are
    // optional). Returns an error message, or null if the value is fine.
    public static function validateOptional(mixed $value, ?string $fieldName = null, ?array $allowedHosts = null, bool $allowHttp = false): ?string
    {
        if ($value === null || $value === '') return null;
        $name = $fieldName ?: 'Link';
        if (!self::isHttpsUrl($value, $allowHttp)) {
            return "$name must be a valid " . ($allowHttp ? 'http:// or https://' : 'https://') . ' link.';
        }
        if ($allowedHosts && !self::hostMatches($value, $allowedHosts)) {
            return "$name must be a " . implode(' or ', $allowedHosts) . ' link.';
        }
        return null;
    }

    // The URL re-serialized through the parser rather than the raw text as
    // typed: this percent-encodes characters like `"` and `'` that have no
    // business in a URL but could otherwise break out of an href="..." if a
    // page ever rendered one without escaping quotes. Only call after
    // validateOptional has accepted the value.
    public static function normalize(mixed $value): string
    {
        if ($value === null || $value === '') return '';
        return self::parse($value)->toAsciiString();
    }
}

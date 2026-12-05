<?php
// The part of the WHATWG URL standard (what Node's `new URL` and browsers
// follow) that this site needs, for http and https links only. PHP's own
// Uri\WhatWg\Url only exists from PHP 8.5, and the school's server may be
// older. parse_url() is not a substitute: it disagrees with browsers on
// links like `https://canva.com\@evil.com`, and a link is only safe to
// accept if we read its host the way the browser that follows it will.

final class WebUrl
{
    private const DEFAULT_PORTS = ['http' => '80', 'https' => '443'];

    private function __construct(
        private string $scheme,
        private string $userinfo,
        private string $host,
        private string $port,
        private string $path,
        private ?string $query,
        private ?string $fragment,
    ) {}

    // Null for anything that is not a valid http(s) URL.
    public static function parse(string $input): ?self
    {
        // Leading/trailing controls and spaces go, and tabs/newlines anywhere.
        $input = str_replace(["\t", "\n", "\r"], '', trim($input, "\x00..\x20"));
        if (!preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):(.*)$/s', $input, $m)) return null;
        $scheme = strtolower($m[1]);
        if (!isset(self::DEFAULT_PORTS[$scheme])) return null;

        // In http(s) URLs a backslash is a slash, and any number of slashes
        // (even none: `https:example.com`) lead to the host.
        $rest = ltrim($m[2], '/\\');
        $authorityEnd = strcspn($rest, '/\\?#');
        $authority = substr($rest, 0, $authorityEnd);
        $rest = substr($rest, $authorityEnd);

        $userinfo = '';
        $at = strrpos($authority, '@');
        if ($at !== false) {
            $userinfo = self::encode(substr($authority, 0, $at), '/[^!$&\'()*+,\-.0-9:;=A-Z_a-z~%]/');
            $authority = substr($authority, $at + 1);
        }

        // host[:port], where an IPv6 host is in brackets and has colons of its own.
        if (!preg_match('/^(\[[^\]]*\]|[^:]*)(?::([^:]*))?$/s', $authority, $am)) return null;
        $port = $am[2] ?? '';
        if ($port !== '') {
            if (!ctype_digit($port) || (int) $port > 65535) return null;
            $port = (string) (int) $port;
            if ($port === self::DEFAULT_PORTS[$scheme]) $port = '';
        }
        $host = self::host($am[1]);
        if ($host === null) return null;

        $fragment = null;
        $hash = strpos($rest, '#');
        if ($hash !== false) {
            $fragment = self::encode(substr($rest, $hash + 1), '/[\x00-\x20"<>`\x7F-\xFF]/');
            $rest = substr($rest, 0, $hash);
        }
        $query = null;
        $q = strpos($rest, '?');
        if ($q !== false) {
            $query = self::encode(substr($rest, $q + 1), '/[\x00-\x20"#<>\'\x7F-\xFF]/');
            $rest = substr($rest, 0, $q);
        }
        $path = self::path(str_replace('\\', '/', $rest));

        return new self($scheme, $userinfo, $host, $port, $path, $query, $fragment);
    }

    private static function host(string $raw): ?string
    {
        if ($raw === '') return null;
        if (str_starts_with($raw, '[')) {
            return preg_match('/^\[[0-9A-Fa-f:.]+\]$/', $raw) ? strtolower($raw) : null;
        }
        $host = rawurldecode($raw);
        if (preg_match('/[^\x00-\x7F]/', $host)) {
            $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($host === false) return null;
        }
        $host = strtolower($host);
        // The characters the standard forbids in a host.
        if ($host === '' || preg_match('/[\x00-\x20#%\/:<>?@\[\\\\\]^|\x7F]/', $host)) return null;
        return $host;
    }

    private static function path(string $raw): string
    {
        $segments = [];
        $parts = explode('/', ltrim($raw, '/'));
        $last = count($parts) - 1;
        foreach ($parts as $i => $segment) {
            $lower = strtolower($segment);
            if (in_array($lower, ['..', '.%2e', '%2e.', '%2e%2e'], true)) {
                array_pop($segments);
                if ($i === $last) $segments[] = '';
            } elseif (in_array($lower, ['.', '%2e'], true)) {
                if ($i === $last) $segments[] = '';
            } else {
                $segments[] = self::encode($segment, '/[\x00-\x20"#<>?`{}\x7F-\xFF]/');
            }
        }
        return '/' . implode('/', $segments);
    }

    // Percent-encodes every byte the pattern matches.
    private static function encode(string $text, string $pattern): string
    {
        return preg_replace_callback($pattern, fn($c) => sprintf('%%%02X', ord($c[0])), $text);
    }

    public function getScheme(): string { return $this->scheme; }
    public function getAsciiHost(): string { return $this->host; }
    public function getPath(): string { return $this->path; }
    public function getQuery(): ?string { return $this->query; }

    public function withQuery(?string $query): self
    {
        $copy = clone $this;
        $copy->query = $query === null ? null : self::encode($query, '/[\x00-\x20"#<>\'\x7F-\xFF]/');
        return $copy;
    }

    public function toAsciiString(): string
    {
        return $this->scheme . '://'
            . ($this->userinfo !== '' ? $this->userinfo . '@' : '')
            . $this->host
            . ($this->port !== '' ? ':' . $this->port : '')
            . $this->path
            . ($this->query !== null ? '?' . $this->query : '')
            . ($this->fragment !== null ? '#' . $this->fragment : '');
    }
}

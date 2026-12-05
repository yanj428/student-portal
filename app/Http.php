<?php
// The incoming request and the outgoing response.

final class Request
{
    public string $method;
    public string $path;
    public string $originalUrl;
    public array $query;
    // The decoded JSON body (or form fields for an upload); null when there was none.
    public ?array $body = null;
    public array $params = [];
    public string $ip;
    // Set by the Auth checks once they pass.
    public ?array $student = null;
    public ?array $admin = null;
    // A checked upload (see Uploads): name, size, tmp path, real type.
    public ?array $file = null;
    private array $objectKeys = [];

    public function __construct()
    {
        $this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $this->originalUrl = $_SERVER['REQUEST_URI'] ?? '/';
        $this->path = rawurldecode(parse_url($this->originalUrl, PHP_URL_PATH) ?: '/');
        $this->query = $_GET;
        $this->ip = self::clientIp();
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (strtolower($name) === 'content-type') $key = 'CONTENT_TYPE';
        if (strtolower($name) === 'content-length') $key = 'CONTENT_LENGTH';
        $value = $_SERVER[$key] ?? null;
        return $value === null || $value === '' ? null : $value;
    }

    public function host(): string
    {
        return $this->header('host') ?? '';
    }

    public function input(string $key): mixed
    {
        return $this->body[$key] ?? null;
    }

    public function hasInput(string $key): bool
    {
        return is_array($this->body) && array_key_exists($key, $this->body);
    }

    // Reads a JSON body the way express.json does: only for a JSON content
    // type, at most 100kb, and only an object or array. Anything else that
    // claims to be JSON is a 400.
    public function readJsonBody(): ?Response
    {
        $type = strtolower($this->header('content-type') ?? '');
        if (!str_contains($type, 'json')) {
            if (str_starts_with($type, 'multipart/form-data')) {
                // PHP only parses a form upload by itself for POST; edits use PUT.
                if ($this->method !== 'POST') [$_POST, $_FILES] = request_parse_body();
                $this->body = $_POST;
            }
            return null;
        }
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) return null;
        if (strlen($raw) > 100 * 1024) return Response::json(['error' => 'Something went wrong. Please try again.'], 413);
        $first = ltrim($raw)[0] ?? '';
        $decoded = json_decode($raw, true);
        if (($first !== '{' && $first !== '[') || json_last_error() !== JSON_ERROR_NONE) {
            return Response::json(['error' => 'Something went wrong. Please try again.'], 400);
        }
        $this->body = $decoded;
        $this->objectKeys = is_object($top = json_decode($raw)) ? array_keys(array_filter(get_object_vars($top), 'is_object')) : [];
        return null;
    }

    // Whether the JSON body's field $key is an object. Decoded to PHP arrays,
    // `{}` and `[]` look the same, and a few checks need to tell them apart.
    public function isJsonObject(string $key): bool
    {
        return in_array($key, $this->objectKeys, true);
    }

    // Behind a reverse proxy (TRUST_PROXY set) the real visitor is the last
    // address the trusted proxy added; otherwise it's the direct connection.
    private static function clientIp(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        $hops = Config::$trustProxy === false ? 0 : (ctype_digit((string) Config::$trustProxy) ? (int) Config::$trustProxy : 1);
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($hops > 0 && $forwarded !== '') {
            $chain = array_map('trim', explode(',', $forwarded));
            $chain[] = $remote;
            $index = max(0, count($chain) - 1 - $hops);
            return $chain[$index];
        }
        return $remote;
    }
}

final class Response
{
    public int $status = 200;
    public array $headers = [];
    public string $body = '';
    public ?string $file = null;
    private array $cookies = [];

    public static function json(mixed $data, int $status = 200): self
    {
        $res = new self();
        $res->status = $status;
        $res->headers['Content-Type'] = 'application/json; charset=utf-8';
        $res->body = Util::json($data);
        return $res;
    }

    public static function error(string $message, int $status, array $extra = []): self
    {
        return self::json(['error' => $message, ...$extra], $status);
    }

    public static function html(string $html, int $status = 200): self
    {
        $res = new self();
        $res->status = $status;
        $res->headers['Content-Type'] = 'text/html; charset=utf-8';
        $res->body = $html;
        return $res;
    }

    public static function redirect(string $location, int $status = 302): self
    {
        $res = new self();
        $res->status = $status;
        $res->headers['Location'] = $location;
        $res->headers['Content-Type'] = 'text/plain; charset=utf-8';
        $res->body = ($status === 301 ? 'Moved Permanently' : 'Found') . '. Redirecting to ' . $location;
        return $res;
    }

    public static function file(string $path, string $contentType, int $status = 200): self
    {
        $res = new self();
        $res->status = $status;
        $res->file = $path;
        $res->headers['Content-Type'] = $contentType;
        return $res;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    // Written by hand, in the same form Express wrote it: setcookie() names
    // the attributes in lower case and adds Max-Age.
    public function setCookie(string $name, string $value, int $expires, bool $secure): void
    {
        $this->cookies[] = "$name=" . rawurlencode($value) . '; Path=/; Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT; HttpOnly'
            . ($secure ? '; Secure' : '') . '; SameSite=Lax';
    }

    public function clearCookie(string $name): void
    {
        $this->cookies[] = "$name=; Path=/; Expires=Thu, 01 Jan 1970 00:00:00 GMT";
    }

    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) header("$name: $value");
        foreach ($this->cookies as $cookie) header("Set-Cookie: $cookie", false);
        if ($this->file !== null) {
            header('Content-Length: ' . filesize($this->file));
            if (!$headOnly) readfile($this->file);
            return;
        }
        if (!$headOnly) echo $this->body;
    }
}

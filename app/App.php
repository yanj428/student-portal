<?php
// Handles one request from start to finish, in the same order the Node
// version did: security headers, the cross-site check, the session, the API
// endpoints, the clean-URL redirects, the rendered pages, then static files.

final class App
{
    private array $routes = [];

    private const CSP = "default-src 'self';base-uri 'self';font-src 'self' https://fonts.gstatic.com;form-action 'self';frame-ancestors 'none';"
        . "img-src 'self' data:;object-src 'none';script-src 'self';script-src-attr 'none';style-src 'self' https://fonts.googleapis.com;"
        . "connect-src 'self';frame-src 'self' https://canva.com https://*.canva.com https://canva.link https://*.canva.link";

    private const MIME = [
        'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'map' => 'application/json', 'wasm' => 'application/wasm',
        'bcmap' => 'application/octet-stream', 'pfb' => 'application/octet-stream', 'ttf' => 'font/ttf', 'icc' => 'application/vnd.iccprofile',
    ];

    // Each route takes its checks first, then the handler, like Express
    // middleware: the first one to return a response answers the request.
    public function get(string $path, callable ...$handlers): void { $this->add('GET', $path, $handlers); }
    public function post(string $path, callable ...$handlers): void { $this->add('POST', $path, $handlers); }
    public function put(string $path, callable ...$handlers): void { $this->add('PUT', $path, $handlers); }
    public function patch(string $path, callable ...$handlers): void { $this->add('PATCH', $path, $handlers); }
    public function delete(string $path, callable ...$handlers): void { $this->add('DELETE', $path, $handlers); }

    private function add(string $method, string $path, array $handlers): void
    {
        $pattern = '#^' . preg_replace('#:([A-Za-z]+)#', '(?P<$1>[^/]+)', $path) . '$#';
        $this->routes[] = [$method, $pattern, $handlers];
    }

    public function run(): void
    {
        $req = new Request();
        try {
            $res = $this->handle($req);
        } catch (Throwable $e) {
            // Only the message and stack: request bodies can hold passwords.
            error_log($e->getMessage() . "\n" . $e->getTraceAsString());
            $res = Response::error('Something went wrong. Please try again.', 500);
        }
        // Only once really on HTTPS: in local http:// testing it would make the
        // browser try https for our own files and fail.
        if (!isset($res->headers['Content-Security-Policy'])) $res->header('Content-Security-Policy', self::CSP . (Config::$cookieSecure ? ';upgrade-insecure-requests' : ''));
        foreach (self::securityHeaders() as $name => $value) $res->header($name, $value);
        if (str_starts_with($req->path, '/api/')) $res->header('Cache-Control', 'no-store');
        Session::commit($res);
        $res->send($req->method === 'HEAD');
    }

    private function handle(Request $req): Response
    {
        if ($blocked = self::csrf($req)) return $blocked;
        if ($bad = $req->readJsonBody()) return $bad;
        Session::start();

        $method = $req->method === 'HEAD' ? 'GET' : $req->method;
        foreach ($this->routes as [$routeMethod, $pattern, $handlers]) {
            if ($routeMethod !== $method || !preg_match($pattern, $req->path, $m)) continue;
            $req->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            foreach ($handlers as $handler) {
                if ($res = $handler($req)) return $res;
            }
            throw new LogicException("No response from $method {$req->path}");
        }

        if ($redirect = self::cleanUrl($req)) return $redirect;
        if ($page = Pages::render($req)) return $page;
        if ($method === 'GET') {
            if ($req->path === '/admin') return self::staticFile(Config::$rootDir . '/public/admin.html');
            if ($file = $this->publicFile($req)) return $file;
        }
        $isPage = $method === 'GET' && !str_starts_with($req->path, '/api/');
        return $isPage
            ? self::staticFile(Config::$rootDir . '/public/not-found.html', 404)
            : Response::error('Not found.', 404);
    }

    // Blocks cross-site requests that change something. Browsers attach an
    // Origin header to fetch requests; one that doesn't match our own host is
    // another site trying to act with a signed-in user's cookie. Tools that
    // send no Origin at all carry no browser cookies to abuse.
    private static function csrf(Request $req): ?Response
    {
        if (!in_array($req->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return null;
        $origin = $req->header('origin');
        if ($origin === null) return null;
        $parts = parse_url($origin);
        if (!$parts || empty($parts['host']) || empty($parts['scheme'])) return Response::error('Invalid request origin.', 403);
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if ($host !== $req->host()) return Response::error('Cross-site request blocked.', 403);
        return null;
    }

    // Old links ending in .html and trailing slashes are permanently
    // redirected to the clean address, keeping any query string.
    private static function cleanUrl(Request $req): ?Response
    {
        if ($req->method !== 'GET' && $req->method !== 'HEAD') return null;
        $path = $req->path;
        if ($path === '/index.html') $clean = '/';
        elseif (str_ends_with($path, '.html')) $clean = substr($path, 0, -5);
        elseif (strlen($path) > 1 && str_ends_with($path, '/')) $clean = $path;
        else return null;
        // "//host/x.html" would otherwise become "//host/x", a redirect to
        // another site; browsers treat a backslash as a slash, so it's refused.
        if (str_contains($clean, '\\')) return null;
        $clean = '/' . trim($clean, '/');
        $q = strpos($req->originalUrl, '?');
        return Response::redirect($clean . ($q === false ? '' : substr($req->originalUrl, $q)), 301);
    }

    // Uploaded images, and public/ (which includes the pdf.js copy the admin page uses).
    // Nothing outside those folders can be reached.
    private function publicFile(Request $req): ?Response
    {
        $path = $req->path;
        if (str_starts_with($path, '/uploads/')) {
            $res = self::fileWithin(Config::$uploadsDir, substr($path, 8));
            // The lunch menu can be a PDF shown in a frame on our own lunch
            // page; only those PDF responses may be framed, and only by us.
            if ($res && str_ends_with(strtolower($path), '.pdf')) $res->header('Content-Security-Policy', "frame-ancestors 'self'");
            return $res;
        }
        return self::fileWithin(Config::$rootDir . '/public', $path, true);
    }

    private static function fileWithin(string $base, string $relative, bool $tryHtml = false): ?Response
    {
        $baseReal = realpath($base);
        if ($baseReal === false || str_contains($relative, "\0")) return null;
        $candidates = [$baseReal . $relative];
        if ($tryHtml && !preg_match('/\.[a-z0-9]+$/i', $relative)) $candidates[] = $baseReal . $relative . '.html';
        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if ($real === false || !is_file($real) || !str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR)) continue;
            // The PHP entry files and server settings are never sent as files.
            $name = basename($real);
            if ($name[0] === '.' || str_ends_with($name, '.php')) return null;
            return self::staticFile($real);
        }
        return null;
    }

    public static function staticFile(string $path, int $status = 200): Response
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $res = Response::file($path, self::MIME[$ext] ?? 'application/octet-stream', $status);
        $res->header('Cache-Control', 'public, max-age=0');
        return $res;
    }

    // The same headers helmet sent. HSTS only once the site is really on HTTPS.
    private static function securityHeaders(): array
    {
        $headers = [
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Origin-Agent-Cluster' => '?1',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-DNS-Prefetch-Control' => 'off',
            'X-Download-Options' => 'noopen',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'X-XSS-Protection' => '0',
        ];
        if (Config::$cookieSecure) $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        return $headers;
    }
}

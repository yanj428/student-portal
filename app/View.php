<?php
// Renders the page templates in app/views. A template is plain PHP with the
// variables passed to it; `$include('partials/x', [...])` draws another
// template with the same variables plus any given, as EJS includes did.

final class View
{
    public static function render(string $name, array $vars = []): string
    {
        $include = fn(string $partial, array $extra = []) => self::render($partial, [...$vars, ...$extra]);
        $file = __DIR__ . "/views/$name.php";
        return (static function () use ($file, $vars, $include) {
            extract($vars);
            ob_start();
            try {
                require $file;
                return ob_get_clean();
            } catch (Throwable $e) {
                ob_end_clean();
                throw $e;
            }
        })();
    }
}

// Escapes text for HTML exactly as EJS's <%= %> did.
function e(mixed $value): string
{
    return strtr((string) $value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&#34;', "'" => '&#39;']);
}

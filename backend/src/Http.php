<?php
declare(strict_types=1);

namespace Familie;

/** Fehler, der als JSON {"error": ..., "code": ...} beim Aufrufer ankommt. */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}

/** Eine eingehende Anfrage, unabhängig vom Webserver (damit die Tests ohne Server laufen). */
final class Request
{
    /** @param array<string,string> $headers Namen kleingeschrieben */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly array $cookies = [],
        public readonly string $ip = '',
        public readonly bool $https = true,
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = preg_replace('#^/api(?=/|$)#', '', rawurldecode($uri)) ?: '/';
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower($headers['x-forwarded-proto'] ?? '') === 'https';
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $headers,
            (string) file_get_contents('php://input'),
            $_COOKIE,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            $https,
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        if ($this->body === '') {
            return [];
        }
        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'Ungültiges JSON');
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new HttpError(400, 'JSON-Objekt erwartet');
        }
        return $data;
    }
}

final class Response
{
    /** @var array<string,string> */
    public array $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'];
    /** @var list<string> fertige Set-Cookie-Zeilen */
    public array $cookies = [];
    public function __construct(public int $status = 200, public string $body = '')
    {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /** Für Tests: Antwort als Array. */
    public function data(): mixed
    {
        return json_decode($this->body, true);
    }

    /**
     * JSON gepackt schicken, wenn der Browser das kann (die Budgetplanung schrumpft von 200 auf 30 KB).
     * Packt PHP schon selbst (zlib.output_compression), bleibt die Antwort, wie sie ist.
     */
    public function compress(string $acceptEncoding): self
    {
        if (strlen($this->body) < 1000 || isset($this->headers['Content-Encoding']) || !function_exists('gzencode')
            || !preg_match('/\bgzip\b(?!\s*;\s*q=0(?:\.0*)?\s*(?:,|$))/i', $acceptEncoding)
            || !str_starts_with($this->headers['Content-Type'] ?? '', 'application/json')
            || filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOL) || (int) ini_get('zlib.output_compression') > 0) {
            return $this;
        }
        $this->body = (string) gzencode($this->body, 5);
        $this->headers['Content-Encoding'] = 'gzip';
        $this->headers['Vary'] = 'Accept-Encoding';
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        foreach ($this->cookies as $cookie) {
            header("Set-Cookie: $cookie", false);
        }
        echo $this->body;
    }
}

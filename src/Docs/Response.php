<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/** One answer from the pages: status, headers (lower-case names) and the body (null: none). */
final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly ?string $body,
    ) {
    }

    /** Sends it with header() and echo (plain PHP, the built-in server, FPM). */
    public function emit(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $k => $v) {
                header(self::headerCase($k) . ': ' . $v, true);
            }
        }
        if ($this->body !== null) {
            echo $this->body;
        }
    }

    public static function headerCase(string $name): string
    {
        return $name === 'etag' ? 'ETag' : implode('-', array_map('ucfirst', explode('-', $name)));
    }
}

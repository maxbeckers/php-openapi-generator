<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

final readonly class Diagnostic
{
    public const ERROR = 'error';
    public const WARNING = 'warning';

    /** @param array{source: string, pointer: string, line: ?int, column: ?int}|null $origin */
    public function __construct(
        public string $code,
        public string $severity,
        public string $pointer,
        public string $message,
        public string $hint,
        public ?string $document = null,
        public ?array $origin = null,
    ) {
    }

    public function __toString(): string
    {
        $text = sprintf(
            '[%s] %s at %s#%s: %s %s',
            $this->severity,
            $this->code,
            $this->document ?? '(resolved document; original source unavailable)',
            $this->pointer,
            $this->message,
            $this->hint,
        );
        if ($this->origin !== null) {
            $source = json_encode($this->origin['source'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $pointer = json_encode($this->origin['pointer'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $position = $this->origin['line'] === null ? '' : ':' . $this->origin['line'] . ':' . $this->origin['column'];
            $text .= sprintf(' (bundle source %s%s#%s; informational)', $source, $position, $pointer);
        }

        return $text;
    }

    public static function append(string $pointer, string $token): string
    {
        return $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], $token);
    }
}

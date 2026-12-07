<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use Closure;

/**
 * Creates diagnostics whose severity follows the strict-validation setting
 * unless a finding is blocking, and maps pointers to their source document.
 */
final readonly class DiagnosticReporter
{
    private const CONFIGURATION_DOCUMENT = '(configuration)';

    /** @param Closure(string): array{?string, string} $locate */
    public function __construct(
        private DiagnosticBag $diagnostics,
        private bool $strict,
        private Closure $locate,
    ) {
    }

    public static function forConfiguration(DiagnosticBag $diagnostics, bool $strict): self
    {
        return new self($diagnostics, $strict, static fn (string $pointer): array => [self::CONFIGURATION_DOCUMENT, $pointer]);
    }

    public function report(string $code, string $pointer, string $message, string $hint, bool $blocking = false): void
    {
        [$document, $pointer] = ($this->locate)($pointer);
        $severity = $blocking || $this->strict ? Diagnostic::ERROR : Diagnostic::WARNING;
        $this->diagnostics->add(new Diagnostic($code, $severity, $pointer, $message, $hint, $document));
    }

    public function error(string $code, string $pointer, string $message, string $hint): void
    {
        $this->report($code, $pointer, $message, $hint, true);
    }
}

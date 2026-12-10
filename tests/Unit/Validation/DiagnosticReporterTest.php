<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation;

use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use PHPUnit\Framework\TestCase;

final class DiagnosticReporterTest extends TestCase
{
    public function testNonBlockingFindingsAreWarningsUnlessStrict(): void
    {
        self::assertSame(Diagnostic::WARNING, $this->reportedSeverity(strict: false, blocking: false));
        self::assertSame(Diagnostic::ERROR, $this->reportedSeverity(strict: true, blocking: false));
    }

    public function testBlockingFindingsAreAlwaysErrors(): void
    {
        self::assertSame(Diagnostic::ERROR, $this->reportedSeverity(strict: false, blocking: true));
    }

    public function testErrorIsBlocking(): void
    {
        $bag = new DiagnosticBag();
        DiagnosticReporter::forConfiguration($bag, false)->error('config.invalid', '/outputDir', 'Invalid.', 'Fix it.');

        self::assertSame(Diagnostic::ERROR, $bag->all()[0]->severity);
    }

    public function testPointersAreMappedToTheirSourceDocument(): void
    {
        $bag = new DiagnosticBag();
        $reporter = new DiagnosticReporter($bag, false, static fn (string $pointer): array => ['pets.yaml', '/local' . $pointer]);

        $reporter->report('feature.unsupported', '/paths', 'Message.', 'Hint.');

        $diagnostic = $bag->all()[0];
        self::assertSame('pets.yaml', $diagnostic->document);
        self::assertSame('/local/paths', $diagnostic->pointer);
        self::assertSame('feature.unsupported', $diagnostic->code);
    }

    public function testConfigurationReporterUsesTheConfigurationDocument(): void
    {
        $bag = new DiagnosticBag();
        DiagnosticReporter::forConfiguration($bag, false)->report('config.unknown', '/foo', 'Message.', 'Hint.');

        self::assertSame('(configuration)', $bag->all()[0]->document);
        self::assertSame('/foo', $bag->all()[0]->pointer);
    }

    private function reportedSeverity(bool $strict, bool $blocking): string
    {
        $bag = new DiagnosticBag();
        DiagnosticReporter::forConfiguration($bag, $strict)->report('code', '/pointer', 'Message.', 'Hint.', $blocking);

        return $bag->all()[0]->severity;
    }
}

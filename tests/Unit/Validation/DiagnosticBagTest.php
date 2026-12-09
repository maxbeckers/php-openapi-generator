<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation;

use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use PHPUnit\Framework\TestCase;

final class DiagnosticBagTest extends TestCase
{
    public function testDeduplicatesAndSortsDiagnosticsByDocumentAndPointer(): void
    {
        $bag = new DiagnosticBag();
        $first = new Diagnostic('failure', Diagnostic::ERROR, '/z', 'Issue.', 'Fix.', 'b.yaml');
        $duplicate = new Diagnostic('failure', Diagnostic::ERROR, '/z', 'Issue.', 'Updated hint.', 'b.yaml');

        $bag->add($first);
        $bag->add(new Diagnostic('warning', Diagnostic::WARNING, '/a', 'Notice.', 'Review.', 'a.yaml'));
        $bag->add($duplicate);

        self::assertSame('/a', $bag->all()[0]->pointer);
        self::assertSame($duplicate, $bag->all()[1]);
        self::assertCount(2, $bag->all());
    }

    public function testReportsWhetherAnyDiagnosticIsAnError(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('notice', Diagnostic::WARNING, '/', 'Notice.', 'Review.'));

        self::assertFalse($bag->hasErrors());

        $bag->add(new Diagnostic('failure', Diagnostic::ERROR, '/', 'Failure.', 'Fix.'));

        self::assertTrue($bag->hasErrors());
    }

    public function testMapsDiagnosticsAndAppliesDeduplicationToMappedResults(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('first', Diagnostic::WARNING, '/one', 'Same.', 'Fix.'));
        $bag->add(new Diagnostic('second', Diagnostic::ERROR, '/two', 'Same.', 'Fix.'));

        $bag->map(static fn (Diagnostic $diagnostic): Diagnostic => new Diagnostic(
            'mapped',
            $diagnostic->severity,
            '/combined',
            $diagnostic->message,
            $diagnostic->hint,
        ));

        self::assertCount(1, $bag->all());
        self::assertSame('mapped', $bag->all()[0]->code);
        self::assertSame('/combined', $bag->all()[0]->pointer);
        self::assertTrue($bag->hasErrors());
    }
}

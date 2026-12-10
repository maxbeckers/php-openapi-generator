<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\ReferenceCycleGuard;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use PHPUnit\Framework\TestCase;

final class ReferenceCycleGuardTest extends TestCase
{
    public function testAllowsNewTarget(): void
    {
        self::expectNotToPerformAssertions();

        ReferenceCycleGuard::assertNoCycle('/spec.yaml#/components/schemas/Next', [
            '/spec.yaml#/components/schemas/Current',
        ]);
    }

    public function testReportsCircularReferenceChain(): void
    {
        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage(
            'Circular external $ref detected: a.yaml#/A -> b.yaml#/B -> a.yaml#/A',
        );

        ReferenceCycleGuard::assertNoCycle('a.yaml#/A', ['a.yaml#/A', 'b.yaml#/B']);
    }

    public function testSkipsCycleCheckForNonExternalReference(): void
    {
        self::expectNotToPerformAssertions();

        ReferenceCycleGuard::assertNoExternalCycle('a.yaml#/A', ['a.yaml#/A'], false);
    }
}

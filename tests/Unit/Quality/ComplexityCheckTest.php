<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Quality;

use MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity\CodeMetric;
use MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity\ComplexityBudget;
use MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity\ComplexityScanner;
use PHPUnit\Framework\TestCase;

final class ComplexityCheckTest extends TestCase
{
    private const SOURCE = <<<'PHP'
        <?php
        final class Example
        {
            public function short(int $a, int $b): int
            {
                return $a + $b;
            }

            abstract protected function declared(string $value): void;

            private function interpolated(string $name): string
            {
                $text = "Hello {$name}";

                return $text;
            }
        }
        PHP;

    public function testScannerMeasuresFileMethodLengthAndParameters(): void
    {
        $metrics = $this->metricsByKey((new ComplexityScanner())->scanSource('Example.php', self::SOURCE));

        self::assertSame(17, $metrics['file-lines Example.php']);
        self::assertSame(4, $metrics['method-lines Example.php::short']);
        self::assertSame(2, $metrics['method-parameters Example.php::short']);
        self::assertSame(6, $metrics['method-lines Example.php::interpolated']);
        self::assertArrayNotHasKey('method-lines Example.php::declared', $metrics);
    }

    public function testBudgetReportsNewOffenderAboveHardLimit(): void
    {
        $budget = new ComplexityBudget([]);

        self::assertSame(
            ['method-lines A.php::run: 61 (allowed 60)'],
            $budget->violations([new CodeMetric('A.php::run', CodeMetric::METHOD_LINES, 61)]),
        );
    }

    public function testBudgetAllowsConstructorsMoreParametersThanMethods(): void
    {
        $budget = new ComplexityBudget([]);

        self::assertSame([], $budget->violations([new CodeMetric('A.php::__construct', CodeMetric::METHOD_PARAMETERS, 10)]));
        self::assertCount(1, $budget->violations([new CodeMetric('A.php::run', CodeMetric::METHOD_PARAMETERS, 6)]));
    }

    public function testAllowListedOffenderMayShrinkButNotGrow(): void
    {
        $budget = new ComplexityBudget(['file-lines A.php' => 800]);

        self::assertSame([], $budget->violations([new CodeMetric('A.php', CodeMetric::FILE_LINES, 700)]));
        self::assertSame(
            ['file-lines A.php: 801 (allowed 800)'],
            $budget->violations([new CodeMetric('A.php', CodeMetric::FILE_LINES, 801)]),
        );
    }

    public function testStaleAllowListEntriesAreReported(): void
    {
        $budget = new ComplexityBudget(['file-lines A.php' => 800, 'file-lines B.php' => 900]);

        self::assertSame(
            ['file-lines A.php: 800 -> 700', 'file-lines B.php: 900 -> remove'],
            $budget->staleAllowListEntries([
                new CodeMetric('A.php', CodeMetric::FILE_LINES, 700),
                new CodeMetric('B.php', CodeMetric::FILE_LINES, 100),
            ]),
        );
    }

    /**
     * @param list<CodeMetric> $metrics
     *
     * @return array<string, int>
     */
    private function metricsByKey(array $metrics): array
    {
        $byKey = [];
        foreach ($metrics as $metric) {
            $byKey[$metric->key()] = $metric->value;
        }

        return $byKey;
    }
}

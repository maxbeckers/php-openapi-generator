<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity;

/**
 * Compares metrics against hard limits; known offenders are allow-listed with their current value and may only shrink.
 */
final readonly class ComplexityBudget
{
    private const MAX_FILE_LINES = 500;
    private const MAX_METHOD_LINES = 60;
    private const MAX_METHOD_PARAMETERS = 5;
    private const MAX_CONSTRUCTOR_PARAMETERS = 10;

    /**
     * @param array<string, int> $allowList metric key => tolerated value
     */
    public function __construct(private array $allowList)
    {
    }

    /**
     * @param list<CodeMetric> $metrics
     *
     * @return list<string>
     */
    public function violations(array $metrics): array
    {
        $violations = [];
        foreach ($this->offenders($metrics) as $metric) {
            $tolerated = $this->allowList[$metric->key()] ?? $this->limitFor($metric);
            if ($metric->value > $tolerated) {
                $violations[] = sprintf('%s: %d (allowed %d)', $metric->key(), $metric->value, $tolerated);
            }
        }

        return $violations;
    }

    /**
     * @param list<CodeMetric> $metrics
     *
     * @return array<string, int> metric key => value of every metric above its hard limit
     */
    public function allowListFor(array $metrics): array
    {
        $allowList = [];
        foreach ($this->offenders($metrics) as $metric) {
            $allowList[$metric->key()] = $metric->value;
        }
        ksort($allowList);

        return $allowList;
    }

    /**
     * @param list<CodeMetric> $metrics
     *
     * @return list<string> allow-list entries that are no longer needed or can be tightened
     */
    public function staleAllowListEntries(array $metrics): array
    {
        $current = $this->allowListFor($metrics);
        $stale = [];
        foreach ($this->allowList as $key => $tolerated) {
            if (($current[$key] ?? 0) < $tolerated) {
                $stale[] = sprintf('%s: %d -> %s', $key, $tolerated, isset($current[$key]) ? (string) $current[$key] : 'remove');
            }
        }

        return $stale;
    }

    /**
     * @param list<CodeMetric> $metrics
     *
     * @return list<CodeMetric>
     */
    private function offenders(array $metrics): array
    {
        return array_values(array_filter(
            $metrics,
            fn (CodeMetric $metric): bool => $metric->value > $this->limitFor($metric),
        ));
    }

    private function limitFor(CodeMetric $metric): int
    {
        return match ($metric->kind) {
            CodeMetric::FILE_LINES => self::MAX_FILE_LINES,
            CodeMetric::METHOD_LINES => self::MAX_METHOD_LINES,
            CodeMetric::METHOD_PARAMETERS => str_ends_with($metric->subject, '::__construct')
                ? self::MAX_CONSTRUCTOR_PARAMETERS
                : self::MAX_METHOD_PARAMETERS,
        };
    }
}

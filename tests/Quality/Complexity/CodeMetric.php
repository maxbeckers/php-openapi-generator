<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity;

final readonly class CodeMetric
{
    public const FILE_LINES = 'file-lines';
    public const METHOD_LINES = 'method-lines';
    public const METHOD_PARAMETERS = 'method-parameters';

    public function __construct(
        public string $subject,
        public string $kind,
        public int $value,
    ) {
    }

    public function key(): string
    {
        return $this->kind . ' ' . $this->subject;
    }
}

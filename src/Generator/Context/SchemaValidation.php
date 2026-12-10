<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class SchemaValidation
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, array<string, mixed>> $schemas
     */
    public function __construct(
        public array $schema,
        public array $schemas,
        public bool $hasAdvancedRules,
    ) {
    }
}

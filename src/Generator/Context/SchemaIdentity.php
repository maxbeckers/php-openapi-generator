<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\ImportManager;
use MaxBeckers\OpenApiGenerator\Generator\SchemaKind;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

readonly class SchemaIdentity
{
    public function __construct(
        public string $schemaName,
        public string $className,
        public string $namespace,
        public SchemaKind $kind,
        public Schema $schema,
        public ImportManager $imports,
    ) {
    }
}

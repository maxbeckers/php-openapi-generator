<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

/**
 * Represents a single resolved property ready for code generation.
 */
final class PropertyContext
{
    public function __construct(
        public readonly PropertyIdentity $identity,
        public readonly PropertyType $type,
        public readonly PropertyConstraints $constraints,
        public readonly PropertyDefaults $defaults,
        public readonly PropertyDocumentation $documentation,
        public readonly PropertyPluginData $plugin,
    ) {
    }
}

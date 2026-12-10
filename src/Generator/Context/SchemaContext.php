<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * All information about a single schema needed by templates and plugins.
 */
final readonly class SchemaContext
{
    public function __construct(
        public SchemaIdentity $identity,
        public SchemaStructure $structure,
        public SchemaValidation $validation,
    ) {
    }

    public function additionalPropertiesName(): string
    {
        $names = array_map(
            static fn (PropertyContext $property): string => $property->identity->phpName,
            $this->structure->constructorProperties,
        );
        $name = OpenApi::ADDITIONAL_PROPERTIES;
        for ($suffix = 2; in_array($name, $names, true); ++$suffix) {
            $name = OpenApi::ADDITIONAL_PROPERTIES . $suffix;
        }

        return $name;
    }
}

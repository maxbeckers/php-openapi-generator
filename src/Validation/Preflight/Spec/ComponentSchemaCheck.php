<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

/**
 * Checks enum case names and unsupported schema features of every component schema.
 */
final class ComponentSchemaCheck implements SpecCheck
{
    public function check(SpecValidationContext $context): void
    {
        foreach ($context->spec->components->schemas as $name => $schema) {
            $pointer = Diagnostic::append('/components/schemas', (string) $name);
            $this->checkNames((string) $name, $schema, $pointer, $context);
            $rawSchema = $context->componentSchemas[$name] ?? null;
            if (is_array($rawSchema)) {
                $context->checkFeatures($rawSchema, $pointer, true);
            }
        }
    }

    private function checkNames(string $name, Schema $schema, string $pointer, SpecValidationContext $context): void
    {
        $this->checkEnumCases($schema, $pointer, $context->naming, $context->reporter);
        foreach ($schema->properties as $wire => $property) {
            $wire = (string) $wire;
            $propertyPointer = Diagnostic::append($pointer . '/properties', $wire);
            $inlineName = $context->naming->inlineSchemaName($name, $wire);
            if ($property->ref === null && ($property->type === OpenApi::TYPE_OBJECT || $property->properties !== [])) {
                $this->checkNames($inlineName, $property, $propertyPointer, $context);
            } elseif ($property->items !== null && $property->items->ref === null && ($property->items->type === OpenApi::TYPE_OBJECT || $property->items->properties !== [])) {
                $this->checkNames($inlineName, $property->items, $propertyPointer . '/items', $context);
            }
        }
    }

    private function checkEnumCases(Schema $schema, string $pointer, NamingStrategy $naming, DiagnosticReporter $reporter): void
    {
        if ($schema->type === OpenApi::TYPE_OBJECT && $schema->enum !== null
            && $schema->enum !== [] && array_filter($schema->enum, static fn (mixed $value): bool => $value !== []) === []
        ) {
            return;
        }
        $cases = [];
        $enumValues = array_filter($schema->enum ?? [], static fn (mixed $value): bool => $value !== null);
        if ($schema->enum !== null && $enumValues === []) {
            $reporter->report('representation.enum', $pointer . '/enum', 'Generated enums require at least one non-null integer, string, or boolean value.', 'Add a string, integer, or boolean enum value.', true);
        }
        $backingType = $enumValues !== [] ? gettype(reset($enumValues)) : null;
        foreach ($schema->enum ?? [] as $index => $value) {
            if ($value === null) {
                continue;
            }
            $valuePointer = $pointer . '/enum/' . $index;
            if (!is_int($value) && !is_string($value) && !is_bool($value)) {
                $reporter->report('representation.enum', $valuePointer, 'Generated enums require integer, string, or boolean values.', 'Use a homogeneous integer, string, or boolean enum.', true);
                continue;
            }
            if (is_bool($value) && ($schema->type !== null || $schema->types !== []) && !$schema->hasType('boolean')) {
                $reporter->report('representation.enum', $valuePointer, 'Boolean enum values require a boolean schema type.', 'Declare the schema type as boolean.', true);
                continue;
            }
            if (gettype($value) !== $backingType) {
                $reporter->report('representation.enum', $valuePointer, 'Generated enums require one value type.', 'Use a homogeneous integer, string, or boolean enum.', true);
            }
            $case = is_bool($value) ? ($value ? 'TrueValue' : 'FalseValue') : $naming->enumCaseName((string) $value);
            if (isset($cases[$case])) {
                $reporter->report('name.enum-collision', $valuePointer, 'Enum values normalize to the same case "' . $case . '".', 'Use values with distinct PHP case names.', true);
            }
            $cases[$case] = true;
        }
    }
}

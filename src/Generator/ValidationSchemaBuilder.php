<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaValidation;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class ValidationSchemaBuilder
{
    public function build(Schema $schema, Components $components, bool $omitRootType = false): SchemaValidation
    {
        $references = [];
        $validationSchema = $this->serializeSchema($schema, $components, $references);
        if ($omitRootType) {
            unset($validationSchema['type']);
        }

        $registry = $this->buildRegistry($schema, $components);

        return new SchemaValidation(
            schema: $validationSchema,
            schemas: $registry,
            hasAdvancedRules: $this->containsAdvancedRules([$validationSchema, ...array_values($registry)]),
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildRegistry(Schema $schema, Components $components): array
    {
        $pending = [];
        $this->serializeSchema($schema, $components, $pending);
        $registry = [];

        while ($pending !== []) {
            $name = array_key_first($pending);
            unset($pending[$name]);
            if (isset($registry[$name]) || !isset($components->schemas[$name])) {
                continue;
            }

            $schemaReferences = [];
            $registry[$name] = $this->serializeSchema($components->schemas[$name], $components, $schemaReferences);
            foreach ($schemaReferences as $reference => $_) {
                if (!isset($registry[$reference])) {
                    $pending[$reference] = true;
                }
            }
        }

        return $registry;
    }

    /**
     * @param array<string, bool> $references
     *
     * @return array<string, mixed>
     */
    private function serializeSchema(Schema $schema, Components $components, array &$references): array
    {
        $definition = [];
        if ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if (isset($components->schemas[$name])) {
                if ($schema->nullable && $schema->type === null && $schema->types === []
                    && $schema->anyOf === [] && $schema->oneOf === []
                ) {
                    $definition['anyOf'] = [['$ref' => $name], ['type' => 'null']];
                } else {
                    $definition['$ref'] = $name;
                }
                $references[$name] = true;
            }
        }
        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        if ($schema->nullable && !isset($definition['anyOf']) && !in_array('null', $types, true)) {
            $types[] = 'null';
        }
        if ($types !== []) {
            $definition['type'] = count($types) === 1 ? $types[0] : array_values(array_unique($types));
        }
        if ($schema->enum !== null) {
            $definition['enum'] = $schema->enum;
        }
        if ($schema->patterns !== []) {
            $definition['patterns'] = $schema->patterns;
        }
        if ($schema->hasConst) {
            $definition['const'] = $schema->const;
        }
        if ($schema->properties !== []) {
            $definition['properties'] = [];
            foreach ($schema->properties as $name => $property) {
                $definition['properties'][$name] = $this->serializeSchema($property, $components, $references);
            }
        }
        if ($schema->required !== []) {
            $definition['required'] = $schema->required;
        }
        if ($schema->additionalProperties instanceof Schema) {
            $definition['additionalProperties'] = $this->serializeSchema($schema->additionalProperties, $components, $references);
        } elseif ($schema->additionalProperties !== null) {
            $definition['additionalProperties'] = $schema->additionalProperties;
        }
        if ($schema->items !== null) {
            $definition['items'] = $this->serializeSchema($schema->items, $components, $references);
        }
        foreach ([
            'minLength' => $schema->minLength,
            'maxLength' => $schema->maxLength,
            'pattern' => $schema->pattern,
            'format' => $schema->format,
            'minimum' => $schema->minimum,
            'maximum' => $schema->maximum,
            'multipleOf' => $schema->multipleOf,
            'minItems' => $schema->minItems,
            'maxItems' => $schema->maxItems,
            'minProperties' => $schema->minProperties,
            'maxProperties' => $schema->maxProperties,
        ] as $keyword => $value) {
            if ($value !== null) {
                $definition[$keyword] = $value;
            }
        }
        foreach ([
            'exclusiveMinimum' => $schema->exclusiveMinimum,
            'exclusiveMaximum' => $schema->exclusiveMaximum,
            'uniqueItems' => $schema->uniqueItems,
            'readOnly' => $schema->readOnly,
            'writeOnly' => $schema->writeOnly,
        ] as $keyword => $value) {
            if ($value) {
                $definition[$keyword] = true;
            }
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            if ($schema->$keyword !== []) {
                $definition[$keyword] = [];
                foreach ($schema->$keyword as $member) {
                    $definition[$keyword][] = $this->serializeSchema($member, $components, $references);
                }
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $member = $schema->$keyword ?? null;
            if ($member instanceof Schema) {
                $definition[$keyword] = $this->serializeSchema($member, $components, $references);
            }
        }

        return $definition;
    }

    /**
     * @param array<mixed> $definitions
     */
    private function containsAdvancedRules(array $definitions): bool
    {
        foreach ($definitions as $key => $value) {
            if (in_array($key, ['not', 'if', 'then', 'else', 'oneOf', 'anyOf'], true)) {
                return true;
            }
            if (is_array($value) && $this->containsAdvancedRules($value)) {
                return true;
            }
        }

        return false;
    }
}

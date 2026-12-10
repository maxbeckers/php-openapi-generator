<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaValidation;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class ValidationSchemaBuilder
{
    public function build(Schema $schema, Components $components, bool $omitRootType = false): SchemaValidation
    {
        $references = [];
        $validationSchema = $this->serializeSchema($schema, $components, $references);
        if ($omitRootType) {
            unset($validationSchema[OpenApi::TYPE]);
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
                    $definition[OpenApi::ANY_OF] = [[OpenApi::REF => $name], [OpenApi::TYPE => 'null']];
                } else {
                    $definition[OpenApi::REF] = $name;
                }
                $references[$name] = true;
            }
        }
        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        if ($schema->nullable && !isset($definition[OpenApi::ANY_OF]) && !in_array('null', $types, true)) {
            $types[] = 'null';
        }
        if ($types !== []) {
            $definition[OpenApi::TYPE] = count($types) === 1 ? $types[0] : array_values(array_unique($types));
        }
        if ($schema->enum !== null) {
            $definition[OpenApi::ENUM] = $schema->enum;
        }
        if ($schema->patterns !== []) {
            $definition['patterns'] = $schema->patterns;
        }
        if ($schema->hasConst) {
            $definition[OpenApi::CONST] = $schema->const;
        }
        if ($schema->properties !== []) {
            $definition[OpenApi::PROPERTIES] = [];
            foreach ($schema->properties as $name => $property) {
                $definition[OpenApi::PROPERTIES][$name] = $this->serializeSchema($property, $components, $references);
            }
        }
        if ($schema->required !== []) {
            $definition[OpenApi::REQUIRED] = $schema->required;
        }
        if ($schema->additionalProperties instanceof Schema) {
            $definition[OpenApi::ADDITIONAL_PROPERTIES] = $this->serializeSchema($schema->additionalProperties, $components, $references);
        } elseif ($schema->additionalProperties !== null) {
            $definition[OpenApi::ADDITIONAL_PROPERTIES] = $schema->additionalProperties;
        }
        if ($schema->items !== null) {
            $definition[OpenApi::ITEMS] = $this->serializeSchema($schema->items, $components, $references);
        }
        foreach ([
            OpenApi::MIN_LENGTH => $schema->minLength,
            OpenApi::MAX_LENGTH => $schema->maxLength,
            OpenApi::PATTERN => $schema->pattern,
            OpenApi::FORMAT => $schema->format,
            OpenApi::MINIMUM => $schema->minimum,
            OpenApi::MAXIMUM => $schema->maximum,
            OpenApi::MULTIPLE_OF => $schema->multipleOf,
            OpenApi::MIN_ITEMS => $schema->minItems,
            OpenApi::MAX_ITEMS => $schema->maxItems,
            OpenApi::MIN_PROPERTIES => $schema->minProperties,
            OpenApi::MAX_PROPERTIES => $schema->maxProperties,
        ] as $keyword => $value) {
            if ($value !== null) {
                $definition[$keyword] = $value;
            }
        }
        foreach ([
            OpenApi::EXCLUSIVE_MINIMUM => $schema->exclusiveMinimum,
            OpenApi::EXCLUSIVE_MAXIMUM => $schema->exclusiveMaximum,
            OpenApi::UNIQUE_ITEMS => $schema->uniqueItems,
            OpenApi::READ_ONLY => $schema->readOnly,
            OpenApi::WRITE_ONLY => $schema->writeOnly,
        ] as $keyword => $value) {
            if ($value) {
                $definition[$keyword] = true;
            }
        }
        foreach ([OpenApi::ALL_OF, OpenApi::ONE_OF, OpenApi::ANY_OF] as $keyword) {
            if ($schema->$keyword !== []) {
                $definition[$keyword] = [];
                foreach ($schema->$keyword as $member) {
                    $definition[$keyword][] = $this->serializeSchema($member, $components, $references);
                }
            }
        }
        foreach ([OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE] as $keyword) {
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
            if (in_array($key, [OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE, OpenApi::ONE_OF, OpenApi::ANY_OF], true)) {
                return true;
            }
            if (is_array($value) && $this->containsAdvancedRules($value)) {
                return true;
            }
        }

        return false;
    }
}

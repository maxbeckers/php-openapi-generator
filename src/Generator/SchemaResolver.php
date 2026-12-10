<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

/**
 * Classifies each component schema into a SchemaKind and builds the ordered
 * list of schemas to generate, handling:
 *
 * - Inline object hoisting (anonymous object properties become named schemas)
 * - allOf / oneOf / anyOf classification
 * - Circular reference detection via DFS colouring
 */
class SchemaResolver
{
    private const UNVISITED = 0;
    private const IN_PROGRESS = 1;
    private const DONE = 2;

    /** @var array<string, int> DFS visit state per schema name */
    private array $state = [];

    /** @var array<string, SchemaKind> final classification per schema name */
    private array $kinds = [];

    /** @var array<string, Schema> resolved schema registry (includes hoisted inlines) */
    private array $schemas = [];

    /**
     * @var array<string, string[]> per schema, property names that form circular refs
     *                               (the property type should default to null / [])
     */
    private array $circularProperties = [];

    /** @var array<string, string> Hoisted component key => preferred schema name */
    private array $inlineNames = [];

    public function __construct(private readonly NamingStrategy $naming)
    {
    }

    /**
     * Analyse all component schemas and return a flat, ordered map of
     * schema-name → SchemaKind ready for generation.
     *
     * Side-effects:
     * - Mutates $components->schemas to add hoisted inline schemas.
     * - Populates $this->kinds, $this->circularProperties.
     *
     * @return array<string, SchemaKind>
     */
    public function resolve(Components $components): array
    {
        // Seed the registry from components
        $this->schemas = $components->schemas;
        $this->state = [];
        $this->kinds = [];
        $this->circularProperties = [];
        $this->inlineNames = [];

        // Hoist inline object properties in all component schemas
        $schemaNames = array_keys($this->schemas);
        sort($schemaNames, SORT_STRING);
        foreach ($schemaNames as $name) {
            $this->hoistInlineObjects($name, $this->schemas[$name]);
        }

        // Propagate hoisted schemas back into components
        $components->schemas = $this->schemas;

        // DFS classify each schema
        foreach (array_keys($this->schemas) as $name) {
            $this->visit($name);
        }

        $generatedNames = [];
        $overrides = [];
        foreach ($this->kinds as $schemaName => $kind) {
            if ($kind === SchemaKind::Alias) {
                continue;
            }
            $sourceName = $this->inlineNames[$schemaName] ?? $schemaName;
            $generatedNames[$schemaName] = match ($kind) {
                SchemaKind::Enum => $this->naming->enumName($sourceName),
                SchemaKind::Interface => $this->naming->interfaceName($sourceName),
                default => $this->naming->className($sourceName),
            };
            if (array_key_exists('x-php-class-name', $this->schemas[$schemaName]->extensions)) {
                $overrides[$schemaName] = $this->naming->validateOverride($this->schemas[$schemaName]->extensions['x-php-class-name'], true);
                $generatedNames[$schemaName] = $overrides[$schemaName];
            }
        }
        $alternatives = [];
        foreach ($this->inlineNames as $schemaName => $sourceName) {
            if (isset($generatedNames[$schemaName]) && !isset($overrides[$schemaName])) {
                $alternatives[$schemaName] = [
                    $this->naming->className($sourceName . 'Inline'),
                    ...$this->naming->readableAlternatives($schemaName, $generatedNames[$schemaName], true),
                ];
            }
        }
        $this->naming->setResolvedSchemaNames($this->naming->makeUniqueNames($generatedNames, true, $alternatives, $overrides));

        return $this->kinds;
    }

    /** Return the classification of a single schema name (must call resolve() first). */
    public function getKind(string $schemaName): SchemaKind
    {
        return $this->kinds[$schemaName] ?? SchemaKind::Alias;
    }

    /**
     * Return the property names that are circular for a given schema name.
     *
     * @return string[]
     */
    public function getCircularProperties(string $schemaName): array
    {
        return $this->circularProperties[$schemaName] ?? [];
    }

    // -------------------------------------------------------------------------
    // DFS classification
    // -------------------------------------------------------------------------

    private function visit(string $name): void
    {
        if (($this->state[$name] ?? self::UNVISITED) === self::DONE) {
            return;
        }

        if (($this->state[$name] ?? self::UNVISITED) === self::IN_PROGRESS) {
            // Cycle detected — do not recurse further; classification will be
            // finalised when the frame unwinds.
            return;
        }

        $this->state[$name] = self::IN_PROGRESS;

        $schema = $this->schemas[$name] ?? null;
        if ($schema === null) {
            $this->kinds[$name] = SchemaKind::Alias;
            $this->state[$name] = self::DONE;

            return;
        }

        $kind = $this->classify($name, $schema);
        $this->kinds[$name] = $kind;
        $this->state[$name] = self::DONE;
    }

    private function classify(string $name, Schema $schema): SchemaKind
    {
        // Pure $ref at top level → alias
        if ($schema->ref !== null && $schema->type === null) {
            return SchemaKind::Alias;
        }

        // Enum
        if (!empty($schema->enum) && $this->hasScalarEnumValues($schema->enum)) {
            return SchemaKind::Enum;
        }

        // Discriminator-only base schema (without oneOf/anyOf/type) still needs a concrete
        // model class so generated fromArray() calls (e.g. array items) resolve correctly.
        if ($schema->discriminator !== null) {
            $this->visitDiscriminatorMappings($schema);
        }

        if ((!empty($schema->oneOf) || !empty($schema->anyOf)) && $schema->discriminator !== null) {
            $this->visitCompositionMembers($name, $schema->oneOf);
            $this->visitCompositionMembers($name, $schema->anyOf);

            return SchemaKind::Object;
        }

        if ($this->isScalarComposition($schema)) {
            return SchemaKind::Alias;
        }

        // Undiscriminated oneOf / anyOf components are generated as object models.
        if (!empty($schema->oneOf) || !empty($schema->anyOf)) {
            $all = array_merge($schema->oneOf, $schema->anyOf);
            $this->visitCompositionMembers($name, $all);

            return SchemaKind::Object;
        }

        // allOf: single $ref + extra properties → extend the referenced class
        // allOf: multiple → flat merge (still generates as Object)
        if (!empty($schema->allOf)) {
            $this->visitCompositionMembers($name, $schema->allOf);

            return SchemaKind::Object;
        }

        // Explicit object type
        if ($schema->type === OpenApi::TYPE_OBJECT || !empty($schema->properties)) {
            $this->detectCircularProperties($name, $schema);

            return SchemaKind::Object;
        }

        // If a discriminator exists (and schema is not a oneOf/anyOf interface), generate an object
        // even when the schema body itself has no explicit type/properties.
        if ($schema->discriminator !== null) {
            return SchemaKind::Object;
        }

        // Array type with object items — items have been hoisted already; classify as Alias/scalar wrapper
        if ($schema->type === OpenApi::TYPE_ARRAY) {
            if ($schema->items !== null) {
                $this->visitSchemaRef($schema->items);
            }

            return SchemaKind::Alias;
        }

        // Scalar / unknown — treat as Alias (no file generated)
        return SchemaKind::Alias;
    }

    /** @param array<mixed> $values */
    private function hasScalarEnumValues(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && !is_int($value) && !is_string($value) && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, true> $visited */
    private function isScalarComposition(Schema $schema, array $visited = []): bool
    {
        $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        if ($members === [] || $schema->allOf !== [] || $schema->properties !== []) {
            return false;
        }

        foreach ($members as $member) {
            if ($member->ref !== null) {
                if (!SchemaReference::isComponentSchema($member->ref)) {
                    return false;
                }
                $name = SchemaReference::componentName($member->ref);
                if (isset($visited[$name]) || !isset($this->schemas[$name])) {
                    return false;
                }
                $visited[$name] = true;
                if (!$this->isScalarComposition($this->schemas[$name], $visited)
                    && !$this->isScalarSchema($this->schemas[$name])
                ) {
                    return false;
                }

                continue;
            }

            if (!$this->isScalarSchema($member)
                && !$this->isScalarComposition($member, $visited)
            ) {
                return false;
            }
        }

        return true;
    }

    private function isScalarSchema(Schema $schema): bool
    {
        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);

        return count($types) === 1
            && in_array($types[0], ['string', 'integer', 'number', 'boolean'], true)
            && $schema->properties === []
            && $schema->allOf === []
            && $schema->oneOf === []
            && $schema->anyOf === [];
    }

    /**
     * Visit referenced schemas reachable from composition lists.
     *
     * @param Schema[] $members
     */
    private function visitCompositionMembers(string $parentName, array $members): void
    {
        foreach ($members as $sub) {
            $this->visitSchemaRef($sub);
        }
    }

    private function visitSchemaRef(Schema $schema): void
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            if ($refName !== '' && isset($this->schemas[$refName])) {
                $this->visit($refName);
            }
        }
    }

    private function visitDiscriminatorMappings(Schema $schema): void
    {
        if ($schema->discriminator === null) {
            return;
        }

        foreach ($schema->discriminator->mapping as $target) {
            $name = SchemaReference::lastSegment($target);
            if ($name !== '' && isset($this->schemas[$name])) {
                $this->visit($name);
            }
        }
    }

    /**
     * Detect circular property references within an object schema.
     * A circular direct $ref means the property should default to null.
     * A circular array $ref means the property should default to [].
     */
    private function detectCircularProperties(string $name, Schema $schema): void
    {
        foreach ($schema->properties as $propName => $propSchema) {
            $targetName = null;

            if ($propSchema->ref !== null) {
                $targetName = SchemaReference::lastSegment($propSchema->ref);
            } elseif ($propSchema->type === OpenApi::TYPE_ARRAY && $propSchema->items?->ref !== null) {
                $targetName = SchemaReference::lastSegment($propSchema->items->ref);
            }

            if ($targetName !== null && ($this->state[$targetName] ?? self::UNVISITED) === self::IN_PROGRESS) {
                // Circular!
                $this->circularProperties[$name][] = $propName;
            } elseif ($targetName !== null && isset($this->schemas[$targetName])) {
                $this->visit($targetName);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Inline object hoisting
    // -------------------------------------------------------------------------

    /**
     * Walk a schema's properties and hoist any inline object schemas into the
     * top-level component registry.
     */
    private function hoistInlineObjects(string $schemaName, Schema $schema): void
    {
        $propertyNames = array_keys($schema->properties);
        sort($propertyNames, SORT_STRING);
        foreach ($propertyNames as $propName) {
            $propSchema = $schema->properties[$propName];
            if ($propSchema->ref !== null) {
                continue;
            }

            if ($propSchema->type === OpenApi::TYPE_OBJECT || !empty($propSchema->properties)) {
                // Hoist to a named schema
                $candidateName = $this->naming->inlineSchemaName($schemaName, (string) $propName);
                $hoistedName = $this->allocateHoistedName($candidateName, $schemaName . '/' . $propName);
                $this->inlineNames[$hoistedName] = $candidateName;

                $this->schemas[$hoistedName] = $propSchema;
                // Recurse to hoist nested inlines
                $this->hoistInlineObjects($hoistedName, $propSchema);

                // Replace the inline schema with a $ref
                $refSchema = new Schema();
                $refSchema->ref = SchemaReference::COMPONENT_SCHEMA_PREFIX . $hoistedName;
                $refSchema->extensions = $propSchema->extensions;
                $schema->properties[$propName] = $refSchema;
            } elseif ($propSchema->type === OpenApi::TYPE_ARRAY
                && $propSchema->items !== null
                && $propSchema->items->ref === null
                && ($propSchema->items->type === OpenApi::TYPE_OBJECT || !empty($propSchema->items->properties))
            ) {
                // Inline object inside array items → hoist
                $candidateName = $this->naming->inlineSchemaName($schemaName, (string) $propName);
                $hoistedName = $this->allocateHoistedName($candidateName, $schemaName . '/' . $propName . '/items');
                $this->inlineNames[$hoistedName] = $candidateName;

                $this->schemas[$hoistedName] = $propSchema->items;
                $this->hoistInlineObjects($hoistedName, $propSchema->items);

                $refSchema = new Schema();
                $refSchema->ref = SchemaReference::COMPONENT_SCHEMA_PREFIX . $hoistedName;
                $propSchema->items = $refSchema;
            }
        }
    }

    private function allocateHoistedName(string $candidate, string $source): string
    {
        if (!isset($this->schemas[$candidate])) {
            return $candidate;
        }

        return $this->naming->makeUniqueNames(
            [$source => $candidate],
            true,
            [$source => [$candidate . 'Inline', ...$this->naming->readableAlternatives($source, $candidate, true)]],
            [],
            array_keys($this->schemas),
        )[$source];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

}

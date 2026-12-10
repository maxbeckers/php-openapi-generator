<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class NullableObjectIntersectionCompatibility
{
    /**
     * @param array<string, mixed> $document
     */
    public function normalize(array &$document): void
    {
        $schemas = $document[OpenApi::COMPONENTS][OpenApi::SCHEMAS] ?? [];
        if (!is_array($schemas)) {
            return;
        }
        foreach ($document[OpenApi::COMPONENTS][OpenApi::SCHEMAS] as &$schema) {
            if (is_array($schema)) {
                $this->visit($schema, $schemas);
            }
        }
        unset($schema);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $components
     */
    private function visit(array &$schema, array $components): void
    {
        if (isset($schema[OpenApi::PROPERTIES]) && is_array($schema[OpenApi::PROPERTIES])) {
            foreach ($schema[OpenApi::PROPERTIES] as &$property) {
                if (!is_array($property)) {
                    continue;
                }
                if ($this->matches($property, $components)) {
                    $reference = $property[OpenApi::ALL_OF][0];
                    unset($property[OpenApi::TYPE], $property[OpenApi::ALL_OF]);
                    $property[OpenApi::ANY_OF] = [$reference, [OpenApi::TYPE => 'null']];
                }
                $this->visit($property, $components);
            }
            unset($property);
        }
        foreach ([OpenApi::ALL_OF, OpenApi::ANY_OF, OpenApi::ONE_OF] as $keyword) {
            if (!isset($schema[$keyword]) || !is_array($schema[$keyword])) {
                continue;
            }
            foreach ($schema[$keyword] as &$member) {
                if (is_array($member)) {
                    $this->visit($member, $components);
                }
            }
            unset($member);
        }
        foreach ([OpenApi::ITEMS, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $this->visit($schema[$keyword], $components);
            }
        }
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $components
     */
    private function matches(array $property, array $components): bool
    {
        if (($property[OpenApi::TYPE] ?? null) !== ['null'] || !isset($property[OpenApi::ALL_OF])
            || !is_array($property[OpenApi::ALL_OF]) || count($property[OpenApi::ALL_OF]) !== 1
            || !isset($property[OpenApi::ALL_OF][0]) || !is_array($property[OpenApi::ALL_OF][0])
            || array_keys($property[OpenApi::ALL_OF][0]) !== [OpenApi::REF]
        ) {
            return false;
        }
        foreach (array_keys($property) as $key) {
            if (!in_array($key, [OpenApi::TYPE, OpenApi::ALL_OF, ...Schema::REFERENCE_ANNOTATIONS], true)
                && !str_starts_with((string) $key, 'x-')
            ) {
                return false;
            }
        }
        $ref = $property[OpenApi::ALL_OF][0][OpenApi::REF];
        if (!is_string($ref) || !SchemaReference::isComponentSchema($ref)) {
            return false;
        }
        $token = substr($ref, strlen(SchemaReference::COMPONENT_SCHEMA_PREFIX));
        if (str_contains($token, '/') || preg_match('/~(?![01])/', $token) === 1) {
            return false;
        }
        $target = $components[SchemaReference::componentName($ref)] ?? null;

        return is_array($target) && ($target[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
            && !isset($target[OpenApi::REF]) && !isset($target[OpenApi::ONE_OF]) && !isset($target[OpenApi::ANY_OF])
            && !array_key_exists(OpenApi::ENUM, $target) && !array_key_exists(OpenApi::CONST, $target);
    }
}

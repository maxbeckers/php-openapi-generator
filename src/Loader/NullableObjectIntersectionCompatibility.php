<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class NullableObjectIntersectionCompatibility
{
    /**
     * @param array<string, mixed> $document
     */
    public function normalize(array &$document): void
    {
        $schemas = $document['components']['schemas'] ?? [];
        if (!is_array($schemas)) {
            return;
        }
        foreach ($document['components']['schemas'] as &$schema) {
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
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as &$property) {
                if (!is_array($property)) {
                    continue;
                }
                if ($this->matches($property, $components)) {
                    $reference = $property['allOf'][0];
                    unset($property['type'], $property['allOf']);
                    $property['anyOf'] = [$reference, ['type' => 'null']];
                }
                $this->visit($property, $components);
            }
            unset($property);
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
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
        foreach (['items', 'additionalProperties', 'not', 'if', 'then', 'else'] as $keyword) {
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
        if (($property['type'] ?? null) !== ['null'] || !isset($property['allOf'])
            || !is_array($property['allOf']) || count($property['allOf']) !== 1
            || !isset($property['allOf'][0]) || !is_array($property['allOf'][0])
            || array_keys($property['allOf'][0]) !== ['$ref']
        ) {
            return false;
        }
        foreach (array_keys($property) as $key) {
            if (!in_array($key, ['type', 'allOf', ...Schema::REFERENCE_ANNOTATIONS], true)
                && !str_starts_with((string) $key, 'x-')
            ) {
                return false;
            }
        }
        $ref = $property['allOf'][0]['$ref'];
        if (!is_string($ref) || !SchemaReference::isComponentSchema($ref)) {
            return false;
        }
        $token = substr($ref, strlen(SchemaReference::COMPONENT_SCHEMA_PREFIX));
        if (str_contains($token, '/') || preg_match('/~(?![01])/', $token) === 1) {
            return false;
        }
        $target = $components[SchemaReference::componentName($ref)] ?? null;

        return is_array($target) && ($target['type'] ?? null) === 'object'
            && !isset($target['$ref']) && !isset($target['oneOf']) && !isset($target['anyOf'])
            && !array_key_exists('enum', $target) && !array_key_exists('const', $target);
    }
}

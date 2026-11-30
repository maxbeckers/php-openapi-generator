<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;

final class NullableObjectIntersectionCompatibility
{
    /**
     * @param array<string, mixed> $document
     * @return list<string> JSON pointers to reinterpreted properties
     */
    public function normalize(array &$document): array
    {
        $schemas = $document['components']['schemas'] ?? [];
        if (!is_array($schemas)) {
            return [];
        }
        $pointers = [];
        foreach ($document['components']['schemas'] as $name => &$schema) {
            if (is_array($schema)) {
                $this->visit($schema, Diagnostic::append('/components/schemas', (string) $name), $schemas, $pointers);
            }
        }
        unset($schema);

        return $pointers;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $components
     * @param list<string> $pointers
     */
    private function visit(array &$schema, string $pointer, array $components, array &$pointers): void
    {
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $name => &$property) {
                if (!is_array($property)) {
                    continue;
                }
                $propertyPointer = Diagnostic::append($pointer . '/properties', (string) $name);
                if ($this->matches($property, $components)) {
                    $reference = $property['allOf'][0];
                    unset($property['type'], $property['allOf']);
                    $property['anyOf'] = [$reference, ['type' => 'null']];
                    $pointers[] = $propertyPointer;
                }
                $this->visit($property, $propertyPointer, $components, $pointers);
            }
            unset($property);
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (!isset($schema[$keyword]) || !is_array($schema[$keyword])) {
                continue;
            }
            foreach ($schema[$keyword] as $index => &$member) {
                if (is_array($member)) {
                    $this->visit($member, Diagnostic::append($pointer . '/' . $keyword, (string) $index), $components, $pointers);
                }
            }
            unset($member);
        }
        foreach (['items', 'additionalProperties', 'not', 'if', 'then', 'else'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $this->visit($schema[$keyword], $pointer . '/' . $keyword, $components, $pointers);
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
        $prefix = '#/components/schemas/';
        if (!is_string($ref) || !str_starts_with($ref, $prefix)) {
            return false;
        }
        $token = substr($ref, strlen($prefix));
        if (str_contains($token, '/') || preg_match('/~(?![01])/', $token) === 1) {
            return false;
        }
        $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
        $target = $components[$name] ?? null;

        return is_array($target) && ($target['type'] ?? null) === 'object'
            && !isset($target['$ref']) && !isset($target['oneOf']) && !isset($target['anyOf'])
            && !array_key_exists('enum', $target) && !array_key_exists('const', $target);
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

final class FormUrlEncodedRules
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsFormUrlEncodedSchema(array $schema, array $raw): bool
    {
        $schema = RawNode::resolveLocalSchema($schema, $raw);
        if (
            (($schema['type'] ?? null) !== 'object' && !isset($schema['properties']))
            || !is_array($schema['properties'] ?? [])
            || is_array($schema['additionalProperties'] ?? null)
            || isset($schema['allOf'])
            || isset($schema['oneOf'])
            || isset($schema['anyOf'])
        ) {
            return false;
        }

        foreach ($schema['properties'] ?? [] as $property) {
            if (!is_array($property)) {
                return false;
            }
            $property = RawNode::resolveLocalSchema($property, $raw);
            if (isset($property['allOf']) || isset($property['oneOf']) || isset($property['anyOf'])) {
                return false;
            }
            if (($property['type'] ?? null) === 'array') {
                $item = $property['items'] ?? null;
                if (!is_array($item) || !$this->isFormScalarSchema(RawNode::resolveLocalSchema($item, $raw), false)) {
                    return false;
                }
            } elseif (!$this->isFormScalarSchema($property, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isFormScalarSchema(array $schema, bool $nullable): bool
    {
        if (isset($schema['allOf']) || isset($schema['oneOf']) || isset($schema['anyOf'])
            || ($schema['format'] ?? null) === 'binary'
        ) {
            return false;
        }

        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $types = array_values(array_unique(array_diff($type, ['null'])));
            if (($nullable && count($types) > 1) || (!$nullable && (count($types) !== 1 || in_array('null', $type, true)))) {
                return false;
            }
            $type = $types[0] ?? null;
        }
        if (!in_array($type, ['string', 'integer', 'number', 'boolean'], true)
            && !($type === null && is_array($schema['enum'] ?? null))
        ) {
            return false;
        }

        foreach ($schema['enum'] ?? [] as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }
}

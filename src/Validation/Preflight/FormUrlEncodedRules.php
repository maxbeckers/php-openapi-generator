<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class FormUrlEncodedRules
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $encoding
     */
    public function supportsFormUrlEncodedSchema(array $schema, array $raw, array $encoding = []): bool
    {
        $schema = RawNode::resolveLocalSchema($schema, $raw);
        if (
            (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT && !isset($schema[OpenApi::PROPERTIES]))
            || !is_array($schema[OpenApi::PROPERTIES] ?? [])
            || is_array($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null)
            || isset($schema[OpenApi::ALL_OF])
            || isset($schema[OpenApi::ONE_OF])
            || isset($schema[OpenApi::ANY_OF])
        ) {
            return false;
        }

        foreach ($schema[OpenApi::PROPERTIES] ?? [] as $name => $property) {
            if (!is_array($property)) {
                return false;
            }
            $property = RawNode::resolveLocalSchema($property, $raw);
            if (($encoding[$name][OpenApi::STYLE] ?? null) === 'deepObject') {
                if (!$this->isDeepObjectSchema($property, $raw)) {
                    return false;
                }
            } elseif (($property[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY) {
                $item = $property[OpenApi::ITEMS] ?? null;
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
     * @param array<string, mixed> $raw
     */
    private function isDeepObjectSchema(array $schema, array $raw): bool
    {
        $schema = RawNode::resolveLocalSchema($schema, $raw);
        if (isset($schema[OpenApi::ANY_OF])) {
            if (!is_array($schema[OpenApi::ANY_OF]) || $schema[OpenApi::ANY_OF] === []) {
                return false;
            }
            foreach ($schema[OpenApi::ANY_OF] as $branch) {
                if (!is_array($branch) || !$this->isDeepObjectSchema($branch, $raw)) {
                    return false;
                }
            }

            return true;
        }
        if (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY) {
            $items = $schema[OpenApi::ITEMS] ?? null;

            return is_array($items)
                && $this->isDeepObjectSchema($items, $raw);
        }
        if (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || isset($schema[OpenApi::PROPERTIES])) {
            $properties = $schema[OpenApi::PROPERTIES] ?? [];
            $additionalProperties = $schema[OpenApi::ADDITIONAL_PROPERTIES] ?? false;
            if (!is_array($properties) || $additionalProperties === true
                || (!is_bool($additionalProperties)
                    && (!is_array($additionalProperties)
                        || !$this->isDeepObjectSchema($additionalProperties, $raw)))
            ) {
                return false;
            }
            foreach ($properties as $property) {
                if (!is_array($property) || !$this->isDeepObjectSchema($property, $raw)) {
                    return false;
                }
            }

            return true;
        }

        return $this->isFormScalarSchema($schema, true);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isFormScalarSchema(array $schema, bool $nullable): bool
    {
        if (isset($schema[OpenApi::ALL_OF]) || isset($schema[OpenApi::ONE_OF]) || isset($schema[OpenApi::ANY_OF])
            || ($schema[OpenApi::FORMAT] ?? null) === 'binary'
        ) {
            return false;
        }

        $type = $schema[OpenApi::TYPE] ?? null;
        if (is_array($type)) {
            $types = array_values(array_unique(array_diff($type, ['null'])));
            if (($nullable && count($types) > 1) || (!$nullable && (count($types) !== 1 || in_array('null', $type, true)))) {
                return false;
            }
            $type = $types[0] ?? null;
        }
        if (!in_array($type, ['string', 'integer', 'number', 'boolean'], true)
            && !($type === null && is_array($schema[OpenApi::ENUM] ?? null))
        ) {
            return false;
        }

        foreach ($schema[OpenApi::ENUM] ?? [] as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }
}

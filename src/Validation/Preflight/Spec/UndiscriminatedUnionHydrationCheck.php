<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Loader\RequiredPropertyUnion;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;

/**
 * Undiscriminated component unions use inheritance for referenced branches
 * or wrappers for shared, inline-object, and scalar branches.
 */
final class UndiscriminatedUnionHydrationCheck implements SpecCheck
{
    private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    public function check(SpecValidationContext $context): void
    {
        $schemas = $context->componentSchemas;
        foreach ($schemas as $rootName => $schema) {
            $keyword = $this->unionKeyword($schema, $context);
            if ($keyword === null) {
                continue;
            }
            $unionPointer = Diagnostic::append(Diagnostic::append('/components/schemas', (string) $rootName), $keyword);
            foreach ($schema[$keyword] as $index => $branch) {
                $this->checkBranch($branch, $schema, $schemas, Diagnostic::append($unionPointer, (string) $index), $context);
            }
        }
    }

    private function unionKeyword(mixed $schema, SpecValidationContext $context): ?string
    {
        if (!is_array($schema)
            || isset($schema['discriminator'])
            || (($schema['type'] ?? null) !== 'object' && empty($schema['properties']))
        ) {
            return null;
        }
        $config = $context->config;
        if ($config->validationStrategy === ValidationStrategy::NativeMethod
            && $config->propertyPresenceMode === PropertyPresenceMode::Sentinel
            && RequiredPropertyUnion::matches($schema)
        ) {
            return null;
        }

        return !empty($schema['oneOf']) ? 'oneOf' : (!empty($schema['anyOf']) ? 'anyOf' : null);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $schemas
     */
    private function checkBranch(mixed $branch, array $schema, array $schemas, string $pointer, SpecValidationContext $context): void
    {
        if (is_array($branch) && $this->isSupportedInlineBranch($branch, $schema, $schemas)) {
            return;
        }
        if (!is_array($branch) || !isset($branch['$ref']) || !is_string($branch['$ref'])) {
            $context->reporter->report(
                'feature.composition-branch',
                $pointer,
                'Undiscriminated top-level unions require inline objects, supported scalar branches, or references to standalone generated object models.',
                'Extract object branches into components/schemas; composed and non-scalar branches are not supported.',
                true,
            );

            return;
        }
        $parts = explode('/', $branch['$ref']);
        $branchName = str_replace(['~1', '~0'], ['/', '~'], (string) end($parts));
        $branchSchema = $schemas[$branchName] ?? null;
        if (!is_array($branchSchema) || !$this->isObjectSchema($branchSchema) || !empty($branchSchema['allOf'])) {
            $context->reporter->report(
                'feature.composition-branch',
                $pointer,
                'Undiscriminated top-level composition branches must be standalone generated object models.',
                'Use a component object schema without another inheritance parent.',
                true,
            );
        }
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $schemas
     */
    private function isSupportedInlineBranch(array $branch, array $schema, array $schemas): bool
    {
        if (array_key_exists('$ref', $branch) || !empty($schema['allOf'])) {
            return false;
        }
        if ($this->isInlineComposedObjectBranch($branch, $schemas)) {
            return true;
        }

        return empty($branch['allOf'])
            && ($this->isObjectSchema($branch)
                || $this->isRequiredPropertiesBranch($branch)
                || (empty($schema['properties']) && empty($schema['required']) && $this->isScalarBranch($branch)));
    }

    /** @param array<string, mixed> $branch */
    private function isRequiredPropertiesBranch(array $branch): bool
    {
        return !array_key_exists('type', $branch)
            && !array_key_exists('properties', $branch)
            && is_array($branch['required'] ?? null)
            && $branch['required'] !== []
            && empty($branch['oneOf'])
            && empty($branch['anyOf']);
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $schemas
     */
    private function isInlineComposedObjectBranch(array $branch, array $schemas): bool
    {
        if (isset($branch['$ref'])
            || !is_array($branch['allOf'] ?? null)
            || $branch['allOf'] === []
            || !empty($branch['oneOf'])
            || !empty($branch['anyOf'])
        ) {
            return false;
        }
        foreach ($branch['allOf'] as $member) {
            if (!is_array($member) || $this->isComposed($member) || !$this->isSupportedComposedMember($member, $schemas)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $member
     * @param array<string, mixed> $schemas
     */
    private function isSupportedComposedMember(array $member, array $schemas): bool
    {
        if (!isset($member['$ref'])) {
            return $this->isObjectSchema($member);
        }
        $ref = $member['$ref'];
        if (!is_string($ref) || !SchemaReference::isComponentSchema($ref)) {
            return false;
        }
        $referencedSchema = $schemas[SchemaReference::componentName($ref)] ?? null;

        return is_array($referencedSchema) && $this->isObjectSchema($referencedSchema) && !$this->isComposed($referencedSchema);
    }

    /** @param array<string, mixed> $schema */
    private function isScalarBranch(array $schema): bool
    {
        return in_array($schema['type'] ?? null, self::SCALAR_TYPES, true)
            && empty($schema['properties'])
            && !$this->isComposed($schema)
            && !isset($schema['$ref']);
    }

    /** @param array<string, mixed> $schema */
    private function isObjectSchema(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'object' || !empty($schema['properties']);
    }

    /** @param array<string, mixed> $schema */
    private function isComposed(array $schema): bool
    {
        return !empty($schema['allOf']) || !empty($schema['oneOf']) || !empty($schema['anyOf']);
    }
}

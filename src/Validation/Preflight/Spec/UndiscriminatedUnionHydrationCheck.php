<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Loader\RequiredPropertyUnion;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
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
            || isset($schema[OpenApi::DISCRIMINATOR])
            || (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT && empty($schema[OpenApi::PROPERTIES]))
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

        return !empty($schema[OpenApi::ONE_OF]) ? OpenApi::ONE_OF : (!empty($schema[OpenApi::ANY_OF]) ? OpenApi::ANY_OF : null);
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
        if (!is_array($branch) || !isset($branch[OpenApi::REF]) || !is_string($branch[OpenApi::REF])) {
            $context->reporter->report(
                'feature.composition-branch',
                $pointer,
                'Undiscriminated top-level unions require inline objects, supported scalar branches, or references to standalone generated object models.',
                'Extract object branches into components/schemas; composed and non-scalar branches are not supported.',
                true,
            );

            return;
        }
        $parts = explode('/', $branch[OpenApi::REF]);
        $branchName = str_replace(['~1', '~0'], ['/', '~'], (string) end($parts));
        $branchSchema = $schemas[$branchName] ?? null;
        if (!is_array($branchSchema) || !$this->isObjectSchema($branchSchema) || !empty($branchSchema[OpenApi::ALL_OF])) {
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
        if (array_key_exists(OpenApi::REF, $branch) || !empty($schema[OpenApi::ALL_OF])) {
            return false;
        }
        if ($this->isInlineComposedObjectBranch($branch, $schemas)) {
            return true;
        }

        return empty($branch[OpenApi::ALL_OF])
            && ($this->isObjectSchema($branch)
                || $this->isRequiredPropertiesBranch($branch)
                || (empty($schema[OpenApi::PROPERTIES]) && empty($schema[OpenApi::REQUIRED]) && $this->isScalarBranch($branch)));
    }

    /** @param array<string, mixed> $branch */
    private function isRequiredPropertiesBranch(array $branch): bool
    {
        return !array_key_exists(OpenApi::TYPE, $branch)
            && !array_key_exists(OpenApi::PROPERTIES, $branch)
            && is_array($branch[OpenApi::REQUIRED] ?? null)
            && $branch[OpenApi::REQUIRED] !== []
            && empty($branch[OpenApi::ONE_OF])
            && empty($branch[OpenApi::ANY_OF]);
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $schemas
     */
    private function isInlineComposedObjectBranch(array $branch, array $schemas): bool
    {
        if (isset($branch[OpenApi::REF])
            || !is_array($branch[OpenApi::ALL_OF] ?? null)
            || $branch[OpenApi::ALL_OF] === []
            || !empty($branch[OpenApi::ONE_OF])
            || !empty($branch[OpenApi::ANY_OF])
        ) {
            return false;
        }
        foreach ($branch[OpenApi::ALL_OF] as $member) {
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
        if (!isset($member[OpenApi::REF])) {
            return $this->isObjectSchema($member);
        }
        $ref = $member[OpenApi::REF];
        if (!is_string($ref) || !SchemaReference::isComponentSchema($ref)) {
            return false;
        }
        $referencedSchema = $schemas[SchemaReference::componentName($ref)] ?? null;

        return is_array($referencedSchema) && $this->isObjectSchema($referencedSchema) && !$this->isComposed($referencedSchema);
    }

    /** @param array<string, mixed> $schema */
    private function isScalarBranch(array $schema): bool
    {
        return in_array($schema[OpenApi::TYPE] ?? null, self::SCALAR_TYPES, true)
            && empty($schema[OpenApi::PROPERTIES])
            && !$this->isComposed($schema)
            && !isset($schema[OpenApi::REF]);
    }

    /** @param array<string, mixed> $schema */
    private function isObjectSchema(array $schema): bool
    {
        return ($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || !empty($schema[OpenApi::PROPERTIES]);
    }

    /** @param array<string, mixed> $schema */
    private function isComposed(array $schema): bool
    {
        return !empty($schema[OpenApi::ALL_OF]) || !empty($schema[OpenApi::ONE_OF]) || !empty($schema[OpenApi::ANY_OF]);
    }
}

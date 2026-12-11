<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class UnionAnalyzer
{
    public function __construct(
        private GeneratorConfig $config,
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
        private DiscriminatorResolver $discriminatorResolver,
    ) {
    }

    /**
     * @param array<string, true> $responseUnionRoots
     *
     * @return array<string, true>
     */
    public function resolveWrapperRoots(Components $components, array $responseUnionRoots = []): array
    {
        $wrappers = $this->getUndiscriminatedWrapperRoots($components);
        $wrappers += $this->getSharedDiscriminatorWrapperRoots($components, $wrappers);
        foreach ($responseUnionRoots as $schemaName => $_) {
            $schema = $components->schemas[$schemaName] ?? null;
            if ($schema !== null && $this->isObjectReferenceUnion($schema, $components)) {
                $wrappers[$schemaName] = true;
            }
        }

        return $this->addConflictingObjectUnionWrappers($components, $wrappers);
    }

    public function isObjectReferenceUnion(Schema $schema, Components $components): bool
    {
        if ($schema->discriminator !== null || $schema->allOf !== [] || $schema->properties !== []
            || !in_array($schema->type, [null, OpenApi::TYPE_OBJECT], true)
        ) {
            return false;
        }
        $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        if ($members === []) {
            return false;
        }
        $hasObjectBranch = false;
        foreach ($members as $member) {
            if ($member->ref === null) {
                if ($member->type === OpenApi::TYPE_OBJECT || $member->properties !== []) {
                    $hasObjectBranch = true;
                    continue;
                }

                if ($member->type === OpenApi::TYPE_ARRAY && $this->isScalarArrayUnion($schema, $components)) {
                    $hasObjectBranch = true;
                    continue;
                }

                if ($this->isScalarUnionBranch($member, $components)) {
                    continue;
                }
                if ($this->isNullUnionBranch($member) && $this->hasNullableObjectUnion($schema)) {
                    continue;
                }

                return false;
            }
            if (!SchemaReference::isComponentSchema($member->ref)) {
                return false;
            }
            $name = SchemaReference::componentName($member->ref);
            $branch = $components->schemas[$name] ?? null;
            if ($branch === null) {
                return false;
            }
            $isObject = ($branch->type === OpenApi::TYPE_OBJECT || $branch->properties !== [])
                && $branch->allOf === [];
            $isArrayAlias = $this->resolver->getKind($name) === SchemaKind::Alias
                && $branch->type === OpenApi::TYPE_ARRAY
                && $branch->items !== null
                && ($branch->items->type === OpenApi::TYPE_OBJECT
                    || $branch->items->properties !== []
                    || ($branch->items->ref !== null
                        && $this->resolver->getKind(SchemaReference::lastSegment($branch->items->ref)) === SchemaKind::Object));
            if ($isObject || $isArrayAlias) {
                $hasObjectBranch = true;
                continue;
            }
            if (!in_array($this->resolver->getKind($name), [SchemaKind::Alias, SchemaKind::Enum], true)
                || !$this->isScalarUnionBranch($branch, $components)
            ) {
                return false;
            }
        }

        return $hasObjectBranch;
    }

    public function unionArrayItemType(Schema $branch, ImportManager $imports): ?string
    {
        $item = $branch->type === OpenApi::TYPE_ARRAY ? $branch->items : null;
        if ($item?->ref === null) {
            return null;
        }

        $itemName = SchemaReference::lastSegment($item->ref);
        if (!in_array($this->resolver->getKind($itemName), [SchemaKind::Object, SchemaKind::Interface], true)) {
            return null;
        }

        return $imports->add($this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($itemName));
    }

    public function isRequiredOnlyUnionBranch(Schema $schema): bool
    {
        return $schema->ref === null
            && $schema->type === null
            && $schema->types === []
            && $schema->properties === []
            && $schema->required !== []
            && $schema->allOf === []
            && $schema->oneOf === []
            && $schema->anyOf === [];
    }

    public function isScalarArrayUnion(Schema $schema, Components $components): bool
    {
        if ($schema->type !== null || $schema->types !== []
            || $schema->properties !== [] || $schema->required !== []
        ) {
            return false;
        }

        $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        $hasArray = false;
        $hasScalar = false;
        foreach ($members as $member) {
            if ($member->ref === null && $member->type === OpenApi::TYPE_ARRAY && $member->items !== null) {
                $hasArray = true;
            } elseif ($this->isScalarUnionBranch($member, $components)) {
                $hasScalar = true;
            } else {
                return false;
            }
        }

        return $hasArray && $hasScalar;
    }

    public function hasScalarUnionBranch(Schema $schema, Components $components): bool
    {
        if ($schema->properties !== [] || $schema->required !== []) {
            return false;
        }

        $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;

        foreach ($members as $member) {
            if ($this->isScalarUnionBranch($member, $components)
                || ($this->isNullUnionBranch($member) && $this->hasNullableObjectUnion($schema))
            ) {
                return true;
            }
        }

        return false;
    }

    public function isNullUnionBranch(Schema $schema): bool
    {
        return $schema->ref === null && $schema->type === 'null'
            && ($schema->enum === null || in_array(null, $schema->enum, true))
            && (!$schema->hasConst || $schema->const === null)
            && $schema->properties === [] && $schema->allOf === []
            && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null;
    }

    public function hasNullableObjectUnion(Schema $schema): bool
    {
        if ($schema->type !== null || $schema->types !== [] || $schema->properties !== []
            || $schema->required !== [] || $schema->allOf !== [] || $schema->oneOf !== []
            || $schema->discriminator !== null || $schema->not !== null || $schema->if !== null
            || $schema->enum !== null || $schema->hasConst || count($schema->anyOf) !== 2
        ) {
            return false;
        }

        $objects = array_filter($schema->anyOf, static fn (Schema $branch): bool => $branch->ref === null
            && $branch->type === OpenApi::TYPE_OBJECT && $branch->allOf === []
            && $branch->oneOf === [] && $branch->anyOf === []);
        $nulls = array_filter($schema->anyOf, fn (Schema $branch): bool => $this->isNullUnionBranch($branch));

        return count($objects) === 1 && count($nulls) === 1;
    }

    /** @param array<string, true> $visited */
    public function isScalarUnionBranch(Schema $schema, Components $components, array $visited = []): bool
    {
        if ($schema->ref !== null) {
            if (!SchemaReference::isComponentSchema($schema->ref)) {
                return false;
            }
            $name = SchemaReference::componentName($schema->ref);
            if (isset($visited[$name]) || !in_array($this->resolver->getKind($name), [SchemaKind::Alias, SchemaKind::Enum], true)) {
                return false;
            }
            $target = $components->schemas[$name] ?? null;
            if ($target === null) {
                return false;
            }
            $visited[$name] = true;

            return $this->isScalarUnionBranch($target, $components, $visited);
        }

        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        if ($types === [] && $schema->properties === [] && $schema->oneOf === [] && $schema->anyOf === []) {
            return false;
        }
        if ($types === [] && $schema->properties === [] && $schema->allOf === []) {
            $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
            if ($members !== []) {
                foreach ($members as $member) {
                    if (!$this->isScalarUnionBranch($member, $components, $visited)) {
                        return false;
                    }
                }

                return true;
            }
        }

        return count($types) === 1
            && in_array($types[0], ['string', 'integer', 'number', 'boolean'], true)
            && $schema->properties === []
            && $schema->allOf === []
            && $schema->oneOf === []
            && $schema->anyOf === [];
    }

    public function isSupportedInlineComposedObjectUnionBranch(Schema $schema, Components $components): bool
    {
        if ($schema->ref !== null
            || $schema->allOf === []
            || $schema->oneOf !== []
            || $schema->anyOf !== []
        ) {
            return false;
        }

        foreach ($schema->allOf as $member) {
            if ($member->ref !== null) {
                $branchName = str_replace(['~1', '~0'], ['/', '~'], SchemaReference::lastSegment($member->ref));
                $branch = $components->schemas[$branchName] ?? null;
                if ($branch === null
                    || ($branch->type !== OpenApi::TYPE_OBJECT && $branch->properties === [])
                    || $branch->allOf !== []
                    || $branch->oneOf !== []
                    || $branch->anyOf !== []
                ) {
                    return false;
                }

                continue;
            }

            if (($member->type !== OpenApi::TYPE_OBJECT && $member->properties === [])
                || $member->allOf !== []
                || $member->oneOf !== []
                || $member->anyOf !== []
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $wrappers
     *
     * @return array<string, true>
     */
    private function addConflictingObjectUnionWrappers(Components $components, array $wrappers): array
    {
        $inherited = [];
        $discriminatorChildren = [];
        foreach ($components->schemas as $name => $schema) {
            foreach ($schema->allOf as $member) {
                if ($member->ref !== null) {
                    $inherited[SchemaReference::lastSegment($member->ref)] = true;
                }
            }
            if ($schema->discriminator !== null && !isset($wrappers[$name])) {
                foreach ($this->discriminatorResolver->getDiscriminatorChildSchemaNames($schema) as $child) {
                    $discriminatorChildren[$child] = true;
                }
            }
        }

        do {
            $changed = false;
            foreach ($components->schemas as $name => $schema) {
                if (isset($wrappers[$name]) || isset($inherited[$name])
                    || $this->resolver->getKind($name) !== SchemaKind::Object
                    || $schema->discriminator !== null || $schema->properties !== []
                    || $schema->required !== [] || $schema->allOf !== []
                    || !in_array($schema->type, [null, OpenApi::TYPE_OBJECT], true)
                    || array_diff($schema->types, [OpenApi::TYPE_OBJECT]) !== []
                ) {
                    continue;
                }
                $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
                $hasConflict = false;
                foreach ($members as $member) {
                    if ($member->ref === null) {
                        continue 2;
                    }
                    $branchName = SchemaReference::lastSegment($member->ref);
                    $branch = $components->schemas[$branchName] ?? null;
                    if ($branch === null || $this->resolver->getKind($branchName) !== SchemaKind::Object
                        || (isset($wrappers[$branchName]) && $this->hasScalarUnionBranch($branch, $components))
                    ) {
                        continue 2;
                    }
                    $hasConflict = $hasConflict || isset($wrappers[$branchName])
                        || isset($discriminatorChildren[$branchName])
                        || $this->discriminatorResolver->resolveParentRefName($branch) !== null;
                }
                if ($hasConflict) {
                    $wrappers[$name] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        return $wrappers;
    }

    /**
     * @param array<string, true> $existingWrappers
     *
     * @return array<string, true>
     */
    private function getSharedDiscriminatorWrapperRoots(Components $components, array $existingWrappers): array
    {
        $owners = [];
        $wrappers = [];
        $inherited = [];
        foreach ($components->schemas as $schema) {
            foreach ([...$schema->allOf, ...$schema->oneOf, ...$schema->anyOf] as $member) {
                if ($member->ref !== null) {
                    $inherited[SchemaReference::lastSegment($member->ref)] = true;
                }
            }
        }
        foreach ($components->schemas as $name => $schema) {
            if (isset($existingWrappers[$name]) || $this->resolver->getKind($name) !== SchemaKind::Object
                || ($schema->oneOf === [] && $schema->anyOf === [])
            ) {
                continue;
            }
            $children = $this->discriminatorResolver->getDiscriminatorChildSchemaNames($schema);
            $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
            $canWrap = $schema->discriminator !== null
                && $schema->properties === [] && $schema->allOf === [] && $children !== []
                && !isset($inherited[$name]);
            foreach ($members as $member) {
                if ($member->ref === null
                    || $this->resolver->getKind(SchemaReference::lastSegment($member->ref)) !== SchemaKind::Object
                ) {
                    $canWrap = false;
                    break;
                }
            }
            $conflict = false;
            foreach ($children as $child) {
                $branch = $components->schemas[$child] ?? null;
                if ((isset($owners[$child]) && $owners[$child] !== $name)
                    || ($branch !== null && $this->discriminatorResolver->resolveParentRefName($branch) !== null)
                ) {
                    $conflict = true;
                }
            }
            if ($canWrap && $conflict) {
                $wrappers[$name] = true;
                continue;
            }
            foreach ($children as $child) {
                $owners[$child] ??= $name;
            }
        }

        return $wrappers;
    }

    /**
     * Shared branches and inline object branches cannot be represented through
     * PHP inheritance. Use wrapper models for those undiscriminated unions.
     *
     * @return array<string, true>
     */
    private function getUndiscriminatedWrapperRoots(Components $components): array
    {
        $owners = [];
        $wrapperRoots = [];
        foreach ($components->schemas as $rootName => $schema) {
            $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
            $hasNullableObjectType = in_array(OpenApi::TYPE_OBJECT, $types, true)
                && in_array('null', $types, true)
                && array_diff($types, ['null', OpenApi::TYPE_OBJECT]) === [];
            if ($schema->discriminator !== null
                || $schema->allOf !== []
                || ($schema->type !== OpenApi::TYPE_OBJECT && $schema->properties === []
                    && $types !== [] && !$hasNullableObjectType)
                || (
                    $this->config->validationStrategy === ValidationStrategy::NativeMethod
                    && $this->config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                    && $schema->requiredPropertyUnion
                )
            ) {
                continue;
            }
            $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
            if ($members === []) {
                continue;
            }
            $hasRawValueBranch = false;
            $allBranchesSupported = true;
            foreach ($members as $member) {
                if ($member->ref === null) {
                    if (($member->type === OpenApi::TYPE_OBJECT || $member->properties !== [])
                        && $member->allOf === []
                    ) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    if ($this->isSupportedInlineComposedObjectUnionBranch($member, $components)) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    if ($this->isRequiredOnlyUnionBranch($member)) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    if ($this->isScalarUnionBranch($member, $components)
                        && $schema->properties === []
                        && $schema->required === []
                    ) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    if ($this->isNullUnionBranch($member) && $this->hasNullableObjectUnion($schema)) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    if ($member->type === OpenApi::TYPE_ARRAY && $this->isScalarArrayUnion($schema, $components)) {
                        $hasRawValueBranch = true;
                        continue;
                    }
                    $allBranchesSupported = false;
                    continue;
                }
                $branchName = str_replace(['~1', '~0'], ['/', '~'], SchemaReference::lastSegment($member->ref));
                $branch = $components->schemas[$branchName] ?? null;
                if ($branch === null) {
                    $allBranchesSupported = false;
                    continue;
                }
                if (in_array($this->resolver->getKind($branchName), [SchemaKind::Alias, SchemaKind::Enum], true)
                    && $this->isScalarUnionBranch($member, $components)
                    && $schema->properties === []
                    && $schema->required === []
                ) {
                    $hasRawValueBranch = true;
                    continue;
                }
                if ($this->resolver->getKind($branchName) === SchemaKind::Alias
                    && $branch->type === OpenApi::TYPE_ARRAY
                ) {
                    $hasRawValueBranch = true;
                    continue;
                }
                if ($branch->type !== OpenApi::TYPE_OBJECT && $branch->properties === []
                    && $branch->oneOf === [] && $branch->anyOf === []
                ) {
                    $allBranchesSupported = false;

                    continue;
                }
                $owners[$branchName][$rootName] = true;
            }
            if (($hasRawValueBranch || $hasNullableObjectType) && $allBranchesSupported) {
                $wrapperRoots[$rootName] = true;
            }
        }

        foreach ($owners as $roots) {
            if (count($roots) < 2) {
                continue;
            }
            foreach ($roots as $rootName => $_) {
                $wrapperRoots[$rootName] = true;
            }
        }

        return $wrapperRoots;
    }

    private function generatedSchemaName(string $schemaName): string
    {
        return $this->naming->generatedSchemaName($schemaName, $this->resolver->getKind($schemaName));
    }
}

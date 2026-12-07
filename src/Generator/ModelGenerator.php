<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\Context\GenerationContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Main generator: builds GenerationContext objects for each schema and
 * delegates rendering to the TemplateEngine.
 */
class ModelGenerator implements GeneratorInterface
{
    /** @var PropertyExtensionPluginInterface[] */
    private array $propertyPlugins = [];

    /** @var SchemaExtensionPluginInterface[] */
    private array $schemaPlugins = [];

    /** @var array<string, array<array-key, string>> */
    private array $propertyNames = [];

    public function __construct(
        private readonly GeneratorConfig $config,
        private readonly NamingStrategy $naming,
        private readonly SchemaResolver $resolver,
        private readonly TemplateEngine $templateEngine,
    ) {
    }

    public function addPropertyPlugin(PropertyExtensionPluginInterface $plugin): void
    {
        $this->propertyPlugins[] = $plugin;
    }

    public function addSchemaPlugin(SchemaExtensionPluginInterface $plugin): void
    {
        $this->schemaPlugins[] = $plugin;
    }

    // -------------------------------------------------------------------------
    // GeneratorInterface
    // -------------------------------------------------------------------------

    public function canGenerate(GenerationContext $context): bool
    {
        return $context->schema->kind !== SchemaKind::Alias;
    }

    /**
     * @return array<string, string>
     */
    public function generate(GenerationContext $context): array
    {
        return match ($context->schema->kind) {
            SchemaKind::Object => $this->renderClass($context),
            SchemaKind::Enum => $this->renderEnum($context),
            SchemaKind::Interface => $this->renderInterface($context),
            SchemaKind::Alias => [],
        };
    }

    /** @return array<string, string> */
    public function generateUnsetValue(): array
    {
        $content = $this->templateEngine->render('model/unset-value.php.twig', [
            'namespace' => $this->naming->modelNamespace(),
        ]);

        return [$this->config->modelOutputDir . DIRECTORY_SEPARATOR . 'UnsetValue.php' => $content];
    }

    public function getOutputPath(GenerationContext $context, string $filename): string
    {
        return $context->config->modelOutputDir . DIRECTORY_SEPARATOR . $filename;
    }

    // -------------------------------------------------------------------------
    // Context building (called by OpenApiService)
    // -------------------------------------------------------------------------

    /**
     * Build all GenerationContext objects for the given components.
     * Must be called after SchemaResolver::resolve().
     *
     * @param array<string, SchemaKind> $kinds
     * @param array<string, true> $responseUnionRoots
     *
     * @return GenerationContext[]
     */
    public function buildContexts(Components $components, array $kinds, array $responseUnionRoots = []): array
    {
        $this->resolvePropertyNames($components);
        $sharedDiscriminatorParents = $this->getSharedDiscriminatorParentNames($components);
        $unionWrapperRoots = $this->getUndiscriminatedUnionWrapperRoots($components);
        $unionWrapperRoots += $this->getSharedDiscriminatorWrapperRoots($components, $unionWrapperRoots);
        foreach ($responseUnionRoots as $schemaName => $_) {
            $schema = $components->schemas[$schemaName] ?? null;
            if ($schema !== null && $this->isObjectReferenceUnion($schema, $components)) {
                $unionWrapperRoots[$schemaName] = true;
            }
        }
        $unionWrapperRoots = $this->addConflictingObjectUnionWrappers($components, $unionWrapperRoots);
        $contexts = [];

        foreach ($kinds as $schemaName => $kind) {
            if ($kind === SchemaKind::Alias) {
                continue;
            }

            $schema = $components->schemas[$schemaName] ?? null;
            if ($schema === null) {
                continue;
            }

            $schemaContext = $this->buildSchemaContext(
                $schemaName,
                $schema,
                $kind,
                $components,
                isset($unionWrapperRoots[$schemaName]),
            );
            $contexts[] = new GenerationContext($this->config, $schemaContext);
        }

        $contextsByName = [];
        foreach ($contexts as $ctx) {
            $contextsByName[$ctx->schema->schemaName] = $ctx->schema;
        }
        foreach ($sharedDiscriminatorParents as $rootName => $parentName) {
            $root = $contextsByName[$rootName] ?? null;
            $parentSchema = $components->schemas[$parentName] ?? null;
            if ($root === null || $parentSchema === null) {
                continue;
            }
            $sharedProperties = $this->buildConstructorProperties(
                schemaName: $parentName,
                schema: $parentSchema,
                imports: $root->imports,
                components: $components,
            );
            $root->properties = $this->mergeUniqueProperties($sharedProperties, $root->properties);
            $root->constructorProperties = $this->mergeUniqueProperties(
                $sharedProperties,
                $root->constructorProperties,
            );
        }

        $interfaceMap = [];
        $baseParentMap = [];
        foreach ($contexts as $ctx) {
            $sc = $ctx->schema;
            $schema = $components->schemas[$sc->schemaName] ?? null;
            if ($schema === null) {
                continue;
            }

            if ($sc->kind === SchemaKind::Interface) {
                $ifFqcn = $sc->namespace . '\\' . $sc->className;
                foreach (array_merge($schema->oneOf, $schema->anyOf) as $sub) {
                    if ($sub->ref !== null) {
                        $implName = SchemaReference::lastSegment($sub->ref);
                        $interfaceMap[$implName][] = $ifFqcn;
                    }
                }
                continue;
            }

            if ($sc->kind === SchemaKind::Object
                && (!empty($schema->oneOf) || !empty($schema->anyOf))
                && !$sc->isUnionWrapper
            ) {
                $baseFqcn = $sc->namespace . '\\' . $sc->className;
                foreach ($this->getDiscriminatorChildSchemaNames($schema) as $childSchemaName) {
                    $baseParentMap[$childSchemaName] ??= [
                        'fqcn' => $baseFqcn,
                        'props' => $sc->constructorProperties,
                        'sharedParent' => isset($sharedDiscriminatorParents[$sc->schemaName])
                            ? $this->naming->modelNamespace() . '\\'
                                . $this->generatedSchemaName($sharedDiscriminatorParents[$sc->schemaName])
                            : null,
                    ];
                }
            }
        }
        foreach ($contexts as $ctx) {
            $sc = $ctx->schema;
            if (isset($interfaceMap[$sc->schemaName])) {
                foreach ($interfaceMap[$sc->schemaName] as $ifFqcn) {
                    if (!in_array($ifFqcn, $sc->implementsInterfaces, true)) {
                        $sc->implementsInterfaces[] = $ifFqcn;
                        $sc->imports->add($ifFqcn);
                    }
                }
            }

            if (isset($baseParentMap[$sc->schemaName])
                && ($sc->parentClass === null
                    || ($baseParentMap[$sc->schemaName]['sharedParent'] !== null
                        && strtolower($sc->parentClass) === strtolower($baseParentMap[$sc->schemaName]['sharedParent'])))
            ) {
                $baseParent = $baseParentMap[$sc->schemaName];
                $sc->parentClass = $baseParent['fqcn'];
                $sc->imports->add($baseParent['fqcn']);
                $sc->parentConstructorProperties = $baseParent['props'];
                $sc->constructorProperties = $this->mergeUniqueProperties($baseParent['props'], $sc->properties);
            }
        }

        $contextsByName = [];
        $contextsByClass = [];
        foreach ($contexts as $ctx) {
            $sc = $ctx->schema;
            $contextsByName[$sc->schemaName] = $sc;
            $contextsByClass[strtolower($sc->namespace . '\\' . $sc->className)] = $sc;
        }
        foreach ($contexts as $ctx) {
            $parentClass = $ctx->schema->parentClass;
            if ($parentClass !== null) {
                $parent = $contextsByClass[strtolower($parentClass)] ?? null;
                if ($parent !== null) {
                    $parent->schema->openScalarObject = false;
                }
            }
        }
        foreach ($contexts as $ctx) {
            $sc = $ctx->schema;
            $members = $sc->schema->oneOf !== [] ? $sc->schema->oneOf : $sc->schema->anyOf;
            foreach ($members as $member) {
                if ($member->ref === null) {
                    $sc->unionAssignable[] = false;
                    continue;
                }
                $child = $contextsByName[SchemaReference::lastSegment($member->ref)] ?? null;
                $expected = strtolower($sc->namespace . '\\' . $sc->className);
                $visited = [];
                $assignable = false;
                while ($child !== null) {
                    $class = strtolower($child->namespace . '\\' . $child->className);
                    if ($class === $expected) {
                        $assignable = true;
                        break;
                    }
                    if (isset($visited[$class]) || $child->isUnionWrapper || $child->parentClass === null) {
                        break;
                    }
                    $visited[$class] = true;
                    $child = $contextsByClass[strtolower($child->parentClass)] ?? null;
                }
                $sc->unionAssignable[] = $assignable;
            }
        }
        foreach ($contexts as $ctx) {
            $sc = $ctx->schema;
            if ($sc->isUnionWrapper || $sc->schema->discriminator === null
                || $sc->schema->discriminator->mapping !== []
            ) {
                continue;
            }
            $cases = [];
            $ambiguous = [];
            foreach ($sc->schema->oneOf ?: $sc->schema->anyOf as $member) {
                if ($member->ref === null) {
                    continue;
                }
                $name = SchemaReference::lastSegment($member->ref);
                $child = $contextsByName[$name] ?? null;
                $branch = $components->schemas[$name] ?? null;
                $property = $branch?->properties[$sc->schema->discriminator->propertyName] ?? null;
                if ($child === null || $branch === null || $property === null
                    || $child->parentClass !== $sc->namespace . '\\' . $sc->className
                ) {
                    continue;
                }
                $values = $property->hasConst ? [$property->const] : ($property->enum ?? []);
                foreach ($values as $value) {
                    if (!is_string($value)) {
                        continue;
                    }
                    if (isset($cases[$value]) || isset($ambiguous[$value])) {
                        unset($cases[$value]);
                        $ambiguous[$value] = true;
                        continue;
                    }
                    $cases[$value] = $sc->imports->add($child->namespace . '\\' . $child->className);
                }
            }
            $sc->discriminatorCases = $cases + $sc->discriminatorCases;
        }

        return $contexts;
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
                foreach ($this->getDiscriminatorChildSchemaNames($schema) as $child) {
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
                    || !in_array($schema->type, [null, 'object'], true)
                    || array_diff($schema->types, ['object']) !== []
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
                        || $this->resolveParentRefName($branch) !== null;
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
            $children = $this->getDiscriminatorChildSchemaNames($schema);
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
                    || ($branch !== null && $this->resolveParentRefName($branch) !== null)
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
     * @return array<string, string>
     */
    private function getSharedDiscriminatorParentNames(Components $components): array
    {
        $parents = [];
        foreach ($components->schemas as $rootName => $schema) {
            if ($schema->discriminator === null || $this->resolveParentRefName($schema) !== null) {
                continue;
            }
            $children = $this->getDiscriminatorChildSchemaNames($schema);
            if (count($children) < 2) {
                continue;
            }

            $sharedParent = null;
            foreach ($children as $childName) {
                $child = $components->schemas[$childName] ?? null;
                $parent = $child === null ? null : $this->resolveParentRefName($child);
                if ($parent === null || ($sharedParent !== null && $sharedParent !== $parent)) {
                    continue 2;
                }
                $sharedParent = $parent;
            }

            if ($sharedParent !== $rootName
                && !in_array($sharedParent, $children, true)
            ) {
                $parents[$rootName] = $sharedParent;
            }
        }

        return $parents;
    }

    private function resolvePropertyNames(Components $components): void
    {
        $this->propertyNames = [];
        $neighbors = [];
        foreach ($components->schemas as $name => $schema) {
            $parent = $this->resolveParentRefName($schema);
            if ($parent !== null) {
                $neighbors[$name][] = $parent;
                $neighbors[$parent][] = $name;
            }
            if ($schema->oneOf !== [] || $schema->anyOf !== []) {
                foreach ($this->getDiscriminatorChildSchemaNames($schema) as $child) {
                    $neighbors[$name][] = $child;
                    $neighbors[$child][] = $name;
                }
            }
        }

        // Inherited properties must keep the same PHP name in every descendant.
        foreach (array_keys($components->schemas) as $name) {
            if (isset($this->propertyNames[$name])) {
                continue;
            }
            $pending = [$name];
            $group = [];
            $wireNames = [];
            $overrides = [];
            while ($pending !== []) {
                $member = array_pop($pending);
                if (isset($group[$member]) || !isset($components->schemas[$member])) {
                    continue;
                }
                $group[$member] = true;
                [$properties] = $this->flattenSchemaProperties($components->schemas[$member], $components, [$member => true]);
                foreach ($properties as $wireName => $property) {
                    $wireNames[(string) $wireName] = true;
                    if (array_key_exists('x-php-name', $property->extensions)) {
                        $override = $this->naming->validateOverride($property->extensions['x-php-name'], false);
                        if (isset($overrides[$wireName]) && $overrides[$wireName] !== $override) {
                            throw new InvalidArgumentException(sprintf('Conflicting x-php-name overrides for inherited property "%s".', $wireName));
                        }
                        $overrides[$wireName] = $override;
                    }
                }
                array_push($pending, ...($neighbors[$member] ?? []));
            }
            $resolved = $this->naming->propertyNames(array_map('strval', array_keys($wireNames)), $overrides);
            foreach (array_keys($group) as $member) {
                $this->propertyNames[$member] = $resolved;
            }
        }
    }

    private function buildSchemaContext(
        string $schemaName,
        Schema $schema,
        SchemaKind $kind,
        Components $components,
        bool $isUnionWrapper = false,
    ): SchemaContext {
        $namespace = $this->naming->modelNamespace();
        $imports = new ImportManager($namespace);

        $className = $this->naming->generatedSchemaName($schemaName, $kind);

        $circularProps = $this->resolver->getCircularProperties($schemaName);

        $properties = [];
        if ($kind === SchemaKind::Object) {
            $properties = $this->resolveProperties($schemaName, $schema, $circularProps, $imports, $components);
        }

        $parentClass = null;
        $parentConstructorProperties = [];
        $constructorProperties = $properties;
        $implementsInterfaces = [];
        $unionTypes = [];
        $unionArrayItemTypes = [];
        $hasRawArrayUnionBranch = false;

        $parentRefName = $this->resolveParentRefName($schema);
        if ($parentRefName !== null) {
            $refName = $parentRefName;
            $parentClass = $namespace . '\\' . $this->generatedSchemaName($refName);
            $imports->add($parentClass);

            $parentSchema = $components->schemas[$refName] ?? null;
            if ($parentSchema !== null) {
                $parentConstructorProperties = $this->buildConstructorProperties(
                    schemaName: $refName,
                    schema: $parentSchema,
                    imports: $imports,
                    components: $components,
                );
                $constructorProperties = $this->mergeUniqueProperties($parentConstructorProperties, $properties);
            }
        }

        if (!empty($schema->oneOf) || !empty($schema->anyOf)) {
            if ($schema->discriminator !== null && !$isUnionWrapper) {
            } else {
                $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
                foreach ($members as $sub) {
                    $branch = $sub->ref !== null
                        ? ($components->schemas[SchemaReference::lastSegment($sub->ref)] ?? null)
                        : $sub;
                    $unionArrayItemTypes[] = $isUnionWrapper && $branch !== null
                        ? $this->unionArrayItemType($branch, $imports)
                        : null;
                    $hasRawArrayUnionBranch = $hasRawArrayUnionBranch
                        || ($isUnionWrapper && $branch?->type === 'array');
                    if ($sub->ref !== null) {
                        $refName = SchemaReference::lastSegment($sub->ref);
                        if ($isUnionWrapper && ($this->resolver->getKind($refName) === SchemaKind::Alias
                            || $this->isScalarUnionBranch($sub, $components))
                        ) {
                            $unionTypes[] = null;
                            continue;
                        }
                        $fqcn = $namespace . '\\' . $this->generatedSchemaName($refName);
                        $unionTypes[] = $imports->add($fqcn);
                    } elseif ($isUnionWrapper) {
                        $unionTypes[] = null;
                    }
                }
            }
        }

        $discriminatorCases = $this->buildDiscriminatorCases($schemaName, $schema, $components, $imports);

        $hasScalarUnionBranch = $isUnionWrapper && $this->hasScalarUnionBranch($schema, $components);
        $validationSchema = $this->buildValidationSchemaData($schema, $components);
        if ($hasScalarUnionBranch) {
            unset($validationSchema['type']);
        }
        $validationSchemas = $this->buildValidationSchemaRegistry($schema, $components);
        $ctx = new SchemaContext(
            schemaName: $schemaName,
            className: $className,
            namespace: $namespace,
            kind: $kind,
            schema: $schema,
            properties: $properties,
            circularProperties: $circularProps,
            parentClass: $parentClass,
            parentConstructorProperties: $parentConstructorProperties,
            constructorProperties: $constructorProperties,
            discriminatorCases: $discriminatorCases,
            implementsInterfaces: $implementsInterfaces,
            unionTypes: $unionTypes,
            unionArrayItemTypes: $unionArrayItemTypes,
            hasRawArrayUnionBranch: $hasRawArrayUnionBranch,
            validationSchema: $validationSchema,
            validationSchemas: $validationSchemas,
            hasAdvancedValidationRules: $this->containsAdvancedValidationRules([$validationSchema, ...array_values($validationSchemas)]),
            imports: $imports,
            isUnionWrapper: $isUnionWrapper,
            hasScalarUnionBranch: $hasScalarUnionBranch,
            closedObjectProperties: $this->closedObjectProperties($schema, $components),
            requestDefaultDiscriminatorValue: $this->requestDefaultDiscriminatorValue($schema, $components),
        );

        foreach ($this->schemaPlugins as $plugin) {
            $plugin->process(new SchemaExtensionContext($ctx, $schema->extensions));
        }

        return $ctx;
    }

    /**
     * Return the property names allowed by every closed object assertion in
     * this schema's allOf/reference graph.
     *
     * @return list<string>|null
     */
    private function closedObjectProperties(Schema $schema, Components $components): ?array
    {
        $closedSets = [];
        $visitedRefs = [];
        $visit = function (Schema $current) use (&$visit, &$closedSets, &$visitedRefs, $components): void {
            if ($current->additionalProperties === false) {
                $closedSets[] = array_map('strval', array_keys($current->properties));
            }
            if ($current->ref !== null) {
                $refName = SchemaReference::lastSegment($current->ref);
                if ($refName !== '' && !isset($visitedRefs[$refName]) && isset($components->schemas[$refName])) {
                    $visitedRefs[$refName] = true;
                    $visit($components->schemas[$refName]);
                }
            }
            foreach ($current->allOf as $member) {
                $visit($member);
            }
        };
        $visit($schema);
        if ($closedSets === []) {
            return null;
        }

        $allowed = array_shift($closedSets);
        foreach ($closedSets as $closedSet) {
            $allowed = array_values(array_intersect($allowed, $closedSet));
        }

        return array_values(array_unique($allowed));
    }

    /**
     * Shared branches and inline object branches cannot be represented through
     * PHP inheritance. Use wrapper models for those undiscriminated unions.
     *
     * @return array<string, true>
     */
    private function getUndiscriminatedUnionWrapperRoots(Components $components): array
    {
        $owners = [];
        $wrapperRoots = [];
        foreach ($components->schemas as $rootName => $schema) {
            $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
            $hasNullableObjectType = in_array('object', $types, true)
                && in_array('null', $types, true)
                && array_diff($types, ['null', 'object']) === [];
            if ($schema->discriminator !== null
                || $schema->allOf !== []
                || ($schema->type !== 'object' && $schema->properties === []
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
                    if (($member->type === 'object' || $member->properties !== [])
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
                    if ($member->type === 'array' && $this->isScalarArrayUnion($schema, $components)) {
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
                    && $branch->type === 'array'
                ) {
                    $hasRawValueBranch = true;
                    continue;
                }
                if ($branch->type !== 'object' && $branch->properties === []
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

    private function isObjectReferenceUnion(Schema $schema, Components $components): bool
    {
        if ($schema->discriminator !== null || $schema->allOf !== [] || $schema->properties !== []
            || !in_array($schema->type, [null, 'object'], true)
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
                if ($member->type === 'object' || $member->properties !== []) {
                    $hasObjectBranch = true;
                    continue;
                }

                if ($member->type === 'array' && $this->isScalarArrayUnion($schema, $components)) {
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
            $isObject = ($branch->type === 'object' || $branch->properties !== [])
                && $branch->allOf === [];
            $isArrayAlias = $this->resolver->getKind($name) === SchemaKind::Alias
                && $branch->type === 'array'
                && $branch->items !== null
                && ($branch->items->type === 'object'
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

    private function unionArrayItemType(Schema $branch, ImportManager $imports): ?string
    {
        $item = $branch->type === 'array' ? $branch->items : null;
        if ($item?->ref === null) {
            return null;
        }

        $itemName = SchemaReference::lastSegment($item->ref);
        if (!in_array($this->resolver->getKind($itemName), [SchemaKind::Object, SchemaKind::Interface], true)) {
            return null;
        }

        return $imports->add($this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($itemName));
    }

    private function isRequiredOnlyUnionBranch(Schema $schema): bool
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

    private function isScalarArrayUnion(Schema $schema, Components $components): bool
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
            if ($member->ref === null && $member->type === 'array' && $member->items !== null) {
                $hasArray = true;
            } elseif ($this->isScalarUnionBranch($member, $components)) {
                $hasScalar = true;
            } else {
                return false;
            }
        }

        return $hasArray && $hasScalar;
    }

    private function hasScalarUnionBranch(Schema $schema, Components $components): bool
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

    private function isNullUnionBranch(Schema $schema): bool
    {
        return $schema->ref === null && $schema->type === 'null'
            && ($schema->enum === null || in_array(null, $schema->enum, true))
            && (!$schema->hasConst || $schema->const === null)
            && $schema->properties === [] && $schema->allOf === []
            && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null;
    }

    private function hasNullableObjectUnion(Schema $schema): bool
    {
        if ($schema->type !== null || $schema->types !== [] || $schema->properties !== []
            || $schema->required !== [] || $schema->allOf !== [] || $schema->oneOf !== []
            || $schema->discriminator !== null || $schema->not !== null || $schema->if !== null
            || $schema->enum !== null || $schema->hasConst || count($schema->anyOf) !== 2
        ) {
            return false;
        }

        $objects = array_filter($schema->anyOf, static fn (Schema $branch): bool => $branch->ref === null
            && $branch->type === 'object' && $branch->allOf === []
            && $branch->oneOf === [] && $branch->anyOf === []);
        $nulls = array_filter($schema->anyOf, fn (Schema $branch): bool => $this->isNullUnionBranch($branch));

        return count($objects) === 1 && count($nulls) === 1;
    }

    /** @param array<string, true> $visited */
    private function isScalarUnionBranch(Schema $schema, Components $components, array $visited = []): bool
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

    private function isSupportedInlineComposedObjectUnionBranch(Schema $schema, Components $components): bool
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
                    || ($branch->type !== 'object' && $branch->properties === [])
                    || $branch->allOf !== []
                    || $branch->oneOf !== []
                    || $branch->anyOf !== []
                ) {
                    return false;
                }

                continue;
            }

            if (($member->type !== 'object' && $member->properties === [])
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
     * @param string[] $circularProps
     *
     * @return PropertyContext[]
     */
    private function resolveProperties(
        string $schemaName,
        Schema $schema,
        array $circularProps,
        ImportManager $imports,
        Components $components,
    ): array {
        $allProperties = [];
        $allRequired = $schema->required;

        $parentRefName = null;
        $parentPropertyNames = [];
        if (!empty($schema->allOf)) {
            $refs = array_filter($schema->allOf, fn ($s) => $s->ref !== null);
            if (count($refs) === 1) {
                $parentRefName = SchemaReference::lastSegment(reset($refs)->ref);
                $parentSchema = $components->schemas[$parentRefName] ?? null;
                if ($parentSchema !== null) {
                    [$parentProperties] = $this->flattenSchemaProperties($parentSchema, $components, [$parentRefName => true]);
                    $parentPropertyNames = array_keys($parentProperties);
                }
            }
        }

        foreach ($schema->allOf as $sub) {
            if ($sub->ref !== null) {
                $refName = SchemaReference::lastSegment($sub->ref);
                $refSchema = $components->schemas[$refName] ?? null;
                if ($refSchema !== null) {
                    [$refProperties, $refRequired] = $this->flattenSchemaProperties($refSchema, $components, [$refName => true]);
                    $allRequired = array_unique(array_merge($allRequired, $refRequired));
                    if ($refName === $parentRefName) {
                        continue;
                    }
                    foreach ($refProperties as $k => $v) {
                        $allProperties[$k] = $v;
                    }
                }
            } else {
                [$subProperties, $subRequired] = $this->flattenSchemaProperties($sub, $components);
                foreach ($subProperties as $k => $v) {
                    if (in_array($k, $parentPropertyNames, true)) {
                        continue;
                    }
                    $allProperties[$k] = $v;
                }
                $allRequired = array_unique(array_merge($allRequired, $subRequired));
            }
        }

        foreach ($schema->properties as $k => $v) {
            $allProperties[$k] = $v;
        }

        if ($this->config->sortPropertiesByRequired) {
            uksort($allProperties, function (string $a, string $b) use ($allRequired): int {
                $aReq = in_array($a, $allRequired, true);
                $bReq = in_array($b, $allRequired, true);
                if ($aReq === $bReq) {
                    return 0;
                }

                return $aReq ? -1 : 1;
            });
        }

        $contexts = [];
        $resolvedPropertyNames = $this->propertyNames[$schemaName];
        foreach ($allProperties as $wireName => $propSchema) {
            $wireName = (string) $wireName;
            $propSchema = $this->resolvePropertyAlias($this->normalizeNullableModelReference($propSchema, $components), $components);
            if ($propSchema->items !== null) {
                $propSchema = clone $propSchema;
                $propSchema->items = $this->resolvePropertyAlias($propSchema->items, $components);
            }
            $phpName = $resolvedPropertyNames[$wireName];
            $required = in_array($wireName, $allRequired, true);
            $isCircular = in_array($wireName, $circularProps, true);
            $isEnum = $propSchema->ref !== null
                && $this->resolver->getKind(SchemaReference::lastSegment($propSchema->ref)) === SchemaKind::Enum;
            $nullable = $propSchema->nullable;
            if ($propSchema->ref !== null) {
                $targetSchema = $components->schemas[SchemaReference::lastSegment($propSchema->ref)] ?? null;
                $nullable = $nullable || ($targetSchema !== null && ($targetSchema->nullable
                    || $this->hasNullableObjectUnion($targetSchema)));
            }

            $phpType = $this->resolvePhpType($propSchema, $imports, $components);
            $enumDefaultType = $isEnum ? $phpType : null;
            $enumDefaultCase = $isEnum && $propSchema->hasDefault
                ? $this->enumCaseForDefault($propSchema, $components)
                : null;
            $objectDefaultType = $this->objectTypeForDefault($propSchema, $components, $phpType);
            if ($nullable) {
                $phpType = $this->makeNullablePhpType($phpType);
            }
            if ($this->config->propertyPresenceMode !== PropertyPresenceMode::Sentinel
                && !$required && !$propSchema->hasDefault && !$nullable
                && !str_contains($phpType, 'null') && $phpType !== 'mixed' && !$isCircular
            ) {
                $phpType = $this->makeNullablePhpType($phpType);
            }
            $unionArrayItemType = null;
            $nonNullTypes = $propSchema->types !== []
                ? array_values(array_filter($propSchema->types, static fn (string $type): bool => $type !== 'null'))
                : [];
            if (count($nonNullTypes) > 1 && in_array('array', $nonNullTypes, true) && $propSchema->items?->ref !== null) {
                $itemSchemaName = SchemaReference::lastSegment($propSchema->items->ref);
                if (in_array($this->resolver->getKind($itemSchemaName), [SchemaKind::Object, SchemaKind::Enum], true)) {
                    $unionArrayItemType = $this->resolvePhpType($propSchema->items, $imports, $components);
                }
            }
            $defaultSchema = $propSchema;
            $visitedDefaultRefs = [];
            while (!$defaultSchema->hasDefault && $defaultSchema->ref !== null) {
                $refName = SchemaReference::lastSegment($defaultSchema->ref);
                if (isset($visitedDefaultRefs[$refName]) || !isset($components->schemas[$refName])) {
                    break;
                }
                $visitedDefaultRefs[$refName] = true;
                $defaultSchema = $components->schemas[$refName];
            }

            $propCtx = new PropertyContext(
                wireName: $wireName,
                phpName: $phpName,
                phpType: $phpType,
                required: $required,
                nullable: $nullable,
                readOnly: $propSchema->readOnly,
                writeOnly: $propSchema->writeOnly,
                default: $propSchema->default,
                hasDefault: $propSchema->hasDefault,
                isCircular: $isCircular,
                description: $propSchema->description,
                extensions: $propSchema->extensions,
                schema: $propSchema,
                isEnum: $isEnum,
                isUnionWrapper: $propSchema->ref !== null
                    && isset($components->schemas[SchemaReference::lastSegment($propSchema->ref)])
                    && $this->isObjectReferenceUnion(
                        $components->schemas[SchemaReference::lastSegment($propSchema->ref)],
                        $components,
                    ),
                isArrayItemEnum: $propSchema->items?->ref !== null
                    && $this->resolver->getKind(SchemaReference::lastSegment($propSchema->items->ref)) === SchemaKind::Enum,
                isArrayItemNullable: $propSchema->items?->nullable === true
                    || ($propSchema->items?->ref !== null
                        && ($components->schemas[SchemaReference::lastSegment($propSchema->items->ref)]->nullable ?? false)),
                isInlineEnum: $propSchema->ref === null && !empty($propSchema->enum),
                itemDiscriminatorCases: $propSchema->items !== null
                    ? $this->buildDiscriminatorCases($schemaName, $propSchema->items, $components, $imports)
                    : [],
                unionArrayItemType: $unionArrayItemType,
                hasFactoryDefault: $defaultSchema->hasDefault,
                factoryDefault: $defaultSchema->default,
                enumDefaultType: $enumDefaultCase !== null ? $enumDefaultType : null,
                enumDefaultCase: $enumDefaultCase,
                objectDefaultType: $objectDefaultType,
            );

            foreach ($this->propertyPlugins as $plugin) {
                $result = $plugin->process(new PropertyExtensionContext($propCtx, $propSchema->extensions));
                if ($result !== null) {
                    foreach ($result->extraAttributes as $attr) {
                        $propCtx->extraAttributes[] = $attr;
                    }
                    if ($result->extraCode !== null) {
                        $propCtx->extraCode = ($propCtx->extraCode !== null)
                            ? $propCtx->extraCode . "\n" . $result->extraCode
                            : $result->extraCode;
                    }
                }
            }

            $contexts[] = $propCtx;
        }

        return $contexts;
    }

    private function enumCaseForDefault(Schema $propertySchema, Components $components): ?string
    {
        if ($propertySchema->ref === null || !$propertySchema->hasDefault || $propertySchema->default === null) {
            return null;
        }

        $enumName = SchemaReference::lastSegment($propertySchema->ref);
        $enum = $components->schemas[$enumName] ?? null;
        foreach ($enum->enum ?? [] as $value) {
            if ($value !== $propertySchema->default) {
                continue;
            }

            return is_bool($value)
                ? ($value ? 'TrueValue' : 'FalseValue')
                : $this->naming->enumCaseName((string) $value);
        }

        return null;
    }

    private function objectTypeForDefault(Schema $propertySchema, Components $components, string $phpType): ?string
    {
        if ($propertySchema->ref === null || !$propertySchema->hasDefault || !is_array($propertySchema->default)) {
            return null;
        }

        $typeName = SchemaReference::lastSegment($propertySchema->ref);
        $schema = $components->schemas[$typeName] ?? null;
        if ($this->resolver->getKind($typeName) !== SchemaKind::Object
            || $schema === null
            || $schema->required !== []
            || $schema->allOf !== []
            || $schema->oneOf !== []
            || $schema->anyOf !== []
        ) {
            return null;
        }
        if ($propertySchema->default !== []
            && !$this->defaultMatchesObjectPropertyDefaults($propertySchema->default, $schema)
        ) {
            return null;
        }

        return $phpType;
    }

    /**
     * @param array<array-key, mixed> $default
     */
    private function defaultMatchesObjectPropertyDefaults(array $default, Schema $schema): bool
    {
        if (array_is_list($default) || count($default) !== count($schema->properties)) {
            return false;
        }

        foreach ($schema->properties as $name => $property) {
            if (!$property->hasDefault || !array_key_exists($name, $default)
                || $default[$name] !== $property->default
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Flatten direct and composed properties for a schema.
     *
     * @param array<string, bool> $visitedRefs
     *
     * @return array{0: array<string, Schema>, 1: string[]}
     */
    private function flattenSchemaProperties(
        Schema $schema,
        Components $components,
        array $visitedRefs = [],
    ): array {
        $properties = [];
        $required = $schema->required;

        foreach ($schema->allOf as $sub) {
            if ($sub->ref !== null) {
                $refName = SchemaReference::lastSegment($sub->ref);
                if ($refName === '' || isset($visitedRefs[$refName])) {
                    continue;
                }

                $refSchema = $components->schemas[$refName] ?? null;
                if ($refSchema === null) {
                    continue;
                }

                [$refProperties, $refRequired] = $this->flattenSchemaProperties(
                    $refSchema,
                    $components,
                    $visitedRefs + [$refName => true],
                );

                foreach ($refProperties as $name => $propSchema) {
                    $properties[$name] = $propSchema;
                }
                $required = array_unique(array_merge($required, $refRequired));
                continue;
            }

            [$subProperties, $subRequired] = $this->flattenSchemaProperties($sub, $components, $visitedRefs);
            foreach ($subProperties as $name => $propSchema) {
                $properties[$name] = $propSchema;
            }
            $required = array_unique(array_merge($required, $subRequired));
        }

        foreach ($schema->properties as $name => $propSchema) {
            $properties[$name] = $propSchema;
        }

        return [$properties, $required];
    }

    /**
     * Build constructor parameter list for a schema including inherited parent params.
     *
     * @param array<string, bool> $visited
     *
     * @return PropertyContext[]
     */
    private function buildConstructorProperties(
        string $schemaName,
        Schema $schema,
        ImportManager $imports,
        Components $components,
        array $visited = [],
    ): array {
        if (isset($visited[$schemaName])) {
            return [];
        }
        $visited[$schemaName] = true;

        $ownProperties = $this->resolveProperties(
            schemaName: $schemaName,
            schema: $schema,
            circularProps: $this->resolver->getCircularProperties($schemaName),
            imports: $imports,
            components: $components,
        );

        $parentRefName = $this->resolveParentRefName($schema);
        if ($parentRefName === null) {
            return $ownProperties;
        }

        $parentSchema = $components->schemas[$parentRefName] ?? null;
        if ($parentSchema === null) {
            return $ownProperties;
        }

        $parentProperties = $this->buildConstructorProperties(
            schemaName: $parentRefName,
            schema: $parentSchema,
            imports: $imports,
            components: $components,
            visited: $visited,
        );

        return $this->mergeUniqueProperties($parentProperties, $ownProperties);
    }

    private function resolveParentRefName(Schema $schema): ?string
    {
        if (empty($schema->allOf)) {
            return null;
        }

        $refs = array_filter($schema->allOf, fn ($s) => $s->ref !== null);
        if (count($refs) !== 1) {
            return null;
        }

        return SchemaReference::lastSegment(reset($refs)->ref);
    }

    /**
     * @param PropertyContext[] $base
     * @param PropertyContext[] $extra
     *
     * @return PropertyContext[]
     */
    private function mergeUniqueProperties(array $base, array $extra): array
    {
        $merged = [];
        foreach ($base as $property) {
            $merged[$property->phpName] = $property;
        }
        foreach ($extra as $property) {
            $merged[$property->phpName] = $property;
        }
        $merged = array_values($merged);

        usort(
            $merged,
            static fn (PropertyContext $a, PropertyContext $b): int => (int) $b->required <=> (int) $a->required,
        );

        return $merged;
    }

    /**
     * @return array<string, string> map discriminator value => generated class short name
     */
    private function buildDiscriminatorCases(
        string $schemaName,
        Schema $schema,
        Components $components,
        ImportManager $imports,
    ): array {
        if ($schema->discriminator === null || $schema->discriminator->propertyName === '') {
            return [];
        }

        $cases = [];

        // Prefer explicit discriminator mappings from the schema itself.
        foreach ($schema->discriminator->mapping as $discValue => $mapped) {
            $refName = $this->normalizeDiscriminatorTargetName($mapped);
            if ($refName === '' || !isset($components->schemas[$refName])) {
                continue;
            }
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($refName);
            $cases[(string) $discValue] = $imports->add($fqcn);
        }

        // If parent discriminator has no explicit mapping, infer from extending allOf schemas.
        if ($cases !== []) {
            return $cases;
        }

        $children = [];
        foreach ($components->schemas as $name => $candidate) {
            $candidateParent = $this->resolveParentRefName($candidate);
            if ($candidateParent === $schemaName) {
                $children[] = $name;
            }
        }

        foreach ($children as $childName) {
            $discValue = $this->inferDiscriminatorValue($schemaName, $childName);
            if ($discValue === '') {
                continue;
            }
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($childName);
            $cases[$discValue] = $imports->add($fqcn);
        }

        return $cases;
    }

    /**
     * @return string[]
     */
    private function getDiscriminatorChildSchemaNames(Schema $schema): array
    {
        $names = [];

        foreach ($schema->discriminator !== null ? $schema->discriminator->mapping : [] as $mapped) {
            $name = $this->normalizeDiscriminatorTargetName($mapped);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        if ($names !== []) {
            return array_values(array_unique($names));
        }

        foreach (array_merge($schema->oneOf, $schema->anyOf) as $sub) {
            if ($sub->ref !== null) {
                $name = SchemaReference::lastSegment($sub->ref);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function requestDefaultDiscriminatorValue(Schema $schema, Components $components): ?string
    {
        $discriminator = $schema->discriminator;
        $value = $schema->extensions['x-oai-default-discriminator-value'] ?? null;
        if ($discriminator === null || !is_string($value)) {
            return null;
        }

        $target = $discriminator->mapping[$value] ?? null;
        if (!is_string($target)) {
            return null;
        }

        $targetName = $this->normalizeDiscriminatorTargetName($target);
        $branch = $components->schemas[$targetName] ?? null;
        $propertyName = $discriminator->propertyName;
        $property = $branch?->properties[$propertyName] ?? null;
        if ($branch === null
            || in_array($propertyName, $branch->required, true)
            || $property === null
            || !$property->hasDefault
            || $property->default !== $value
        ) {
            return null;
        }

        foreach (array_merge($schema->oneOf, $schema->anyOf) as $member) {
            if ($member->ref !== null && SchemaReference::lastSegment($member->ref) === $targetName) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeDiscriminatorTargetName(string $target): string
    {
        if (str_contains($target, '/')) {
            return SchemaReference::lastSegment($target);
        }

        return $target;
    }

    private function inferDiscriminatorValue(string $parentName, string $childName): string
    {
        $suffix = $this->extractTrailingWord($parentName);
        $base = $childName;

        if ($suffix !== '' && str_ends_with($childName, $suffix)) {
            $base = substr($childName, 0, -strlen($suffix));
        }

        if ($base === '') {
            return '';
        }

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $base));
    }

    private function extractTrailingWord(string $name): string
    {
        if (preg_match('/([A-Z][a-z0-9]*)$/', $name, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    private function normalizeNullableModelReference(Schema $schema, Components $components): Schema
    {
        if (count($schema->anyOf) !== 2) {
            return $schema;
        }
        $outer = $this->withoutSchemaAnnotations($schema);
        $outer->anyOf = [];
        if ($outer != new Schema()) {
            return $schema;
        }
        $reference = null;
        $hasNull = false;
        foreach ($schema->anyOf as $branch) {
            $plain = $this->withoutSchemaAnnotations($branch);
            if ($plain->ref !== null) {
                $ref = $plain->ref;
                $plain->ref = null;
                $name = SchemaReference::lastSegment($ref);
                if ($reference !== null || $plain != new Schema()
                    || !isset($components->schemas[$name])
                    || !in_array($this->resolver->getKind($name), [SchemaKind::Object, SchemaKind::Enum], true)
                ) {
                    return $schema;
                }
                $reference = $ref;
            } else {
                $nullSchema = new Schema();
                $nullSchema->type = 'null';
                if ($hasNull || $plain != $nullSchema) {
                    return $schema;
                }
                $hasNull = true;
            }
        }
        if (!$hasNull || $reference === null) {
            return $schema;
        }
        $result = clone $schema;
        $result->anyOf = [];
        $result->ref = $reference;
        $result->nullable = true;

        return $result;
    }

    private function withoutSchemaAnnotations(Schema $schema): Schema
    {
        $result = clone $schema;
        $result->description = null;
        $result->deprecated = false;
        $result->readOnly = false;
        $result->writeOnly = false;
        $result->default = null;
        $result->hasDefault = false;
        $result->example = null;
        $result->extensions = [];

        return $result;
    }

    private function resolvePropertyAlias(Schema $schema, Components $components): Schema
    {
        $seen = [];
        while ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if ($this->resolver->getKind($name) !== SchemaKind::Alias) {
                break;
            }
            if (isset($seen[$name]) || !isset($components->schemas[$name])) {
                throw new RuntimeException('Unable to resolve property schema alias: ' . $schema->ref);
            }
            $seen[$name] = true;
            $target = clone $components->schemas[$name];
            $target->nullable = $target->nullable || $schema->nullable;
            $target->readOnly = $target->readOnly || $schema->readOnly;
            $target->writeOnly = $target->writeOnly || $schema->writeOnly;
            $target->deprecated = $target->deprecated || $schema->deprecated;
            $target->description = $schema->description ?? $target->description;
            $target->extensions = array_replace($target->extensions, $schema->extensions);
            if ($schema->hasDefault) {
                $target->default = $schema->default;
                $target->hasDefault = true;
            }
            $schema = $target;
        }

        return $schema;
    }

    private function resolvePhpType(Schema $propSchema, ImportManager $imports, Components $components): string
    {
        // $ref
        if ($propSchema->ref !== null) {
            $refName = SchemaReference::lastSegment($propSchema->ref);
            $kind = $this->resolver->getKind($refName);
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->naming->generatedSchemaName($refName, $kind);

            return $imports->add($fqcn);
        }

        $types = $propSchema->types !== [] ? array_values(array_filter($propSchema->types, static fn (string $type): bool => $type !== 'null')) : ($propSchema->type !== null ? [$propSchema->type] : []);
        if (count($types) > 1) {
            $phpTypes = [];
            foreach ($types as $type) {
                $phpTypes[] = $this->resolveSinglePhpType($type, $propSchema, $imports, $components);
            }

            return implode('|', array_values(array_unique($phpTypes)));
        }

        // array
        if ($propSchema->type === 'array') {
            if ($propSchema->items !== null) {
                $itemType = $this->resolvePhpType($propSchema->items, $imports, $components);

                return $itemType . '[]';
            }

            return 'array';
        }

        // object (inline — should have been hoisted, but fallback)
        if ($propSchema->type === 'object' || !empty($propSchema->properties)) {
            return 'array';
        }

        // Check custom type mapping
        if ($propSchema->format !== null && isset($this->config->typeMapping[$propSchema->format])) {
            return $this->config->typeMapping[$propSchema->format];
        }

        // Scalar mapping
        return match ($propSchema->type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'null' => 'null',
            'string' => $this->resolveStringType($propSchema),
            default => 'mixed',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildValidationSchemaData(Schema $schema, Components $components): array
    {
        $references = [];

        return $this->serializeValidationSchema($schema, $components, $references);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildValidationSchemaRegistry(Schema $schema, Components $components): array
    {
        $pending = [];
        $this->serializeValidationSchema($schema, $components, $pending);
        $registry = [];

        while ($pending !== []) {
            $name = array_key_first($pending);
            unset($pending[$name]);
            if (isset($registry[$name]) || !isset($components->schemas[$name])) {
                continue;
            }

            $schemaReferences = [];
            $registry[$name] = $this->serializeValidationSchema($components->schemas[$name], $components, $schemaReferences);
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
    private function serializeValidationSchema(Schema $schema, Components $components, array &$references): array
    {
        $definition = [];
        if ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if (isset($components->schemas[$name])) {
                if ($schema->nullable && $schema->type === null && $schema->types === []
                    && $schema->anyOf === [] && $schema->oneOf === []
                ) {
                    $definition['anyOf'] = [['$ref' => $name], ['type' => 'null']];
                } else {
                    $definition['$ref'] = $name;
                }
                $references[$name] = true;
            }
        }
        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        if ($schema->nullable && !isset($definition['anyOf']) && !in_array('null', $types, true)) {
            $types[] = 'null';
        }
        if ($types !== []) {
            $definition['type'] = count($types) === 1 ? $types[0] : array_values(array_unique($types));
        }
        if ($schema->enum !== null) {
            $definition['enum'] = $schema->enum;
        }
        if ($schema->patterns !== []) {
            $definition['patterns'] = $schema->patterns;
        }
        if ($schema->hasConst) {
            $definition['const'] = $schema->const;
        }
        if ($schema->properties !== []) {
            $definition['properties'] = [];
            foreach ($schema->properties as $name => $property) {
                $definition['properties'][$name] = $this->serializeValidationSchema($property, $components, $references);
            }
        }
        if ($schema->required !== []) {
            $definition['required'] = $schema->required;
        }
        if ($schema->additionalProperties instanceof Schema) {
            $definition['additionalProperties'] = $this->serializeValidationSchema($schema->additionalProperties, $components, $references);
        } elseif ($schema->additionalProperties !== null) {
            $definition['additionalProperties'] = $schema->additionalProperties;
        }
        if ($schema->items !== null) {
            $definition['items'] = $this->serializeValidationSchema($schema->items, $components, $references);
        }
        foreach ([
                     'minLength' => $schema->minLength,
                     'maxLength' => $schema->maxLength,
                     'pattern' => $schema->pattern,
                     'format' => $schema->format,
                     'minimum' => $schema->minimum,
                     'maximum' => $schema->maximum,
                     'multipleOf' => $schema->multipleOf,
                     'minItems' => $schema->minItems,
                     'maxItems' => $schema->maxItems,
                     'minProperties' => $schema->minProperties,
                     'maxProperties' => $schema->maxProperties,
                 ] as $keyword => $value) {
            if ($value !== null) {
                $definition[$keyword] = $value;
            }
        }
        foreach ([
                     'exclusiveMinimum' => $schema->exclusiveMinimum,
                     'exclusiveMaximum' => $schema->exclusiveMaximum,
                     'uniqueItems' => $schema->uniqueItems,
                     'readOnly' => $schema->readOnly,
                     'writeOnly' => $schema->writeOnly,
                 ] as $keyword => $value) {
            if ($value) {
                $definition[$keyword] = true;
            }
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $keyword) {
            if ($schema->$keyword !== []) {
                $definition[$keyword] = [];
                foreach ($schema->$keyword as $member) {
                    $definition[$keyword][] = $this->serializeValidationSchema($member, $components, $references);
                }
            }
        }
        foreach (['not', 'if', 'then', 'else'] as $keyword) {
            $member = $schema->$keyword ?? null;
            if ($member instanceof Schema) {
                $definition[$keyword] = $this->serializeValidationSchema($member, $components, $references);
            }
        }

        return $definition;
    }

    /**
     * @param array<mixed> $definitions
     */
    private function containsAdvancedValidationRules(array $definitions): bool
    {
        foreach ($definitions as $key => $value) {
            if (in_array($key, ['not', 'if', 'then', 'else', 'oneOf', 'anyOf'], true)) {
                return true;
            }
            if (is_array($value) && $this->containsAdvancedValidationRules($value)) {
                return true;
            }
        }

        return false;
    }

    private function resolveSinglePhpType(
        string $type,
        Schema $schema,
        ImportManager $imports,
        Components $components,
    ): string {
        if ($type === 'array' && $schema->items !== null) {
            // Resolve item references so their imports are available to mapping code and PHPDoc.
            $this->resolvePhpType($schema->items, $imports, $components);
        }

        if ($type === 'string') {
            if ($schema->format !== null && isset($this->config->typeMapping[$schema->format])) {
                return $this->config->typeMapping[$schema->format];
            }

            return $this->resolveStringType($schema);
        }

        return match ($type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'object', 'array' => 'array',
            'null' => 'null',
            default => 'mixed',
        };
    }

    private function makeNullablePhpType(string $phpType): string
    {
        if ($phpType === 'mixed' || $phpType === 'null' || str_contains($phpType, '|null') || str_starts_with($phpType, '?')) {
            return $phpType;
        }

        return str_contains($phpType, '|') ? $phpType . '|null' : '?' . $phpType;
    }

    private function resolveStringType(Schema $schema): string
    {
        return match ($schema->format) {
            'date-time', 'date-time-only' => '\\' . ltrim($this->config->dateTimeClass, '\\'),
            'date' => '\\' . ltrim($this->config->dateClass, '\\'),
            default => 'string',
        };
    }

    private function generatedSchemaName(string $schemaName): string
    {
        return $this->naming->generatedSchemaName($schemaName, $this->resolver->getKind($schemaName));
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /** @return array<string, string> */
    private function renderClass(GenerationContext $context): array
    {
        $sc = $context->schema;
        $content = $this->templateEngine->render('model/class.php.twig', [
            'config' => $context->config,
            'schema' => $sc,
            'useStatements' => $sc->imports->getUseStatements(),
        ]);

        $file = $this->getOutputPath($context, $sc->className . '.php');

        return [$file => $content];
    }

    /** @return array<string, string> */
    private function renderEnum(GenerationContext $context): array
    {
        $sc = $context->schema;
        $enumValues = array_values(array_filter($sc->schema->enum ?? [], static fn (mixed $value): bool => $value !== null));
        $isIntEnum = $enumValues !== [] && is_int($enumValues[0]);
        $isBooleanEnum = $enumValues !== [] && is_bool($enumValues[0]);

        // Pre-process enum cases so the template gets [{caseName, value}] pairs.
        $enumCases = array_map(
            fn ($v) => [
                'caseName' => $isBooleanEnum ? ($v ? 'TrueValue' : 'FalseValue') : $this->naming->enumCaseName((string) $v),
                'value' => $v,
            ],
            $enumValues,
        );

        $content = $this->templateEngine->render('model/enum.php.twig', [
            'config' => $context->config,
            'schema' => $sc,
            'useStatements' => $sc->imports->getUseStatements(),
            'isIntEnum' => $isIntEnum,
            'isBooleanEnum' => $isBooleanEnum,
            'enumCases' => $enumCases,
        ]);

        $file = $this->getOutputPath($context, $sc->className . '.php');

        return [$file => $content];
    }

    /** @return array<string, string> */
    private function renderInterface(GenerationContext $context): array
    {
        $sc = $context->schema;
        $content = $this->templateEngine->render('model/interface.php.twig', [
            'config' => $context->config,
            'schema' => $sc,
            'useStatements' => $sc->imports->getUseStatements(),
        ]);

        $file = $this->getOutputPath($context, $sc->className . '.php');

        return [$file => $content];
    }

}

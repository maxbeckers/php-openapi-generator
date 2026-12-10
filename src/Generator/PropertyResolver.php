<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyConstraints;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyDefaults;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyDocumentation;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyIdentity;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyPluginData;
use MaxBeckers\OpenApiGenerator\Generator\Context\PropertyType;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use InvalidArgumentException;

class PropertyResolver
{
    /** @var PropertyExtensionPluginInterface[] */
    private array $plugins = [];

    /** @var array<string, array<array-key, string>> */
    private array $propertyNames = [];

    public function __construct(
        private readonly GeneratorConfig $config,
        private readonly NamingStrategy $naming,
        private readonly SchemaResolver $resolver,
        private readonly DiscriminatorResolver $discriminatorResolver,
        private readonly PhpTypeMapper $typeMapper,
        private readonly DefaultValueResolver $defaultValueResolver,
        private readonly PropertySchemaResolver $propertySchemaResolver,
        private readonly UnionAnalyzer $unionAnalyzer,
    ) {
    }

    public function addPlugin(PropertyExtensionPluginInterface $plugin): void
    {
        $this->plugins[] = $plugin;
    }

    public function resolvePropertyNames(Components $components): void
    {
        $propertyNames = [];
        $neighbors = [];
        foreach ($components->schemas as $name => $schema) {
            $parent = $this->discriminatorResolver->resolveParentRefName($schema);
            if ($parent !== null) {
                $neighbors[$name][] = $parent;
                $neighbors[$parent][] = $name;
            }
            if ($schema->oneOf !== [] || $schema->anyOf !== []) {
                foreach ($this->discriminatorResolver->getDiscriminatorChildSchemaNames($schema) as $child) {
                    $neighbors[$name][] = $child;
                    $neighbors[$child][] = $name;
                }
            }
        }

        foreach (array_keys($components->schemas) as $name) {
            if (isset($propertyNames[$name])) {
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
                $propertyNames[$member] = $resolved;
            }
        }

        $this->propertyNames = $propertyNames;
    }

    /**
     * @param string[] $circularProps
     *
     * @return PropertyContext[]
     */
    public function resolveProperties(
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
        if ($schema->allOf !== []) {
            $refs = array_filter($schema->allOf, static fn (Schema $sub): bool => $sub->ref !== null);
            if (count($refs) === 1) {
                $parentReference = reset($refs)->ref;
                if ($parentReference !== null) {
                    $parentRefName = SchemaReference::lastSegment($parentReference);
                    $parentSchema = $components->schemas[$parentRefName] ?? null;
                    if ($parentSchema !== null) {
                        [$parentProperties] = $this->flattenSchemaProperties($parentSchema, $components, [$parentRefName => true]);
                        $parentPropertyNames = array_keys($parentProperties);
                    }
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
                    foreach ($refProperties as $name => $property) {
                        $allProperties[$name] = $property;
                    }
                }
                continue;
            }

            [$subProperties, $subRequired] = $this->flattenSchemaProperties($sub, $components);
            foreach ($subProperties as $name => $property) {
                if (!in_array($name, $parentPropertyNames, true)) {
                    $allProperties[$name] = $property;
                }
            }
            $allRequired = array_unique(array_merge($allRequired, $subRequired));
        }

        foreach ($schema->properties as $name => $property) {
            $allProperties[$name] = $property;
        }

        if ($this->config->sortPropertiesByRequired) {
            uksort($allProperties, static function (string $a, string $b) use ($allRequired): int {
                $aRequired = in_array($a, $allRequired, true);
                $bRequired = in_array($b, $allRequired, true);
                if ($aRequired === $bRequired) {
                    return 0;
                }

                return $aRequired ? -1 : 1;
            });
        }

        $contexts = [];
        $resolvedPropertyNames = $this->propertyNames[$schemaName];
        foreach ($allProperties as $wireName => $propertySchema) {
            $wireName = (string) $wireName;
            $propertySchema = $this->propertySchemaResolver->resolveAlias(
                $this->propertySchemaResolver->normalizeNullableModelReference($propertySchema, $components),
                $components,
            );
            $itemSchema = $propertySchema->items;
            if ($itemSchema !== null) {
                $propertySchema = clone $propertySchema;
                $propertySchema->items = $this->propertySchemaResolver->resolveAlias($itemSchema, $components);
            }
            $phpName = $resolvedPropertyNames[$wireName];
            $required = in_array($wireName, $allRequired, true);
            $isCircular = in_array($wireName, $circularProps, true);
            $isEnum = $propertySchema->ref !== null
                && $this->resolver->getKind(SchemaReference::lastSegment($propertySchema->ref)) === SchemaKind::Enum;
            $nullable = $propertySchema->nullable;
            if ($propertySchema->ref !== null) {
                $targetSchema = $components->schemas[SchemaReference::lastSegment($propertySchema->ref)] ?? null;
                $nullable = $nullable || ($targetSchema !== null && ($targetSchema->nullable
                    || $this->unionAnalyzer->hasNullableObjectUnion($targetSchema)));
            }

            $phpType = $this->typeMapper->modelPhpType($propertySchema, $imports, $components);
            $enumDefaultType = $isEnum ? $phpType : null;
            $enumDefaultCase = $isEnum && $propertySchema->hasDefault
                ? $this->defaultValueResolver->enumCaseForDefault($propertySchema, $components)
                : null;
            $objectDefaultType = $this->defaultValueResolver->objectTypeForDefault($propertySchema, $components, $phpType);
            if ($nullable) {
                $phpType = $this->makeNullablePhpType($phpType);
            }
            if ($this->config->propertyPresenceMode !== PropertyPresenceMode::Sentinel
                && !$required && !$propertySchema->hasDefault && !$nullable
                && !str_contains($phpType, 'null') && $phpType !== 'mixed' && !$isCircular
            ) {
                $phpType = $this->makeNullablePhpType($phpType);
            }
            $unionArrayItemType = null;
            $nonNullTypes = $propertySchema->types !== []
                ? array_values(array_filter($propertySchema->types, static fn (string $type): bool => $type !== 'null'))
                : [];
            if (count($nonNullTypes) > 1 && in_array('array', $nonNullTypes, true) && $propertySchema->items?->ref !== null) {
                $itemSchemaName = SchemaReference::lastSegment($propertySchema->items->ref);
                if (in_array($this->resolver->getKind($itemSchemaName), [SchemaKind::Object, SchemaKind::Enum], true)) {
                    $unionArrayItemType = $this->typeMapper->modelPhpType($propertySchema->items, $imports, $components);
                }
            }
            $defaultSchema = $propertySchema;
            $visitedDefaultRefs = [];
            while (!$defaultSchema->hasDefault && $defaultSchema->ref !== null) {
                $refName = SchemaReference::lastSegment($defaultSchema->ref);
                if (isset($visitedDefaultRefs[$refName]) || !isset($components->schemas[$refName])) {
                    break;
                }
                $visitedDefaultRefs[$refName] = true;
                $defaultSchema = $components->schemas[$refName];
            }

            $property = new PropertyContext(
                identity: new PropertyIdentity($wireName, $phpName),
                type: new PropertyType(
                    phpType: $phpType,
                    nullable: $nullable,
                    isEnum: $isEnum,
                    isUnionWrapper: $propertySchema->ref !== null
                        && isset($components->schemas[SchemaReference::lastSegment($propertySchema->ref)])
                        && $this->unionAnalyzer->isObjectReferenceUnion(
                            $components->schemas[SchemaReference::lastSegment($propertySchema->ref)],
                            $components,
                        ),
                    isArrayItemEnum: $propertySchema->items?->ref !== null
                        && $this->resolver->getKind(SchemaReference::lastSegment($propertySchema->items->ref)) === SchemaKind::Enum,
                    isArrayItemNullable: $propertySchema->items?->nullable === true
                        || ($propertySchema->items?->ref !== null
                            && ($components->schemas[SchemaReference::lastSegment($propertySchema->items->ref)]->nullable ?? false)),
                    isInlineEnum: $propertySchema->ref === null && !empty($propertySchema->enum),
                    unionArrayItemType: $unionArrayItemType,
                ),
                constraints: new PropertyConstraints(
                    required: $required,
                    readOnly: $propertySchema->readOnly,
                    writeOnly: $propertySchema->writeOnly,
                    isCircular: $isCircular,
                    schema: $propertySchema,
                    itemDiscriminatorCases: $propertySchema->items !== null
                        ? $this->discriminatorResolver->buildDiscriminatorCases($schemaName, $propertySchema->items, $components, $imports)
                        : [],
                ),
                defaults: new PropertyDefaults(
                    default: $propertySchema->default,
                    hasDefault: $propertySchema->hasDefault,
                    hasFactoryDefault: $defaultSchema->hasDefault,
                    factoryDefault: $defaultSchema->default,
                    enumDefaultType: $enumDefaultCase !== null ? $enumDefaultType : null,
                    enumDefaultCase: $enumDefaultCase,
                    objectDefaultType: $objectDefaultType,
                ),
                documentation: new PropertyDocumentation(
                    description: $propertySchema->description,
                    extensions: $propertySchema->extensions,
                ),
                plugin: new PropertyPluginData(),
            );

            foreach ($this->plugins as $plugin) {
                $result = $plugin->process(new PropertyExtensionContext($property, $propertySchema->extensions));
                if ($result === null) {
                    continue;
                }
                foreach ($result->extraAttributes as $attribute) {
                    $property->plugin->extraAttributes[] = $attribute;
                }
                if ($result->extraCode !== null) {
                    $property->plugin->extraCode = $property->plugin->extraCode !== null
                        ? $property->plugin->extraCode . "\n" . $result->extraCode
                        : $result->extraCode;
                }
            }

            $contexts[] = $property;
        }

        return $contexts;
    }

    /**
     * @param array<string, bool> $visited
     *
     * @return PropertyContext[]
     */
    public function buildConstructorProperties(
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
            $schemaName,
            $schema,
            $this->resolver->getCircularProperties($schemaName),
            $imports,
            $components,
        );
        $parentRefName = $this->discriminatorResolver->resolveParentRefName($schema);
        $parentSchema = $parentRefName !== null ? ($components->schemas[$parentRefName] ?? null) : null;
        if ($parentRefName === null || $parentSchema === null) {
            return $ownProperties;
        }

        $parentProperties = $this->buildConstructorProperties(
            $parentRefName,
            $parentSchema,
            $imports,
            $components,
            $visited,
        );

        return $this->mergeUniqueProperties($parentProperties, $ownProperties);
    }

    /**
     * Flatten direct and composed properties for a schema.
     *
     * @param array<string, bool> $visitedRefs
     *
     * @return array{0: array<string, Schema>, 1: string[]}
     */
    public function flattenSchemaProperties(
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
     * @param PropertyContext[] $base
     * @param PropertyContext[] $extra
     *
     * @return PropertyContext[]
     */
    public function mergeUniqueProperties(array $base, array $extra): array
    {
        $merged = [];
        foreach ($base as $property) {
            $merged[$property->identity->phpName] = $property;
        }
        foreach ($extra as $property) {
            $merged[$property->identity->phpName] = $property;
        }
        $merged = array_values($merged);

        usort(
            $merged,
            static fn (PropertyContext $a, PropertyContext $b): int => (int) $b->constraints->required <=> (int) $a->constraints->required,
        );

        return $merged;
    }

    /**
     * Return the property names allowed by every closed object assertion in
     * this schema's allOf/reference graph.
     *
     * @return list<string>|null
     */
    public function closedObjectProperties(Schema $schema, Components $components): ?array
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

    private function makeNullablePhpType(string $phpType): string
    {
        if ($phpType === 'mixed' || $phpType === 'null' || str_contains($phpType, '|null') || str_starts_with($phpType, '?')) {
            return $phpType;
        }

        return str_contains($phpType, '|') ? $phpType . '|null' : '?' . $phpType;
    }
}

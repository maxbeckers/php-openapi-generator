<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\GenerationContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class ModelContextFactory
{
    public function __construct(
        private readonly GeneratorConfig $config,
        private readonly NamingStrategy $naming,
        private readonly SchemaResolver $resolver,
        private readonly PropertyResolver $propertyResolver,
        private readonly DiscriminatorResolver $discriminatorResolver,
        private readonly UnionAnalyzer $unionAnalyzer,
        private readonly SchemaContextFactory $schemaContextFactory,
    ) {
    }

    public function addPropertyPlugin(PropertyExtensionPluginInterface $plugin): void
    {
        $this->propertyResolver->addPlugin($plugin);
    }

    public function addSchemaPlugin(SchemaExtensionPluginInterface $plugin): void
    {
        $this->schemaContextFactory->addPlugin($plugin);
    }

    /**
     * @param array<string, SchemaKind> $kinds
     * @param array<string, true> $responseUnionRoots
     *
     * @return GenerationContext[]
     */
    public function buildContexts(Components $components, array $kinds, array $responseUnionRoots = []): array
    {
        $this->propertyResolver->resolvePropertyNames($components);
        $sharedDiscriminatorParents = $this->discriminatorResolver->getSharedDiscriminatorParentNames($components);
        $unionWrapperRoots = $this->unionAnalyzer->resolveWrapperRoots($components, $responseUnionRoots);
        $contexts = [];

        foreach ($kinds as $schemaName => $kind) {
            if ($kind === SchemaKind::Alias) {
                continue;
            }

            $schema = $components->schemas[$schemaName] ?? null;
            if ($schema === null) {
                continue;
            }

            $schemaContext = $this->schemaContextFactory->build(
                $schemaName,
                $schema,
                $kind,
                $components,
                isset($unionWrapperRoots[$schemaName]),
            );
            $contexts[] = new GenerationContext($this->config, $schemaContext);
        }

        $contextsByName = [];
        foreach ($contexts as $context) {
            $contextsByName[$context->schema->identity->schemaName] = $context->schema;
        }
        foreach ($sharedDiscriminatorParents as $rootName => $parentName) {
            $root = $contextsByName[$rootName] ?? null;
            $parentSchema = $components->schemas[$parentName] ?? null;
            if ($root === null || $parentSchema === null) {
                continue;
            }
            $sharedProperties = $this->propertyResolver->buildConstructorProperties(
                schemaName: $parentName,
                schema: $parentSchema,
                imports: $root->identity->imports,
                components: $components,
            );
            $root->structure->properties = $this->propertyResolver->mergeUniqueProperties($sharedProperties, $root->structure->properties);
            $root->structure->constructorProperties = $this->propertyResolver->mergeUniqueProperties(
                $sharedProperties,
                $root->structure->constructorProperties,
            );
        }

        $interfaceMap = [];
        $baseParentMap = [];
        foreach ($contexts as $context) {
            $schemaContext = $context->schema;
            $schema = $components->schemas[$schemaContext->identity->schemaName] ?? null;
            if ($schema === null) {
                continue;
            }

            if ($schemaContext->identity->kind === SchemaKind::Interface) {
                $interfaceFqcn = $schemaContext->identity->namespace . '\\' . $schemaContext->identity->className;
                foreach (array_merge($schema->oneOf, $schema->anyOf) as $member) {
                    if ($member->ref !== null) {
                        $implementation = SchemaReference::lastSegment($member->ref);
                        $interfaceMap[$implementation][] = $interfaceFqcn;
                    }
                }
                continue;
            }

            if ($schemaContext->identity->kind === SchemaKind::Object
                && ($schema->oneOf !== [] || $schema->anyOf !== [])
                && !$schemaContext->structure->isUnionWrapper
            ) {
                $baseFqcn = $schemaContext->identity->namespace . '\\' . $schemaContext->identity->className;
                foreach ($this->discriminatorResolver->getDiscriminatorChildSchemaNames($schema) as $childSchemaName) {
                    $baseParentMap[$childSchemaName] ??= [
                        'fqcn' => $baseFqcn,
                        'props' => $schemaContext->structure->constructorProperties,
                        'sharedParent' => isset($sharedDiscriminatorParents[$schemaContext->identity->schemaName])
                            ? $this->naming->modelNamespace() . '\\'
                                . $this->generatedSchemaName($sharedDiscriminatorParents[$schemaContext->identity->schemaName])
                            : null,
                    ];
                }
            }
        }
        foreach ($contexts as $context) {
            $schemaContext = $context->schema;
            if (isset($interfaceMap[$schemaContext->identity->schemaName])) {
                foreach ($interfaceMap[$schemaContext->identity->schemaName] as $interfaceFqcn) {
                    if (!in_array($interfaceFqcn, $schemaContext->structure->implementsInterfaces, true)) {
                        $schemaContext->structure->implementsInterfaces[] = $interfaceFqcn;
                        $schemaContext->identity->imports->add($interfaceFqcn);
                    }
                }
            }

            if (isset($baseParentMap[$schemaContext->identity->schemaName])
                && ($schemaContext->structure->parentClass === null
                    || ($baseParentMap[$schemaContext->identity->schemaName]['sharedParent'] !== null
                        && strtolower($schemaContext->structure->parentClass) === strtolower($baseParentMap[$schemaContext->identity->schemaName]['sharedParent'])))
            ) {
                $baseParent = $baseParentMap[$schemaContext->identity->schemaName];
                $schemaContext->structure->parentClass = $baseParent['fqcn'];
                $schemaContext->identity->imports->add($baseParent['fqcn']);
                $schemaContext->structure->parentConstructorProperties = $baseParent['props'];
                $schemaContext->structure->constructorProperties = $this->propertyResolver->mergeUniqueProperties(
                    $baseParent['props'],
                    $schemaContext->structure->properties,
                );
            }
        }

        $contextsByClass = [];
        foreach ($contexts as $context) {
            $schemaContext = $context->schema;
            $contextsByName[$schemaContext->identity->schemaName] = $schemaContext;
            $contextsByClass[strtolower($schemaContext->identity->namespace . '\\' . $schemaContext->identity->className)] = $schemaContext;
        }
        foreach ($contexts as $context) {
            $parentClass = $context->schema->structure->parentClass;
            if ($parentClass !== null) {
                $parent = $contextsByClass[strtolower($parentClass)] ?? null;
                if ($parent !== null) {
                    $parent->identity->schema->openScalarObject = false;
                }
            }
        }
        foreach ($contexts as $context) {
            $schemaContext = $context->schema;
            $members = $schemaContext->identity->schema->oneOf !== []
                ? $schemaContext->identity->schema->oneOf
                : $schemaContext->identity->schema->anyOf;
            foreach ($members as $member) {
                if ($member->ref === null) {
                    $schemaContext->structure->unionAssignable[] = false;
                    continue;
                }
                $child = $contextsByName[SchemaReference::lastSegment($member->ref)] ?? null;
                $expected = strtolower($schemaContext->identity->namespace . '\\' . $schemaContext->identity->className);
                $visited = [];
                $assignable = false;
                while ($child !== null) {
                    $class = strtolower($child->identity->namespace . '\\' . $child->identity->className);
                    if ($class === $expected) {
                        $assignable = true;
                        break;
                    }
                    if (isset($visited[$class]) || $child->structure->isUnionWrapper || $child->structure->parentClass === null) {
                        break;
                    }
                    $visited[$class] = true;
                    $child = $contextsByClass[strtolower($child->structure->parentClass)] ?? null;
                }
                $schemaContext->structure->unionAssignable[] = $assignable;
            }
        }
        foreach ($contexts as $context) {
            $schemaContext = $context->schema;
            if ($schemaContext->structure->isUnionWrapper || $schemaContext->identity->schema->discriminator === null
                || $schemaContext->identity->schema->discriminator->mapping !== []
            ) {
                continue;
            }
            $cases = [];
            $ambiguous = [];
            foreach ($schemaContext->identity->schema->oneOf ?: $schemaContext->identity->schema->anyOf as $member) {
                if ($member->ref === null) {
                    continue;
                }
                $name = SchemaReference::lastSegment($member->ref);
                $child = $contextsByName[$name] ?? null;
                $branch = $components->schemas[$name] ?? null;
                $property = $branch?->properties[$schemaContext->identity->schema->discriminator->propertyName] ?? null;
                if ($child === null || $branch === null || $property === null
                    || $child->structure->parentClass !== $schemaContext->identity->namespace . '\\' . $schemaContext->identity->className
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
                    $cases[$value] = $schemaContext->identity->imports->add(
                        $child->identity->namespace . '\\' . $child->identity->className,
                    );
                }
            }
            $schemaContext->structure->discriminatorCases = $cases + $schemaContext->structure->discriminatorCases;
        }

        return $contexts;
    }

    private function generatedSchemaName(string $schemaName): string
    {
        return $this->naming->generatedSchemaName($schemaName, $this->resolver->getKind($schemaName));
    }
}

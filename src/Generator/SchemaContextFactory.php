<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaIdentity;
use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaStructure;
use MaxBeckers\OpenApiGenerator\Generator\Context\SchemaValidation;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class SchemaContextFactory
{
    /** @var SchemaExtensionPluginInterface[] */
    private array $plugins = [];

    public function __construct(
        private readonly NamingStrategy $naming,
        private readonly SchemaResolver $resolver,
        private readonly PropertyResolver $propertyResolver,
        private readonly DiscriminatorResolver $discriminatorResolver,
        private readonly UnionAnalyzer $unionAnalyzer,
        private readonly ValidationSchemaBuilder $validationSchemaBuilder,
    ) {
    }

    public function addPlugin(SchemaExtensionPluginInterface $plugin): void
    {
        $this->plugins[] = $plugin;
    }

    public function build(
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
            $properties = $this->propertyResolver->resolveProperties($schemaName, $schema, $circularProps, $imports, $components);
        }

        $parentClass = null;
        $parentConstructorProperties = [];
        $constructorProperties = $properties;
        $implementsInterfaces = [];
        $unionTypes = [];
        $unionArrayItemTypes = [];
        $hasRawArrayUnionBranch = false;

        $parentRefName = $this->discriminatorResolver->resolveParentRefName($schema);
        if ($parentRefName !== null) {
            $parentClass = $namespace . '\\' . $this->generatedSchemaName($parentRefName);
            $imports->add($parentClass);
            $parentSchema = $components->schemas[$parentRefName] ?? null;
            if ($parentSchema !== null) {
                $parentConstructorProperties = $this->propertyResolver->buildConstructorProperties(
                    schemaName: $parentRefName,
                    schema: $parentSchema,
                    imports: $imports,
                    components: $components,
                );
                $constructorProperties = $this->propertyResolver->mergeUniqueProperties($parentConstructorProperties, $properties);
            }
        }

        if ($schema->oneOf !== [] || $schema->anyOf !== []) {
            if ($schema->discriminator === null || $isUnionWrapper) {
                $members = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
                foreach ($members as $member) {
                    $branch = $member->ref !== null
                        ? ($components->schemas[SchemaReference::lastSegment($member->ref)] ?? null)
                        : $member;
                    $unionArrayItemTypes[] = $isUnionWrapper && $branch !== null
                        ? $this->unionAnalyzer->unionArrayItemType($branch, $imports)
                        : null;
                    $hasRawArrayUnionBranch = $hasRawArrayUnionBranch
                        || ($isUnionWrapper && $branch?->type === OpenApi::TYPE_ARRAY);
                    if ($member->ref === null) {
                        if ($isUnionWrapper) {
                            $unionTypes[] = null;
                        }
                        continue;
                    }

                    $refName = SchemaReference::lastSegment($member->ref);
                    if ($isUnionWrapper && ($this->resolver->getKind($refName) === SchemaKind::Alias
                        || $this->unionAnalyzer->isScalarUnionBranch($member, $components))
                    ) {
                        $unionTypes[] = null;
                        continue;
                    }
                    $fqcn = $namespace . '\\' . $this->generatedSchemaName($refName);
                    $unionTypes[] = $imports->add($fqcn);
                }
            }
        }

        $discriminatorCases = $this->discriminatorResolver->buildDiscriminatorCases($schemaName, $schema, $components, $imports);
        $hasScalarUnionBranch = $isUnionWrapper && $this->unionAnalyzer->hasScalarUnionBranch($schema, $components);
        $validation = $this->validationSchemaBuilder->build($schema, $components, $hasScalarUnionBranch);
        $context = new SchemaContext(
            identity: new SchemaIdentity(
                schemaName: $schemaName,
                className: $className,
                namespace: $namespace,
                kind: $kind,
                schema: $schema,
                imports: $imports,
            ),
            structure: new SchemaStructure(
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
                isUnionWrapper: $isUnionWrapper,
                hasScalarUnionBranch: $hasScalarUnionBranch,
                closedObjectProperties: $this->propertyResolver->closedObjectProperties($schema, $components),
                requestDefaultDiscriminatorValue: $this->discriminatorResolver->requestDefaultDiscriminatorValue($schema, $components),
            ),
            validation: new SchemaValidation(
                schema: $validation->schema,
                schemas: $validation->schemas,
                hasAdvancedRules: $validation->hasAdvancedRules,
            ),
        );

        foreach ($this->plugins as $plugin) {
            $plugin->process(new SchemaExtensionContext($context, $schema->extensions));
        }

        return $context;
    }

    private function generatedSchemaName(string $schemaName): string
    {
        return $this->naming->generatedSchemaName($schemaName, $this->resolver->getKind($schemaName));
    }
}

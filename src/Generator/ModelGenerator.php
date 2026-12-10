<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\GenerationContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\SchemaExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * Main generator: builds GenerationContext objects for each schema and
 * delegates rendering to the TemplateEngine.
 */
class ModelGenerator implements GeneratorInterface
{
    private readonly ModelContextFactory $modelContextFactory;

    public function __construct(
        private readonly GeneratorConfig $config,
        private readonly NamingStrategy $naming,
        SchemaResolver $resolver,
        private readonly TemplateEngine $templateEngine,
    ) {
        $typeMapper = new PhpTypeMapper($naming, $resolver, $config);
        $defaultValueResolver = new DefaultValueResolver($naming, $resolver);
        $discriminatorResolver = new DiscriminatorResolver($naming, $resolver);
        $propertySchemaResolver = new PropertySchemaResolver($resolver);
        $unionAnalyzer = new UnionAnalyzer($config, $naming, $resolver, $discriminatorResolver);
        $propertyResolver = new PropertyResolver(
            $config,
            $naming,
            $resolver,
            $discriminatorResolver,
            $typeMapper,
            $defaultValueResolver,
            $propertySchemaResolver,
            $unionAnalyzer,
        );
        $validationSchemaBuilder = new ValidationSchemaBuilder();
        $schemaContextFactory = new SchemaContextFactory(
            $naming,
            $resolver,
            $propertyResolver,
            $discriminatorResolver,
            $unionAnalyzer,
            $validationSchemaBuilder,
        );
        $this->modelContextFactory = new ModelContextFactory(
            $config,
            $naming,
            $resolver,
            $propertyResolver,
            $discriminatorResolver,
            $unionAnalyzer,
            $schemaContextFactory,
        );
    }

    public function addPropertyPlugin(PropertyExtensionPluginInterface $plugin): void
    {
        $this->modelContextFactory->addPropertyPlugin($plugin);
    }

    public function addSchemaPlugin(SchemaExtensionPluginInterface $plugin): void
    {
        $this->modelContextFactory->addSchemaPlugin($plugin);
    }

    // -------------------------------------------------------------------------
    // GeneratorInterface
    // -------------------------------------------------------------------------

    public function canGenerate(GenerationContext $context): bool
    {
        return $context->schema->identity->kind !== SchemaKind::Alias;
    }

    /**
     * @return array<string, string>
     */
    public function generate(GenerationContext $context): array
    {
        return match ($context->schema->identity->kind) {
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
        return $this->modelContextFactory->buildContexts($components, $kinds, $responseUnionRoots);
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
            OpenApi::SCHEMA => $sc,
            'useStatements' => $sc->identity->imports->getUseStatements(),
        ]);

        $file = $this->getOutputPath($context, $sc->identity->className . '.php');

        return [$file => $content];
    }

    /** @return array<string, string> */
    private function renderEnum(GenerationContext $context): array
    {
        $sc = $context->schema;
        $enumValues = array_values(array_filter($sc->identity->schema->enum ?? [], static fn (mixed $value): bool => $value !== null));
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
            OpenApi::SCHEMA => $sc,
            'useStatements' => $sc->identity->imports->getUseStatements(),
            'isIntEnum' => $isIntEnum,
            'isBooleanEnum' => $isBooleanEnum,
            'enumCases' => $enumCases,
        ]);

        $file = $this->getOutputPath($context, $sc->identity->className . '.php');

        return [$file => $content];
    }

    /** @return array<string, string> */
    private function renderInterface(GenerationContext $context): array
    {
        $sc = $context->schema;
        $content = $this->templateEngine->render('model/interface.php.twig', [
            'config' => $context->config,
            OpenApi::SCHEMA => $sc,
            'useStatements' => $sc->identity->imports->getUseStatements(),
        ]);

        $file = $this->getOutputPath($context, $sc->identity->className . '.php');

        return [$file => $content];
    }

}

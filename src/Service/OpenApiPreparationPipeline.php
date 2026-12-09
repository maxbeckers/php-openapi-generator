<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Service;

use DateTimeImmutable;
use DateTimeZone;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\OperationFilter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Support\FilePath;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\PreflightValidator;

final readonly class OpenApiPreparationPipeline
{
    public function __construct(
        private OpenApiLoader $loader,
        private RequiredCompatibilityNormalizer $compatibilityNormalizer,
    ) {
    }

    public function prepare(
        GeneratorConfig $config,
        string $configDir,
        DiagnosticBag $diagnostics,
    ): ?PreparedOpenApiSpec {
        $validator = new PreflightValidator();
        $validator->validateConfig($config, $diagnostics);
        $spec = $this->loadSpec($config, $configDir, $diagnostics);
        if ($spec === null) {
            return null;
        }

        $generationMeta = $this->generationMeta($spec);
        $spec = $this->filterOperations($spec, $config);
        $this->compatibilityNormalizer->normalize($spec, $config);
        $validator->validateSpec(
            $spec,
            $this->loader->inspectedDocument(),
            $config,
            $diagnostics,
            $this->loader->sourceLocation(...),
        );
        $this->loader->annotateBundleDiagnostics($diagnostics);

        return new PreparedOpenApiSpec($spec, $generationMeta);
    }

    private function loadSpec(
        GeneratorConfig $config,
        string $configDir,
        DiagnosticBag $diagnostics,
    ): ?OpenApiSpec {
        return $this->loader->inspectFile(
            FilePath::resolve($config->specFile, $configDir),
            $diagnostics,
            $config->allowNullableObjectIntersection,
        );
    }

    private function filterOperations(OpenApiSpec $spec, GeneratorConfig $config): OpenApiSpec
    {
        if (
            empty($config->includeTags) && empty($config->excludeTags)
            && empty($config->includeOperationIds) && empty($config->excludeOperationIds)
            && empty($config->includePaths) && empty($config->excludePaths)
        ) {
            return $spec;
        }

        return (new OperationFilter())->filter(
            $spec,
            $config->includeTags,
            $config->excludeTags,
            $config->includeOperationIds,
            $config->excludeOperationIds,
            $config->includePaths,
            $config->excludePaths,
        );
    }

    /**
     * @return array{generatedAt: string, openapiVersion: ?string, apiVersion: ?string, generatorVersion: ?string}
     */
    private function generationMeta(OpenApiSpec $spec): array
    {
        return [
            'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'openapiVersion' => $spec->openapi !== '' ? $spec->openapi : null,
            'apiVersion' => $spec->info->version !== '' ? $spec->info->version : null,
            'generatorVersion' => $this->resolveGeneratorVersion(),
        ];
    }

    private function resolveGeneratorVersion(): ?string
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return null;
        }

        if (!\Composer\InstalledVersions::isInstalled('maxbeckers/php-openapi-generator')) {
            return null;
        }

        return \Composer\InstalledVersions::getPrettyVersion('maxbeckers/php-openapi-generator');
    }
}

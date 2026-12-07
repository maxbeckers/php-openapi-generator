<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ConfigCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ConfigValueCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\JsonResponseMediaTypeCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\MultipartLimitCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\PropertyPresenceCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\StringEntriesCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\TargetMappingCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\UnknownOptionCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ValidationStrategyCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ComponentSchemaCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\DocumentMetadataCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationFeatureCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationNameCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationsCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ParameterCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RequestBodyCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ResponseCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RouteAmbiguityCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\UndiscriminatedUnionHydrationCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\WebhookCheck;

/**
 * Rejects configurations and specs the generator cannot turn into faithful PHP code, before any file is written.
 */
final class PreflightValidator
{
    public function validateConfig(GeneratorConfig $config, DiagnosticBag $diagnostics): void
    {
        $reporter = DiagnosticReporter::forConfiguration($diagnostics, $config->strictSpecValidation);
        foreach (self::configChecks() as $check) {
            $check->check($config, $reporter);
        }
    }

    /** @return list<ConfigCheck> */
    private static function configChecks(): array
    {
        return [
            new UnknownOptionCheck(),
            new StringEntriesCheck(),
            new JsonResponseMediaTypeCheck(),
            new MultipartLimitCheck(),
            new ConfigValueCheck(),
            new ValidationStrategyCheck(),
            new TargetMappingCheck(),
            new PropertyPresenceCheck(),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @param callable(string): array{?string, string} $source
     */
    public function validateSpec(OpenApiSpec $spec, array $raw, GeneratorConfig $config, DiagnosticBag $diagnostics, callable $source): void
    {
        $context = new SpecValidationContext(
            $spec,
            $raw,
            $config,
            new DiagnosticReporter($diagnostics, $config->strictSpecValidation, $source(...)),
        );
        foreach (self::documentChecks() as $check) {
            $check->check($context);
        }
        if (!self::generatesOperations($config)) {
            return;
        }
        foreach (self::operationChecks() as $check) {
            $check->check($context);
        }
    }

    /** @return list<SpecCheck> */
    private static function documentChecks(): array
    {
        return [
            new DocumentMetadataCheck(),
            new ComponentSchemaCheck(),
            new UndiscriminatedUnionHydrationCheck(),
            new WebhookCheck(),
        ];
    }

    /** @return list<SpecCheck> */
    private static function operationChecks(): array
    {
        return [
            new RouteAmbiguityCheck(),
            new OperationNameCheck(),
            new OperationsCheck([
                new ParameterCheck(),
                new RequestBodyCheck(),
                new ResponseCheck(),
                new OperationFeatureCheck(),
            ]),
        ];
    }

    /** A server generated without API classes or contract tests only emits models, so operations are irrelevant. */
    private static function generatesOperations(GeneratorConfig $config): bool
    {
        return $config->generationTarget !== GenerationTarget::Server
            || $config->apiNamespace !== ''
            || $config->apiOutputDir !== ''
            || $config->generateContractTests;
    }
}

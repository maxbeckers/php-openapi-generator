<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class ValidationStrategyCheck implements ConfigCheck
{
    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        if (!$this->hasValidationFlags($config)) {
            return;
        }
        if ($config->validationStrategy === ValidationStrategy::None) {
            $reporter->report(
                'config.validation-disabled',
                '/validationStrategy',
                'Runtime validation flags have no effect with strategy None.',
                'Select a validation strategy or disable the flags.',
            );
        }
        if ($config->validationStrategy === ValidationStrategy::LaravelValidation && !$this->isLaravelServer($config)) {
            $reporter->report(
                'config.validation-incompatible',
                '/validationStrategy',
                'Laravel runtime validation is only wired into Laravel server controllers.',
                'Select a compatible strategy or Laravel server target.',
                $config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15,
            );
        }
    }

    private function hasValidationFlags(GeneratorConfig $config): bool
    {
        return $config->validateServerRequest || $config->validateServerResponse
            || $config->validateClientRequest || $config->validateClientResponse;
    }

    private function isLaravelServer(GeneratorConfig $config): bool
    {
        return $config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Laravel;
    }
}

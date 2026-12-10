<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class TargetMappingCheck implements ConfigCheck
{
    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        if ($config->generateFromArray && $config->generateToArray) {
            return;
        }
        if ($config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15) {
            $reporter->error(
                'config.psr15-mapping',
                '/generateFromArray',
                'PSR-15 request and response mapping requires generated DTO hydration and serialization helpers.',
                'Enable generateFromArray and generateToArray.',
            );
        }
        if ($config->generationTarget === GenerationTarget::Client) {
            $reporter->report(
                'config.client-mapping',
                '/generateFromArray',
                'Client mapping requires DTO hydration and serialization helpers.',
                'Enable generateFromArray and generateToArray.',
            );
        }
    }
}

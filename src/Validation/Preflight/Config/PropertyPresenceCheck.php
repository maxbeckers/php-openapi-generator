<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class PropertyPresenceCheck implements ConfigCheck
{
    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        if ($config->propertyPresenceMode !== PropertyPresenceMode::Sentinel) {
            return;
        }
        if (!$config->generateConstructor || !$config->generateFromArray || !$config->generateToArray) {
            $reporter->error(
                'config.property-presence-mapping',
                '/propertyPresenceMode',
                'Sentinel property presence requires generated constructors, hydration and serialization helpers.',
                'Enable generateConstructor, generateFromArray and generateToArray, or use PropertyPresenceMode::Null.',
            );
        }
        if ($config->validationStrategy === ValidationStrategy::SymfonyConstraints) {
            $reporter->error(
                'config.property-presence-validation',
                '/propertyPresenceMode',
                'Sentinel property presence is not supported with Symfony property constraints.',
                'Use NativeMethod validation or disable generated Symfony constraints.',
            );
        }
    }
}

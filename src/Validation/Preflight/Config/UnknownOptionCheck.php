<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use ReflectionProperty;

final class UnknownOptionCheck implements ConfigCheck
{
    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        foreach (array_keys(get_object_vars($config)) as $option) {
            if (!(new ReflectionProperty($config, $option))->isDefault()) {
                $reporter->report(
                    'config.unknown-option',
                    '/' . $option,
                    'Unknown dynamic configuration property.',
                    'Correct the option name; dynamic properties are ignored by the generator.',
                );
            }
        }
    }
}

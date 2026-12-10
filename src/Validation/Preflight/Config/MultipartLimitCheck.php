<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class MultipartLimitCheck implements ConfigCheck
{
    private const LIMIT_OPTIONS = ['symfonyRawMultipartMaxBytes', 'symfonyRawMultipartMaxFileBytes'];

    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        foreach (self::LIMIT_OPTIONS as $option) {
            if ($config->$option <= 0 || $config->$option >= PHP_INT_MAX) {
                $reporter->error(
                    'config.invalid',
                    '/' . $option,
                    'Raw multipart limits must be positive and below PHP_INT_MAX.',
                    'Choose a positive byte limit.',
                );
            }
        }
    }
}

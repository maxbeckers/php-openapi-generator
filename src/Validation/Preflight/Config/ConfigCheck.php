<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

interface ConfigCheck
{
    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void;
}

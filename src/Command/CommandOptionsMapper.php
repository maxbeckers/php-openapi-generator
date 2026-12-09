<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Command;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use Symfony\Component\Console\Input\InputInterface;

final class CommandOptionsMapper
{
    public function apply(GeneratorConfig $config, InputInterface $input): ?string
    {
        $targetOption = $input->getOption('target');
        if ($targetOption !== null) {
            $target = GenerationTarget::tryFrom($targetOption);
            if ($target === null) {
                return 'Invalid --target value "' . $targetOption . '". Expected: server or client.';
            }
            $config->setGenerationTarget($target);
        }

        $httpClientOption = $input->getOption('http-client');
        if ($httpClientOption !== null) {
            $adapter = HttpClientAdapter::tryFrom($httpClientOption);
            if ($adapter === null) {
                return 'Invalid --http-client value "' . $httpClientOption . '". Expected: symfony, guzzle, or psr18.';
            }
            $config->setHttpClient($adapter);
        }

        $frameworkOption = $input->getOption('framework');
        if ($frameworkOption !== null) {
            $framework = FrameworkTarget::tryFrom($frameworkOption);
            if ($framework === null) {
                return 'Invalid --framework value "' . $frameworkOption . '". Expected: none, symfony, laravel, or psr15.';
            }
            $config->setFrameworkTarget($framework);
        }

        if ($input->getOption('strict')) {
            $config->strictSpecValidation = true;
        }

        return null;
    }
}

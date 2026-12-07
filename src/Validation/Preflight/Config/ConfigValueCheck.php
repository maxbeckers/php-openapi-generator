<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class ConfigValueCheck implements ConfigCheck
{
    private const MINIMUM_PHP_VERSION = '8.2';
    private const PHP_VERSION_PATTERN = '/^\d+\.\d+(?:\.\d+)?(?:[-+].*)?$/';
    private const NAMESPACE_PATTERN = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/';
    private const HINTS = [
        'phpVersion' => 'Select PHP 8.2 or newer using a major.minor[.patch] version.',
        'outputDir' => 'Choose a non-empty output directory.',
        'contractTestOutputDir' => 'Choose a non-empty output directory for contract tests.',
        'contractTestNamespace' => 'Use a valid PHP namespace for contract tests.',
    ];
    private const DEFAULT_HINT = 'Use a valid PHP namespace.';

    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        foreach ($this->validity($config) as $option => $valid) {
            if (!$valid) {
                $reporter->report(
                    'config.invalid',
                    '/' . $option,
                    'Invalid generator configuration value.',
                    self::HINTS[$option] ?? self::DEFAULT_HINT,
                );
            }
        }
    }

    /** @return array<string, bool> */
    private function validity(GeneratorConfig $config): array
    {
        $contractTests = $config->generateContractTests;

        return [
            'phpVersion' => $this->isSupportedPhpVersion($config->phpVersion),
            'outputDir' => trim($config->outputDir) !== '',
            'modelNamespace' => $this->isNamespace($config->modelNamespace),
            'apiNamespace' => $config->apiNamespace === '' || $this->isNamespace($config->apiNamespace),
            'contractTestOutputDir' => !$contractTests || trim($config->contractTestOutputDir) !== '',
            'contractTestNamespace' => !$contractTests || $this->isNamespace($config->contractTestNamespace),
        ];
    }

    private function isSupportedPhpVersion(string $version): bool
    {
        return preg_match(self::PHP_VERSION_PATTERN, $version) === 1
            && version_compare($version, self::MINIMUM_PHP_VERSION, '>=');
    }

    private function isNamespace(string $namespace): bool
    {
        return preg_match(self::NAMESPACE_PATTERN, $namespace) === 1;
    }
}

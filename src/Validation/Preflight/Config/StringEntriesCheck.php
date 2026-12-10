<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class StringEntriesCheck implements ConfigCheck
{
    private const STRING_LIST_OPTIONS = [
        'includeTags', 'excludeTags', 'includeOperationIds', 'excludeOperationIds', 'includePaths', 'excludePaths', 'typeMapping',
    ];

    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        foreach (self::STRING_LIST_OPTIONS as $option) {
            $this->checkEntries($config->$option, $option, $reporter);
        }
    }

    /** @param array<mixed> $values configuration files may contain non-string entries at runtime */
    private function checkEntries(array $values, string $option, DiagnosticReporter $reporter): void
    {
        foreach ($values as $key => $value) {
            if (!is_string($value)) {
                $reporter->error(
                    'config.type',
                    Diagnostic::append('/' . $option, (string) $key),
                    'Expected a string configuration entry.',
                    'Use strings for filters and type mappings.',
                );
            }
        }
    }
}

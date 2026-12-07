<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;

/**
 * The PSR-15 router cannot distinguish path templates that differ only in placeholder names.
 */
final class RouteAmbiguityCheck implements SpecCheck
{
    private const PLACEHOLDER_PATTERN = '/\{[^{}]+\}/';

    public function check(SpecValidationContext $context): void
    {
        $config = $context->config;
        if ($config->generationTarget !== GenerationTarget::Server || $config->frameworkTarget !== FrameworkTarget::Psr15) {
            return;
        }
        /** @var array<string, array{path: string, methods: list<string>}> $routes */
        $routes = [];
        foreach ($context->spec->paths as $path => $item) {
            $normalizedPath = preg_replace(self::PLACEHOLDER_PATTERN, '{}', $path);
            if ($normalizedPath === null) {
                continue;
            }
            $methods = array_map('strtoupper', array_keys($item->getOperations()));
            $known = $routes[$normalizedPath] ?? null;
            if ($known !== null && $known['path'] !== $path && array_intersect($known['methods'], $methods) !== []) {
                $context->reporter->report(
                    'route.ambiguous',
                    Diagnostic::append('/paths', $path),
                    'Paths have indistinguishable templates: ' . $known['path'] . ' and ' . $path . '.',
                    'Use distinct path templates or assign each template a distinct HTTP method.',
                    true,
                );
            }
            $routes[$normalizedPath] = [
                'path' => $path,
                'methods' => array_values(array_unique([...($known['methods'] ?? []), ...$methods])),
            ];
        }
    }
}

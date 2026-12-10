<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\ApiGroupContext;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

readonly class Psr15ServerGenerator
{
    public function __construct(private GeneratorConfig $config, private TemplateEngine $templates)
    {
    }

    /**
     * @param list<ApiGroupContext> $groups
     */
    public function generate(array $groups): string
    {
        $routes = [];
        foreach ($groups as $groupIndex => $group) {
            foreach ($group->operations as $operationIndex => $operation) {
                preg_match_all('/\{([^{}]+)\}/', $operation->identity->path, $matches, PREG_OFFSET_CAPTURE);
                $offset = 0;
                $pattern = '';
                $names = [];
                $multiSegment = $operation->parameters->multiSegmentRequirements();
                foreach ($matches[0] as $index => [$placeholder, $position]) {
                    $name = $matches[1][$index][0];
                    $pattern .= preg_quote(substr($operation->identity->path, $offset, $position - $offset), '~')
                        . (isset($multiSegment[$name]) ? '(' . $multiSegment[$name] . ')' : '([^/]+)');
                    $names[] = $name;
                    $offset = $position + strlen($placeholder);
                }
                $pattern .= preg_quote(substr($operation->identity->path, $offset), '~');
                $template = preg_replace('/\{[^{}]+\}/', '{}', $operation->identity->path);
                $routes[] = [
                    'path' => $operation->identity->path,
                    'template' => $template ?? $operation->identity->path,
                    OpenApi::PATTERN => '~^' . $pattern . '$~D',
                    'names' => $names,
                    'method' => strtoupper($operation->identity->httpMethod),
                    'group' => $groupIndex,
                    'operation' => $operationIndex,
                    'literalLength' => strlen($operation->identity->path) - array_sum(array_map('strlen', array_column($matches[0], 0))),
                ];
            }
        }
        usort($routes, static fn (array $a, array $b): int => $b['literalLength'] <=> $a['literalLength']);
        $routeData = array_map(static fn (array $route): array => [
            'path' => $route['path'],
            'template' => $route['template'],
            OpenApi::PATTERN => $route[OpenApi::PATTERN],
            'names' => $route['names'],
            'method' => $route['method'],
            'id' => $route['group'] . '_' . $route['operation'],
        ], $routes);

        return $this->templates->render('server/psr15-router.php.twig', [
            'groups' => $groups,
            'routes' => $routeData,
            'hasMultiplePaths' => count(array_unique(array_column($routes, 'path'))) > 1,
            'config' => $this->config,
        ]);
    }
}

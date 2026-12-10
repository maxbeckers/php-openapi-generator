<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Generator\Context\SecuritySchemeContext;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Operation;

readonly class SecurityResolver
{
    public function __construct(private NamingStrategy $naming)
    {
    }

    /**
     * @param array<array<string, string[]>>|null $globalSecurity
     * @param array<string, SecuritySchemeContext> $schemes
     *
     * @return list<list<string>>|null
     */
    public function resolve(Operation $operation, ?array $globalSecurity, array $schemes): ?array
    {
        $requirements = $operation->security ?? $globalSecurity ?? [];
        $alternatives = [];
        foreach ($requirements as $requirement) {
            $names = array_map('strval', array_keys($requirement));
            foreach ($names as $name) {
                if (!isset($schemes[$name])) {
                    continue 2;
                }
            }
            $alternatives[] = $names;
        }

        return $alternatives === [] ? null : $alternatives;
    }

    /** @return array<string, SecuritySchemeContext> */
    public function buildSchemes(Components $components): array
    {
        $schemes = [];
        foreach ($components->securitySchemes as $name => $scheme) {
            $name = (string) $name;
            $propertyName = lcfirst($this->naming->className($name));
            $httpScheme = strtolower((string) $scheme->scheme);
            $context = match (true) {
                $scheme->type === 'http' && $httpScheme === 'basic' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_BASIC, description: $scheme->description),
                $scheme->type === 'http' && $httpScheme === 'bearer',
                $scheme->type === 'oauth2',
                $scheme->type === 'openIdConnect' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_BEARER, description: $scheme->description),
                $scheme->type === 'http' && $httpScheme !== OpenApi::REF => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_HTTP, httpScheme: ucfirst($httpScheme), description: $scheme->description),
                $scheme->type === 'apiKey' && in_array($scheme->in, ['header', 'query', 'cookie'], true) && (string) $scheme->name !== OpenApi::REF => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_API_KEY, in: $scheme->in, parameterName: $scheme->name, description: $scheme->description),
                default => null,
            };
            if ($context !== null) {
                $schemes[$name] = $context;
            }
        }

        return $schemes;
    }
}

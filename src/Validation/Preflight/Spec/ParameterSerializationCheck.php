<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\ParameterSchemaRules;

/**
 * Checks that a parameter's style/explode/schema combination has a generated serializer.
 */
final readonly class ParameterSerializationCheck
{
    private const DELIMITED_STYLES = ['spaceDelimited', 'pipeDelimited'];
    private const FORM_STYLE_LOCATIONS = ['query', 'cookie'];

    public function __construct(private ParameterSchemaRules $schemaRules)
    {
    }

    public static function style(Parameter $parameter): string
    {
        return $parameter->style ?? (in_array($parameter->in, self::FORM_STYLE_LOCATIONS, true) ? 'form' : 'simple');
    }

    public static function explode(Parameter $parameter, string $style): bool
    {
        return $parameter->explode ?? ($style === 'form');
    }

    /** @param array<string, mixed> $schema */
    public function check(Parameter $parameter, array $schema, string $pointer, SpecValidationContext $context): void
    {
        if ($parameter->allowReserved && $parameter->in !== 'query') {
            $context->reporter->report(
                'parameter.serialization',
                $pointer . '/allowReserved',
                'allowReserved is supported only for query parameters.',
                'Remove allowReserved or move the parameter to the query.',
                true,
            );
        }
        $shape = ParameterShape::of($schema);
        if (!$this->isSupported($parameter, $schema, $shape, $context->componentSchemas)) {
            $style = self::style($parameter);
            $context->reporter->report(
                'parameter.serialization',
                $pointer,
                sprintf(
                    'Unsupported parameter serialization for %s parameter "%s" (style=%s, explode=%s, schema=%s).',
                    $parameter->in,
                    $parameter->name,
                    $style,
                    self::explode($parameter, $style) ? 'true' : 'false',
                    $shape->label(),
                ),
                'Use query form scalars, arrays, or flat objects; non-exploded spaceDelimited/pipeDelimited arrays; flat-object deepObject; simple scalar path/header parameters; or form scalar and non-exploded array cookies.',
                true,
            );
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    private function isSupported(Parameter $parameter, array $schema, ParameterShape $shape, array $componentSchemas): bool
    {
        $style = self::style($parameter);
        $explode = self::explode($parameter, $style);
        $scalarArray = !$shape->isArray || $this->schemaRules->isScalarParameterSchema(
            is_array($schema[OpenApi::ITEMS] ?? null) ? $schema[OpenApi::ITEMS] : [],
            $componentSchemas,
        );

        return match ($parameter->in) {
            'query' => $style === 'deepObject'
                ? $this->supportsDeepObject($parameter, $schema, $shape, $explode, $componentSchemas)
                : ($shape->isObject
                    ? $this->supportsQueryObject($parameter, $schema, $style, $explode, $componentSchemas)
                : ($shape->isArray
                    ? $scalarArray && ($style === 'form' || (in_array($style, self::DELIMITED_STYLES, true) && !$explode))
                    : $style === 'form')),
            'path' => $style === 'simple' && !$shape->isObject && !$shape->isArray && !$parameter->allowReserved,
            'header' => $style === 'simple' && !$shape->isObject && $scalarArray && !$parameter->allowReserved,
            'cookie' => $style === 'form' && !$shape->isObject && $scalarArray && (!$shape->isArray || !$explode) && !$parameter->allowReserved,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    private function supportsQueryObject(Parameter $parameter, array $schema, string $style, bool $explode, array $componentSchemas): bool
    {
        if (!$explode) {
            return false;
        }
        $isFlatObject = $this->schemaRules->hasFlatObjectProperties($schema, $componentSchemas);
        if ($style === 'form') {
            return $isFlatObject
                || (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_STRING
                    && $this->schemaRules->supportsStringQueryMap($schema));
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    private function supportsDeepObject(
        Parameter $parameter,
        array $schema,
        ParameterShape $shape,
        bool $explode,
        array $componentSchemas,
    ): bool {
        if (!$explode || $parameter->allowReserved) {
            return false;
        }
        if (array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $schema)
            && ($schema[OpenApi::PROPERTIES] ?? []) === []
        ) {
            return !$parameter->required
                && $parameter->schema?->ref === null
                && $this->schemaRules->supportsStringQueryMap($schema);
        }

        return $this->schemaRules->supportsDeepObjectSchema($schema, $componentSchemas)
            || (!$shape->isObject && !$shape->isArray && !$parameter->required
                && $parameter->schema?->ref === null
                && $this->schemaRules->supportsStringQueryMap($schema));
    }
}

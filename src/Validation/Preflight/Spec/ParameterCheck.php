<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\ParameterSchemaRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks parameter declarations, path placeholders and exploded query-object field collisions.
 */
final class ParameterCheck implements OperationCheck
{
    private const LOCATIONS = ['path', 'query', 'header', 'cookie'];
    private const MULTI_SEGMENT_EXTENSION = 'x-multi-segment';
    private const PLACEHOLDER_PATTERN = '/\{([^}]+)}/';

    private readonly ParameterSchemaRules $schemaRules;
    private readonly ParameterSerializationCheck $serialization;
    /** @var array<string, array<string, true>> */
    private array $declared = [];
    /** @var array<string, list<int|string>> */
    private array $explodedObjectFields = [];

    public function __construct()
    {
        $this->schemaRules = new ParameterSchemaRules();
        $this->serialization = new ParameterSerializationCheck($this->schemaRules);
    }

    public function check(OperationScope $scope, SpecValidationContext $context): void
    {
        $this->declared = [];
        $this->explodedObjectFields = [];
        foreach ($scope->operation->parameters as $index => $parameter) {
            if ($parameter->in === 'header' && $parameter->name === '') {
                continue;
            }
            $this->checkParameter($parameter, $this->parameterPointer($scope, $index, $parameter, $context), $scope, $context);
        }
        $this->checkExplodedQueryFields($context);
        $this->checkPathPlaceholders($scope, $context);
    }

    private function checkParameter(Parameter $parameter, string $pointer, OperationScope $scope, SpecValidationContext $context): void
    {
        $context->checkFeatures($context->nodeAt($pointer), $pointer);
        $schema = $context->nodeAt($pointer . '/schema');
        $resolvedSchema = $this->schemaRules->resolveParameterSchema($schema, $context->componentSchemas);
        $this->checkMultiSegment($parameter, $resolvedSchema, $pointer, $scope->path, $context);
        $this->collectExplodedObjectFields($parameter, $resolvedSchema, $pointer, $context);
        $this->checkTypeUnion($schema, $pointer, $context);
        $this->checkDeclaration($parameter, $pointer, $context);
        $this->serialization->check($parameter, $resolvedSchema, $pointer, $context);
        if ($parameter->in === 'path' && !$parameter->required) {
            $context->reporter->report('parameter.path-required', $pointer . '/required', 'Path parameters must be required.', 'Set required to true.');
        }
    }

    /** The pointer of the raw declaration; operation-level declarations override path-level ones. */
    private function parameterPointer(OperationScope $scope, int|string $index, Parameter $parameter, SpecValidationContext $context): string
    {
        $pointer = $scope->pointer . '/parameters/' . $index;
        $declarations = [
            [$context->raw[OpenApi::PATHS][$scope->path][OpenApi::PARAMETERS] ?? [], Diagnostic::append('/paths', $scope->path) . '/parameters'],
            [$scope->raw[OpenApi::PARAMETERS] ?? [], $scope->pointer . '/parameters'],
        ];
        foreach ($declarations as [$rawParameters, $base]) {
            foreach ($rawParameters as $rawIndex => $rawParameter) {
                $candidatePointer = RawNode::referencePointer($rawParameter, $base . '/' . $rawIndex);
                $candidate = $context->nodeAt($candidatePointer);
                if (($candidate[OpenApi::NAME] ?? null) === $parameter->name && ($candidate[OpenApi::IN] ?? null) === $parameter->in) {
                    $pointer = $candidatePointer;
                }
            }
        }

        return $pointer;
    }

    /** @param array<string, mixed> $schema */
    private function checkMultiSegment(Parameter $parameter, array $schema, string $pointer, string $path, SpecValidationContext $context): void
    {
        if ($parameter->in !== 'path' || !array_key_exists(self::MULTI_SEGMENT_EXTENSION, $parameter->extensions)) {
            return;
        }
        $multiSegment = $parameter->extensions[self::MULTI_SEGMENT_EXTENSION];
        $suffix = strstr($path, '{' . $parameter->name . '}');
        $suffix = $suffix === false ? '' : substr($suffix, strlen($parameter->name) + 2);
        $isUnsupported = $multiSegment && (
            !$parameter->required
            || ($schema[OpenApi::TYPE] ?? null) !== 'string'
            || isset($schema[OpenApi::FORMAT])
            || str_contains($suffix, '{')
        );
        if (!is_bool($multiSegment) || $isUnsupported) {
            $context->reporter->report('parameter.serialization', $pointer . '/' . self::MULTI_SEGMENT_EXTENSION, 'Multi-segment parameters require a string path parameter with no subsequent path parameters.', 'Use a required, unformatted string path parameter followed only by literal path segments.', true);
        }
    }

    /** @param array<string, mixed> $schema */
    private function collectExplodedObjectFields(Parameter $parameter, array $schema, string $pointer, SpecValidationContext $context): void
    {
        $style = ParameterSerializationCheck::style($parameter);
        if ($parameter->in === 'query' && $style === 'form' && ParameterSerializationCheck::explode($parameter, $style)
            && $this->schemaRules->hasFlatObjectProperties($schema, $context->componentSchemas)
        ) {
            $this->explodedObjectFields[$pointer] = array_keys($schema[OpenApi::PROPERTIES]);
        }
    }

    /** @param array<string, mixed> $schema */
    private function checkTypeUnion(array $schema, string $pointer, SpecValidationContext $context): void
    {
        $types = $schema[OpenApi::TYPE] ?? null;
        if (!is_array($types)) {
            return;
        }
        $nonNullTypes = array_values(array_unique(array_diff($types, ['null'])));
        if (count($nonNullTypes) > 1 && (in_array('array', $nonNullTypes, true) || in_array('object', $nonNullTypes, true))) {
            $context->reporter->report(
                'feature.type-union',
                $pointer . '/schema/type',
                'Container and scalar unions cannot be distinguished reliably in HTTP parameter serialization.',
                'Use a single parameter representation or separate the values into distinct parameters.',
                true,
            );
        }
    }

    private function checkDeclaration(Parameter $parameter, string $pointer, SpecValidationContext $context): void
    {
        if (isset($this->declared[$parameter->in][$parameter->name])) {
            $context->reporter->report('name.parameter-collision', $pointer, 'The operation declares the parameter "' . $parameter->name . '" more than once in "' . $parameter->in . '".', 'Declare each parameter name and location only once.', true);
        }
        $this->declared[$parameter->in][$parameter->name] = true;
        if ($parameter->name === '' || !in_array($parameter->in, self::LOCATIONS, true)) {
            $context->reporter->report('parameter.invalid', $pointer, 'A parameter requires a name and a supported location.', 'Set name and in to path, query, header, or cookie.');
        }
    }

    private function checkExplodedQueryFields(SpecValidationContext $context): void
    {
        $ownedFields = [];
        foreach ($this->explodedObjectFields as $objectPointer => $fieldNames) {
            foreach ($fieldNames as $fieldName) {
                if (isset($this->declared['query'][$fieldName])) {
                    $context->reporter->report(
                        'parameter.query-field-collision',
                        $objectPointer,
                        sprintf('Exploded object query field "%s" collides with a declared query parameter.', (string) $fieldName),
                        'Rename the object property or the colliding query parameter.',
                        true,
                    );
                }
                if (isset($ownedFields[$fieldName])) {
                    $context->reporter->report(
                        'parameter.query-field-collision',
                        $objectPointer,
                        sprintf('Exploded object query parameters declare the same wire field "%s".', (string) $fieldName),
                        'Rename one of the colliding object properties.',
                        true,
                    );
                }
                $ownedFields[$fieldName] = true;
            }
        }
    }

    private function checkPathPlaceholders(OperationScope $scope, SpecValidationContext $context): void
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $scope->path, $placeholders);
        foreach ($placeholders[1] as $placeholder) {
            if (!isset($this->declared['path'][$placeholder])) {
                $context->reporter->report('parameter.path-missing', $scope->pointer . '/parameters', 'No path parameter declares "' . $placeholder . '".', 'Declare the parameter at path or operation level.');
            }
        }
    }
}

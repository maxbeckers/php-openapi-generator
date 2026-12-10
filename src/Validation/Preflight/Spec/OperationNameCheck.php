<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;

/**
 * Operation method names must not collide with each other or with helper methods of the generated classes.
 */
final class OperationNameCheck implements SpecCheck
{
    private const DEFAULT_TAG = 'Default';
    private const RESERVED_CLIENT_METHODS = [
        '__construct', 'serializeparametervalue', 'buildquerystring', 'decodeerrorpayload',
        'createapiexception', 'assertsuccessfulstatus', 'resolvesecurity', 'decodejsonresponse',
        'resolverequestmediatype', 'validatequerymap', 'encodemultisegmentpath',
        'validatenativerequestpayload', 'validatenativeresponsepayload',
        'validatesymfonyrequestpayload', 'validatesymfonyresponsepayload',
    ];
    private const RESERVED_CONTROLLER_METHOD = 'validatequerymap';
    private const RESERVED_RAW_MULTIPART_METHOD = 'withrawmultipart';
    private const RESERVED_TYPED_RESPONSE_METHODS = ['responsealternativemediatype', 'encoderesponsealternative'];

    public function check(SpecValidationContext $context): void
    {
        $groupNames = $this->apiGroupNames($context);
        $methods = [];
        foreach ($context->operations() as $scope) {
            $name = $this->methodName($scope, $context);
            $this->checkReserved($name, $scope->pointer . '/operationId', $context);
            $key = strtolower($groupNames[$scope->operation->tags[0] ?? self::DEFAULT_TAG]) . '::' . strtolower($name);
            if (isset($methods[$key])) {
                $context->reporter->report('name.operation-collision', $scope->pointer . '/operationId', 'Operations at ' . $methods[$key] . ' and ' . $scope->pointer . ' both normalize to PHP method "' . $name . '".', 'Choose a distinct operationId within the API group.', true);
            }
            $methods[$key] = $scope->pointer;
        }
    }

    /** @return array<string, string> */
    private function apiGroupNames(SpecValidationContext $context): array
    {
        $tags = [];
        foreach ($context->spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $tag = $operation->tags[0] ?? self::DEFAULT_TAG;
                $tags[$tag] = $tag;
            }
        }

        return $context->naming->apiGroupNames(array_values($tags));
    }

    private function methodName(OperationScope $scope, SpecValidationContext $context): string
    {
        $operationId = $scope->operation->operationId;

        return $operationId !== null
            ? lcfirst($context->naming->className($operationId))
            : $scope->method . $context->naming->className(str_replace(['/', '{', '}'], '_', $scope->path));
    }

    private function checkReserved(string $name, string $pointer, SpecValidationContext $context): void
    {
        $config = $context->config;
        $normalized = strtolower($name);
        if ($config->generationTarget === GenerationTarget::Client && in_array($normalized, self::RESERVED_CLIENT_METHODS, true)) {
            $context->reporter->report('name.reserved-method', $pointer, 'PHP method "' . $name . '" is reserved by the generated client.', 'Choose a different operationId.', true);
        }
        if ($this->isReservedByController($normalized, $config)) {
            $context->reporter->report('name.reserved-method', $pointer, 'PHP method "' . $name . '" is reserved by the generated controller.', 'Choose a different operationId.', true);
        }
    }

    private function isReservedByController(string $name, GeneratorConfig $config): bool
    {
        if ($config->generationTarget !== GenerationTarget::Server
            || !in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15], true)
        ) {
            return false;
        }
        $usesRawMultipart = in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
            && $config->symfonyRawMultipart;

        return $name === self::RESERVED_CONTROLLER_METHOD
            || ($usesRawMultipart && $name === self::RESERVED_RAW_MULTIPART_METHOD)
            || ($config->typedResponses && in_array($name, self::RESERVED_TYPED_RESPONSE_METHODS, true));
    }
}

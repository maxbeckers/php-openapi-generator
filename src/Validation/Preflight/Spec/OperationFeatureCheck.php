<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RequestBodyCheck;

/**
 * Checks the operation object and its request body for unsupported OpenAPI features.
 */
final class OperationFeatureCheck implements OperationCheck
{
    public function check(OperationScope $scope, SpecValidationContext $context): void
    {
        if ($scope->operation->requestBody !== null) {
            $bodyPointer = RequestBodyCheck::bodyPointer($scope);
            $context->checkFeatures($context->nodeAt($bodyPointer), $bodyPointer);
        }
        $context->checkFeatures($scope->raw, $scope->pointer);
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

interface OperationCheck
{
    public function check(OperationScope $scope, SpecValidationContext $context): void;
}

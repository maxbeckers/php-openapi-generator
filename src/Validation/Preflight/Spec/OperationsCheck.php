<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

/**
 * Runs every operation check for each operation of the document.
 */
final readonly class OperationsCheck implements SpecCheck
{
    /** @param list<OperationCheck> $checks */
    public function __construct(private array $checks)
    {
    }

    public function check(SpecValidationContext $context): void
    {
        foreach ($context->operations() as $scope) {
            foreach ($this->checks as $check) {
                $check->check($scope, $context);
            }
        }
    }
}

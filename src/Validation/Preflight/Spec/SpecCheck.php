<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

interface SpecCheck
{
    public function check(SpecValidationContext $context): void;
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

interface PhpExportable
{
    /** @return array<string, mixed> */
    public function toArray(): array;
}

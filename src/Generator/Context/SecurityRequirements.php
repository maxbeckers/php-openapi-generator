<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class SecurityRequirements
{
    /**
     * @param list<list<string>>|null $alternatives null means no authentication is required
     */
    public function __construct(public ?array $alternatives)
    {
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

class PropertyPluginData
{
    /**
     * @param list<string> $extraAttributes
     */
    public function __construct(
        public array $extraAttributes = [],
        public ?string $extraCode = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

final readonly class StructureNodeRule
{
    /**
     * @param list<string> $strings
     * @param list<string> $booleans
     * @param array<string, string> $objects
     * @param array<string, string> $maps
     * @param array<string, string> $lists
     * @param list<string> $stringLists
     */
    public function __construct(
        public array $strings = [],
        public array $booleans = [],
        public array $objects = [],
        public array $maps = [],
        public array $lists = [],
        public array $stringLists = [],
    ) {
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Spec;

class Tag
{
    public string $name = '';
    public ?string $description = null;
    public ?string $parent = null;
    public ?string $kind = null;
    /** @var array<string, mixed> */
    public array $extensions = [];
}

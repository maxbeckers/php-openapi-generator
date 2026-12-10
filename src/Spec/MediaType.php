<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Spec;

class MediaType
{
    public ?Schema $schema = null;
    /** @var array<string, array<string, mixed>> */
    public array $encoding = [];
    /** @var array<string, mixed> */
    public array $extensions = [];
}

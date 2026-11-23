<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

enum PropertyPresenceMode: string
{
    case Null = 'null';
    case Sentinel = 'sentinel';
}

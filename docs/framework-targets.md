# Framework Targets

`GenerationTarget::Server` always generates API contracts from your OpenAPI operations, then adds optional framework glue based on `FrameworkTarget`.

## Overview

| Target | Generated API Contract | Generated Controller Glue | Generated Route Helper | Best Fit |
|---|---|---|---|---|
| `FrameworkTarget::None` | `*ApiInterface` | No | No | Plain PHP, custom stacks, PSR-based frameworks |
| `FrameworkTarget::Symfony` | `*ApiInterface` | Yes (`#[Route]` actions) | No | Symfony apps |
| `FrameworkTarget::Laravel` | `*ApiInterface` | Yes (request/response actions) | Yes (`*ApiRoutes`) | Laravel apps |
| `FrameworkTarget::Psr15` | `*ApiInterface` | PSR-15 `Psr15Router` | Built-in router | PSR-7/PSR-15 applications |

All targets generate typed models and enums. See [readonly models](./readonly-classes.md).

## Common Configuration

```php
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Symfony; // none|symfony|laravel|psr15
```

## Detailed Guides

- [Plain PHP (`FrameworkTarget::None`)](./framework-targets/plain-php.md)
- [Symfony Target](./framework-targets/symfony.md)
- [Laravel Target](./framework-targets/laravel.md)
- [PSR-15 Target](./framework-targets/psr15.md)

# Plain PHP target

`FrameworkTarget::None` generates typed models and `*ApiInterface` contracts
without HTTP routing or framework-specific controllers.

```php
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::None;
```

Implement the generated interfaces and connect them to your own router.
Your application is responsible for parsing requests, validation, authentication
and formatting responses. Generated models provide `fromArray()` and `toArray()`
by default; see [validation](../validation.md) for available validation options.

For generated HTTP handling, choose a [framework target](../framework-targets.md)
or the [PSR-15 router](./psr15.md).

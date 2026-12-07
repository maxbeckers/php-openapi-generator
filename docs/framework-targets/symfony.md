# Symfony target

`FrameworkTarget::Symfony` generates models, `*ApiInterface` contracts and
abstract `*ApiController` classes with route attributes. Extend the generated
controller and implement its operation methods; register the concrete controller
as a service and ensure Symfony discovers its routes.

```php
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Symfony;
```

Generated actions map parameters and request bodies to PHP types. Invalid or
missing inputs produce HTTP 400; enabled request validation failures produce
HTTP 422. Response validation failures indicate a server error. Unimplemented
operation methods throw `BadMethodCallException`.

Use [typed responses](../quickstart-server.md#3-use-generated-code) to select
documented statuses, headers and supported response representations. Symfony
also supports streaming server-sent events with typed responses. Multipart
parsing requirements are described in the [server quickstart](../quickstart-server.md#3-use-generated-code).
Authentication and authorization remain the application's responsibility.

See [runtime dependencies](../runtime-dependencies.md) and the
`examples/petstore-server-symfony` example.

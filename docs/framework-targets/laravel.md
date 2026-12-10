# Laravel target

`FrameworkTarget::Laravel` generates models, `*ApiInterface` contracts,
abstract `*ApiController` classes and `*ApiRoutes` helpers. Extend the
generated controller and implement its operation methods.

```php
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Laravel;
```

Register the concrete controller in `routes/api.php`:

```php
use App\Api\PetsApiRoutes;
use App\Http\Controllers\Api\PetController;

PetsApiRoutes::register(PetController::class);
```

Generated actions map parameters and request bodies to PHP types. Invalid or
missing inputs produce HTTP 400; enabled request validation failures produce
HTTP 422. Response validation failures indicate a server error. Unimplemented
operation methods throw `BadMethodCallException`.

Use [typed responses](../quickstart-server.md#3-use-generated-code) to select
documented statuses, headers and supported response representations. Event
streams are not supported. Multipart parsing requirements are described in the
[server quickstart](../quickstart-server.md#3-use-generated-code).
Authentication and authorization remain the application's responsibility.

See [runtime dependencies](../runtime-dependencies.md).

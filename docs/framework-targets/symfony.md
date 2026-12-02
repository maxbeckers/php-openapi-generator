# Symfony Target

**FrameworkTarget::Symfony** generates framework-aware code optimized for Symfony applications:

- Interface defining all API operations
- **Abstract controller** with `#[Route]` attributes
- Full HTTP request/response handling 
- Symfony's dependency injection integration


## What Gets Generated

```
generated/
├── Api/
│   ├── PetsApiInterface.php      ← Interface defining all operations
│   └── PetsApiController.php     ← Abstract controller with #[Route]
└── Model/
    ├── Pet.php                   ← Full-featured models with serialization
    ├── NewPet.php
    ├── PetStatus.php             ← Enums for type constraints
    └── ApiError.php
```

## The Abstract Controller

The generated controller integrates with Symfony's routing and DI:

```php
namespace App\Api;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use App\Model\NewPet;
use App\Model\Pet;

abstract class PetsApiController implements PetsApiInterface
{
    #[Route('/pets', methods: ['GET'])]
    public function listPetsAction(Request $request): JsonResponse
    {
        $result = $this->listPets(
            limit: $this->parseParameter($this->queryParameterValues($request, 'limit'), 'limit', 'int', false),
        );
        return new JsonResponse($result, 200);
    }

    #[Route('/pets', methods: ['POST'])]
    public function createPetAction(Request $request): JsonResponse
    {
        $body = $this->parseJsonRequestBody($request, static fn(array $data): NewPet => NewPet::fromRequestArray($data));
        $result = $this->createPet(
            body: $body,
        );
        return new JsonResponse($result->toResponseJsonValue(), 201);
    }

    // ... other operations

    // Abstract domain methods — you implement these
    abstract public function listPets(?int $limit): array;
    abstract public function createPet(NewPet $body): Pet;
    // ...
}
```

Generated actions convert path, query, header and cookie values to the declared
PHP types (`int`, `float`, `bool`, enums, `DateTimeImmutable` for `date` /
`date-time`, and arrays following the OpenAPI `style`/`explode` rules) through
the protected `parseParameter()` / `queryParameterValues()` helpers. Missing
required or invalid values throw a `BadRequestHttpException` (HTTP 400).
Supported optional `deepObject` string maps enforce their declared key, value
and entry-count bounds using `ext-mbstring`; malformed or duplicate entries are
rejected. When the raw query string is unavailable, the query bag must contain
string values, and duplicates cannot be detected after parsing.
JSON request bodies are read by the protected `parseJsonRequestBody()` helper.
Raw text and binary bodies are passed to domain methods as byte-preserving
strings after checking the declared `Content-Type`. Multipart object bodies
hydrate the same DTO contract from form fields and uploaded file contents; file
values are strings and multipart filenames are not passed separately. Numeric
and boolean multipart fields (including array elements) are converted to their
declared types; invalid values are rejected. Scalar arrays require the explicit
PHP-style bracketed multipart opt-in described in
[client generation](../client-generation.md); standard repeated field names
cannot be recovered from PHP's parsed form data. Supported open scalar object
fields are parsed as JSON with either compatible presence mode; Symfony
constraints cannot be combined with sentinel presence. Closed scalar object
fields require native validation and sentinel presence. Both shapes accept a
single-reference `allOf` wrapper. PHP
form parsing does not expose their individual content-type headers. Required
and optional JSON/multipart pairs can use distinct supported closed models;
the content type determines which DTO is passed to the domain method.
Required
`application/sdp` string and supported multipart object alternatives are
selected by incoming content type and passed as a string or DTO. Nullable
scalar JSON parts are supported under the explicit conditions in
[client generation](../client-generation.md), preserving null and enforcing required parts.
Missing
required bodies or multipart fields, failed uploads, invalid payloads or mismatched content types throw a
`BadRequestHttpException` (HTTP 400); optional bodies are passed as `null` when
the request has no content. With
`validateServerRequest` enabled, a DTO that fails validation throws an
`UnprocessableEntityHttpException` (HTTP 422) wrapping the original
`InvalidArgumentException`. Response validation failures stay an
`InvalidArgumentException` (HTTP 500) because they indicate a server bug.
Operations whose domain method is not overridden throw a
`BadMethodCallException`.
Union return types respond with the status code of the returned model. For a
single unambiguous string-valued text or binary success representation,
actions return the raw bytes with its declared content type. Declared response
headers and wildcard binary media ranges require typed responses. A wildcard
binary response must supply a concrete matching `Content-Type`. Typed responses
also support selected JSON model, JSON string, open-object, model-array and raw
alternatives, and exact JSON or bodyless errors, as described in the
[server quickstart](../quickstart-server.md#3-use-generated-code).
Event streams remain unsupported. Other scalar results are returned as JSON.

## Implementation Pattern

**Extend the abstract controller** and implement the domain methods:

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use App\Api\PetsApiController;
use App\Model\NewPet;
use App\Model\Pet;
use App\Repository\PetRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PetController extends PetsApiController
{
    public function __construct(private readonly PetRepository $repository)
    {
    }

    // Two implementation patterns available:

    // PATTERN 1: Implement domain method (simple case, 95% of operations)
    public function createPet(NewPet $body): Pet
    {
        return $this->repository->create($body->name, $body->tag);
    }

    public function listPets(?int $limit): array
    {
        return $this->repository->findAll($limit);
    }

    public function showPetById(string $petId): Pet
    {
        $pet = $this->repository->find((int) $petId);
        if ($pet === null) {
            throw new NotFoundHttpException("Pet $petId not found");
        }
        return $pet;
    }

    // PATTERN 2: Override *Action method for full HTTP control (edge case)
    #[\Override]
    public function upsertPetAction(Request $request): JsonResponse
    {
        // Custom logic with conditional status code
        $petId = (int) $request->attributes->get('petId');
        $body = NewPet::fromArray($request->toArray());
        $existing = $this->repository->find($petId);

        if ($existing !== null) {
            return new JsonResponse(
                $this->repository->update($existing, $body->tag)->toArray(),
                200 // Update
            );
        }

        return new JsonResponse(
            $this->repository->create($body->name, $body->tag)->toArray(),
            201 // Create
        );
    }

    // ... implement other domain methods ...

    public function deletePet(string $petId): void
    {
        $pet = $this->repository->find((int) $petId);
        if ($pet === null) {
            throw new NotFoundHttpException("Pet $petId not found");
        }
        $this->repository->delete($pet);
    }
}
```

## Integration with Symfony

### Automatic Route Registration

Routes are registered via `#[Route]` attributes. Just ensure your controller is discoverable:

**config/services.yaml:**
```yaml
services:
  App\Controller\:
    resource: '../src/Controller'
    tags: ['controller.service_arguments']
```

### Dependency Injection

Use Symfony's constructor injection for repositories and services:

```php
final class PetController extends PetsApiController
{
    public function __construct(
        private readonly PetRepository $repository,
        private readonly Logger $logger,
        private readonly EventDispatcher $events,
    ) {}
}
```

### Error Handling

Return appropriate HTTP exceptions for error cases:

```php
use Symfony\Component\HttpKernel\Exception\{
    BadRequestHttpException,
    NotFoundHttpException,
    UnprocessableEntityHttpException,
};

public function createPet(NewPet $body): Pet
{
    if (empty($body->name)) {
        throw new BadRequestHttpException('Name is required');
    }

    if ($this->repository->nameExists($body->name)) {
        throw new UnprocessableEntityHttpException('Pet name already exists');
    }

    return $this->repository->create($body->name, $body->tag);
}
```

### Custom Response Headers

Override the `*Action` method for custom headers:

```php
#[\Override]
public function listPetsAction(Request $request): JsonResponse
{
    $result = $this->listPets(
        limit: $this->parseParameter($this->queryParameterValues($request, 'limit'), 'limit', 'int', false),
    );
    $response = new JsonResponse($result, 200);
    $response->headers->set('X-Total-Count', count($result));
    $response->headers->set('Cache-Control', 'max-age=3600');
    return $response;
}
```

## Best Practices

1. **Use constructor injection** for dependencies (repositories, services, loggers)
2. **Implement domain methods** (the 95% case) to keep code focused
3. **Override `*Action` methods** only when HTTP behavior conflicts with OpenAPI spec
4. **Throw HTTP exceptions** (`NotFoundHttpException`, `BadRequestHttpException`, etc.)
5. **Keep domain logic testable** — test domain methods independently from HTTP
6. **Use Symfony's event system** for cross-cutting concerns (logging, auditing, etc.)

## Testing

```php
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class PetControllerTest extends WebTestCase
{
    public function testListPets(): void
    {
        $client = static::createClient();
        $client->request('GET', '/pets?limit=10');

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testCreatePetWithoutName(): void
    {
        $client = static::createClient();
        $client->request('POST', '/pets', [], [], ['CONTENT_TYPE' => 'application/json'], 
            json_encode(['tag' => 'fluffy']));

        $this->assertResponseStatusCodeSame(400);
    }
}
```

## See Also

- [Framework Targets Overview](../framework-targets.md)
- [Plain PHP (None Target)](./plain-php.md)
- [Laravel Target](./laravel.md)
- [Symfony Documentation](https://symfony.com/doc/current/controller.html)

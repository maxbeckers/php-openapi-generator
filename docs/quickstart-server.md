# Server Quickstart

This is the fastest path from OpenAPI file to framework-ready server code.

## Goal

Generate typed models plus server API contracts/glue, then implement your business logic in generated interfaces.

## 1) Minimal config

```php
<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;

$config = new GeneratorConfig();
$config->specFile = 'openapi.yaml';
$config->outputDir = 'generated';

$config->modelNamespace = 'App\\Model';
$config->modelOutputDir = 'Model';

$config->apiNamespace = 'App\\Api';
$config->apiOutputDir = 'Api';

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Symfony; // or FrameworkTarget::Laravel

return $config;
```

## 2) Generate

```bash
vendor/bin/openapi-gen
```

## 3) Use generated code

- Implement generated `*ApiInterface` methods.
- Keep generated controllers/routes as transport glue.
- Regenerate whenever `openapi.yaml` changes.

For string path parameters marked `x-multi-segment: true`, generated Symfony,
Laravel and PSR-15 routes match slash-separated segments. Place such parameters
last or before a literal suffix, and order overlapping framework routes so
that more specific routes take precedence.

For operations with multiple successful status variants, set
`$config->typedResponses = true`. Handler methods then return the generated
`ApiResponse` wrapper, allowing the implementation to choose a documented
status and response headers alongside its typed body:

```php
use App\Api\ApiResponse;
use App\Model\Pet;

public function createPet(NewPet $body): ApiResponse
{
    $pet = $this->pets->create($body);

    return new ApiResponse(201, $pet, ['Location' => '/pets/' . $pet->id]);
}
```

An explicitly documented bodyless `304 Not Modified` may also be returned as
`new ApiResponse(304, null, $headers)`. For an exact 4xx or 5xx response with
one unconstrained text or binary string representation, return its bytes as
`new ApiResponse(500, 'Service unavailable', $headers)`. The adapter supplies the
declared content type if absent and rejects conflicting content types and
non-string bodies. An exact 4xx or 5xx response may instead declare both a
referenced JSON object model and an unconstrained text or binary string.
Return the matching model or string and supply an explicit `Content-Type`
header selecting the representation; missing, ambiguous or mismatched types
are rejected. JSON error models undergo response validation when enabled.
Two distinct referenced JSON error models, or a single referenced JSON error
model, are also supported for exact 4xx/5xx statuses. Supply the declared
`Content-Type` and the corresponding model; response validation applies.
Exact bodyless 4xx/5xx responses accept a null body and preserve headers.
Other error response shapes are not accepted as typed response variants.

Typed success responses may select a declared media type with `Content-Type`
when the representations are supported referenced JSON models (including
arrays), inline unions of object model references, an open JSON object,
unconstrained JSON strings, or raw strings,
including multiple concrete raw media types.
The adapter verifies the body against the selected representation and preserves
raw bytes. Open JSON objects use `stdClass`, including for empty objects.
These alternatives require `generateToArray` and normally a single body-bearing
success status. Multiple body-bearing success statuses are supported when
each offers one or more unconstrained string representations, in any combination
of JSON, text and binary media types. A single representation's content type
is supplied if omitted; alternatives require an explicit content type.
Status-specific responses may also combine a single non-nullable referenced
JSON object model per model status with string representations on other statuses.
Streaming responses and unsupported schema constraints remain outside this contract.

For a single JSON representation on an exact success status, generated servers supply
its declared media type for the selected status when omitted and typed servers
reject conflicting content types. For a single non-nullable referenced JSON
object response, typed servers also require the model declared for that status.
Nonstandard JSON media types without a `+json` suffix require an
explicit `$config->jsonResponseMediaTypes` entry.

For a single wildcard success representation with an unconstrained
`string`/`binary` schema, typed responses must supply a concrete `Content-Type`
matching the declared media range. The body is returned as unchanged bytes,
even for a JSON content type. Wildcard responses remain unavailable without
typed responses because the media type cannot be selected.

This setting changes generated method signatures only when enabled. The server
adapter rejects undocumented success statuses and bodies on responses declared
without content.

## Framework notes

- `FrameworkTarget::None`: contracts only (`*ApiInterface`)
- `FrameworkTarget::Symfony`: adds controller actions with route attributes
- `FrameworkTarget::Laravel`: adds controller actions and `*ApiRoutes` helper

See also: [Framework Targets](./framework-targets.md).

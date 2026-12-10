# Server Quickstart

Generate typed models and server contracts, then implement the API operations.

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
$config->frameworkTarget = FrameworkTarget::Symfony; // or None, Laravel, Psr15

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

For optional JSON scalar bodies, an omitted body is passed to the handler as
`null`. An explicit JSON `null` is accepted only when the scalar schema is
nullable; omission and explicit null both reach the handler as `null`. JSON
content without a schema uses a `mixed` body rather than requiring an array.

For multipart nullable scalars without declared part encoding, the optional
`assumeJsonMultipartNullableScalars` setting selects JSON parts for both null
and non-null values. Use it only when the client uses the same convention;
sentinel presence and native validation are required. Bounds and enums also
require request validation. Explicit part encodings are not overridden.
Referenced string enums also require `enumUnknownDefault` set to `Throw`, so
unknown values cannot be confused with null.
For supported nullable string-enum-or-object parts,
`assumeJsonMultipartNullableUnions = true` accepts JSON-encoded strings, objects
and nulls. The client and server must opt into this convention and enable
sentinel presence and native request validation. PSR-15 request-parsing
middleware must expose JSON multipart fields as strings in `getParsedBody()`.

For Symfony and Laravel multipart operations with a single-file-or-file-list
`anyOf`, scalar arrays, or supported bracketed objects, `symfonyRawMultipart = true`
enables raw parsing of repeated same-name parts. Scalar arrays also require
sentinel presence; explicit empty
lists are rejected because they cannot be distinguished from omission on this
wire format. Set `enable_post_data_reading=0` in the PHP SAPI; otherwise PHP consumes
and collapses the parts before the controller receives them. This setting
affects all POST requests in that PHP process and may require application
changes for other form endpoints. The generated parser buffers the request,
uses temporary files, and defaults to 64 MiB total and 50 MiB per file; set
`symfonyRawMultipartMaxBytes` and `symfonyRawMultipartMaxFileBytes` to adjust
those limits. It allows at most 128 parts and 16 KiB of headers per part.
Its supported format requires quoted ASCII-safe field names, standard
`Content-Disposition` headers, and no part headers other than
`Content-Disposition` and `Content-Type`. Malformed or duplicate fields
are rejected. With sentinel presence, native request validation and strict
unknown-enum handling, supported distinct JSON and repeated-file multipart
models may include nested JSON references requiring exactly one of two fields.
PSR-15 parsers can instead expose repeated scalar values as lists, uploaded
files through `getUploadedFiles()`, and bracketed fields as nested parsed
objects; they do not use `symfonyRawMultipart` or buffer the raw request.
With `assumeBracketedMultipartObjects = true`, matching nullable SVG-shaped
objects use text `svg[model]` and `svg[reasoning][effort]` parts; null objects use
JSON `null` at `svg` or `svg[reasoning]`. Empty objects and unknown nested
fields are rejected, including for open schemas. The option also requires
sentinel presence, native request validation, strict enum handling, and DTO
array hydration/serialization. Both peers must use the same convention.
JSON arrays of primitive values are checked for array shape and item type
before the handler is called. Explicit object-typed JSON request models reject
array bodies instead of treating an empty array as an empty object.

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
Unsupported schema constraints remain outside this contract.

With Symfony and typed responses, supported `text/event-stream` success
responses accept an iterable of generated `ServerSentEvent` values. The
controller sends them incrementally. If a status also declares a supported
JSON or raw representation, supply `Content-Type` to select the stream.
Event text must be valid UTF-8. Other server targets do not support streaming.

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
- `FrameworkTarget::Psr15`: adds a PSR-15 router

See also: [Framework Targets](./framework-targets.md).

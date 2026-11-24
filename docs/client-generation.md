# Client Generation

Use `GenerationTarget::Client` to generate typed API client classes from `paths` plus DTO models from `components/schemas`.

This keeps API client generation in a PHP-native workflow: no npm-based generators required.

## What Gets Generated

For each API group, the generator creates:

- `*ApiClientInterface` for mocking and test seams
- `*ApiClient` concrete implementation
- referenced model classes/enums under your model output directory

Typical output:

```text
generated/
|- Api/
|  |- PetsApiClientInterface.php
|  `- PetsApiClient.php
`- Model/
   |- Pet.php
   |- NewPet.php
   `- ...
```

## Basic Configuration

```php
<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;

$config = new GeneratorConfig();

$config->specFile = 'openapi.yaml';
$config->outputDir = 'generated';
$config->generationTarget = GenerationTarget::Client;
$config->httpClient = HttpClientAdapter::SymfonyHttpClient;

$config->modelNamespace = 'App\\Model';
$config->apiNamespace = 'App\\Api';

return $config;
```

## Runtime Shape of Generated Clients

Generated client methods usually follow this flow:

1. Build URL from `baseUrl` (trailing slashes are trimmed) and URL-encoded path values.
2. Build the query string and body payload from typed inputs.
3. Advertise the operation's declared response media types with `Accept`, then execute with the selected adapter.
4. Decode JSON-compatible responses and map DTOs via `fromResponseArray()`; text and binary
   responses are returned as PHP strings containing the response bytes.

Shared behavior:

- nullable query parameters are omitted; booleans are sent as `true`/`false`,
  enums by their backing value
- array query parameters follow OpenAPI `style`/`explode`: `form` + explode
  (default, `tag=a&tag=b`), `form` without explode (`ids=1,2`),
  `spaceDelimited` (`a%20b`) and `pipeDelimited` (`a%7Cb`)
- the client query serializer also has a `deepObject` array branch; object
  parameter mapping and server-side deep-object parsing have not been verified
  as complete OpenAPI `deepObject` support
- header parameters are sent as request headers and cookie parameters are
  URL-encoded into the `Cookie` header
- JSON request DTOs are serialized with `toRequestArray()` and sent using the
  declared JSON media type (`application/json` or a `+json` media type)
- `text/*` and `application/octet-stream` request bodies use PHP strings
  directly; binary payloads are byte strings, not paths or open resources
- `multipart/form-data` accepts an object DTO: scalar fields are emitted as
  form fields, scalar arrays as repeated fields, and `format: binary` strings
  as file parts. File names default to the property name; per-part `contentType`
  metadata is honored. Null/omitted properties are skipped.
- multipart encoding uses in-memory byte strings and a generated boundary, so
  the generated client does not take ownership of caller streams or resources
- `application/json` and `application/*+json` responses are decoded as JSON;
  media type parameters and casing do not affect selection
- `text/*` responses and non-JSON binary media types are returned as
  byte-preserving PHP strings without transcoding; they are not streams or files
- multiple response media types are advertised together and the response
  `Content-Type` selects JSON versus raw-body decoding. Alternatives must
  declare the same schema.
- if a response omits `Content-Type`, decoding uses that status's declared
  representation when unambiguous; alternatives within the selected response
  require the header
- a request body declaring multiple media types is rejected with a blocking
  preflight diagnostic because the generated method has no content-type
  selector; unsupported representations and multipart encoding options are
  likewise rejected rather than sent with a misleading header
- `application/x-www-form-urlencoded`, nested multipart objects, custom file
  names, and non-`form` multipart styles are not currently generated
- array responses are mapped item by item
- `204`/no-content operations return `void`; if an operation mixes no-content
  and JSON success responses, the method returns `null` for the no-content status
- multiple 2xx responses with different models return a union type hydrated by
  status code
- if an operation declares no 2xx response, the `default` response describes
  the success payload
- non-2xx responses throw a `RuntimeException` identifying the operation and
  HTTP status code (see [Typed Error Responses](#typed-error-responses))
- invalid JSON, missing ambiguous `Content-Type` headers and unexpected JSON
  shapes throw an `UnexpectedValueException` identifying the operation
- server-sent events remain unsupported until a dedicated incremental API
  defines cancellation, failure and resource-lifetime behavior. Server targets
  continue to emit JSON and reject non-JSON response contracts during preflight.
- `format: date` / `format: date-time` parameters are typed
  `\DateTimeInterface` and sent as `Y-m-d` / RFC 3339

## Authentication

With `$config->generateSecuritySchemes = true` (default), `components.securitySchemes`
are applied to operations. An `ApiCredentials` class is generated next to the
clients, and clients whose operations are secured accept it as an optional
last constructor argument:

```php
$client = new PetsApiClient($httpClient, 'https://api.example.com', credentials: new ApiCredentials(
    bearerAuthToken: $token,        // http bearer, oauth2, openIdConnect: {scheme}Token
    basicAuthUsername: 'user',      // http basic: {scheme}Username / {scheme}Password
    basicAuthPassword: 'secret',
    apiKey: 'key',                  // apiKey (header, query or cookie): {scheme}
));
```

Operation-level `security` overrides the global requirement and `security: []`
disables authentication. For each request, the first requirement alternative
whose credentials are all set is applied; if none matches (or `{}` is listed),
the request is sent without credentials.

For the complete effective security requirements, including OAuth scopes and
anonymous alternatives, see [Operation Security Metadata](./configuration-reference.md#operation-security-metadata).
This metadata is independent of client credential generation.

## Typed Error Responses

With `$config->typedErrorResponses = true`, non-2xx responses throw
`{apiNamespace}\Exception\ApiException` (a `RuntimeException`) or a subclass
per documented status code, such as `NotFoundException` or
`UnprocessableEntityException` (`Http{code}Exception` for codes without a
standard reason phrase). The exception exposes `statusCode`, `operationId`,
`responseBody` and `payload`. When the error response documents a JSON model
(by exact code, `4XX`/`5XX` range or `default`), `payload` is the hydrated
model; otherwise it is the decoded JSON value, raw text/binary body, or `null`
for an empty body.

```php
try {
    $client->getPet('42');
} catch (NotFoundException $exception) {
    $problem = $exception->payload; // e.g. Problem model
}
```

## Typed Success Responses

Set `$config->typedResponses = true` to make generated client methods return
`ApiResponse<T>` instead of returning only the payload. This opt-in wrapper
preserves the successful HTTP status, response headers, and typed body; with
the default disabled, existing method signatures and return values are
unchanged.

```php
$response = $client->getPet('42');
$response->statusCode; // e.g. 200 or 201
$response->headers;    // header name => string or list<string>
$response->body;       // the generated Pet model
```

Successful no-content variants return an `ApiResponse<...>` with a `null`
body. Non-2xx responses continue to follow the normal error behavior, including
`typedErrorResponses` when enabled.

## Choosing an HTTP Adapter

- `HttpClientAdapter::SymfonyHttpClient`: default, compact code, great for Symfony ecosystems
- `HttpClientAdapter::Guzzle`: good if your stack already uses Guzzle middleware
- `HttpClientAdapter::Psr18`: framework-neutral and portable


See [HTTP Client Adapters](./http-client-adapters.md) for concrete adapter examples.

## Optional Validation Hooks

If enabled in config, generated clients can validate request and response DTOs around HTTP calls.

See [Validation Strategies](./validation.md).

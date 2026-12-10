# Client Generation

Use `GenerationTarget::Client` to generate typed API client classes from `paths` plus DTO models from `components/schemas`.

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

- `x-multi-segment: true` string path parameters preserve `/`
  separators while encoding each segment. Empty and `.` or `..` segments are
  rejected to avoid ambiguous or normalized paths. The parameter must be
  followed only by literal path segments. The extension does not alter query
  parameter encoding.
- nullable query parameters are omitted; booleans are sent as `true`/`false`,
  enums by their backing value
- array query parameters follow OpenAPI `style`/`explode`: `form` + explode
  (default, `tag=a&tag=b`), `form` without explode (`ids=1,2`),
  `spaceDelimited` (`a%20b`) and `pipeDelimited` (`a%7Cb`)
- `deepObject` supports flat scalar objects and optional inline string-to-string
  maps with constrained nonempty keys. Map key/value lengths and entry counts
  are checked even when payload validation is disabled; string lengths require
  `ext-mbstring`. An empty map emits no query pairs and is indistinguishable
  from omission. Nullable maps, required maps, and `allowReserved` maps are not
  supported by this map contract
- header parameters are sent as request headers and cookie parameters are
  URL-encoded into the `Cookie` header
- JSON request DTOs are serialized with `toRequestJsonValue()` and sent using the
  declared JSON media type (`application/json` or a `+json` media type).
  Read-only fields are omitted from nested generated DTOs and inherited
  properties as well as from the top-level DTO
- JSON serialization preserves empty generated DTOs as objects, including DTOs
  inside arrays. Untyped inline object values represented as PHP arrays may
  still lack enough information to distinguish an empty object from an array.
- JSON request bodies and response arrays support generated enum values,
  including boolean enums.
- `text/*` and `application/octet-stream` request bodies use PHP strings
  directly; binary payloads are byte strings, not paths or open resources
- `multipart/form-data` accepts an object DTO: scalar fields are emitted as
  form fields, scalar arrays as repeated fields, and `format: binary` strings
  as file parts. With native validation and sentinel presence, a non-nullable
  closed object part with scalar properties is sent as `application/json`.
  Supported object parts may also use a single-reference `allOf` wrapper.
  Open objects whose declared properties are all
  required non-nullable scalars are supported with either compatible presence mode when
  they have no composition, subclasses or additional-property schema, and
  constructor generation and array hydration/serialization are enabled.
  Their generated DTO exposes undeclared fields in `additionalProperties`
  (or a numbered suffix if that PHP name is already in use); constructor
  arguments for extra fields must not repeat declared wire names. When supplying
  extra JSON objects as PHP values, use `stdClass` to preserve object shape,
  especially for empty objects. Object fields use JSON parts, not bracketed
  field names such as `expires_after[anchor]`. Schema constraints beyond
  required/non-null properties require a compatible request validation strategy.
  Symfony constraints cannot be combined with sentinel presence.
  File names default to the property name; per-part `contentType`
  metadata is honored. Omitted properties are skipped. Nullable scalar parts
  are supported only for inline string, integer, number or boolean fields in
  a directly referenced request model, with a PHP-safe name and explicit
  `encoding: {field: {contentType: application/json}}`, when native validation
  and sentinel presence are enabled. They encode explicit null as JSON `null`;
  both OpenAPI 3.0 `nullable: true` and 3.1 nullable type arrays are supported.
  a string containing `null` remains distinct. Required parts cannot be omitted.
  When an API omits part encoding metadata but is known to accept JSON parts,
  `assumeJsonMultipartNullableScalars = true` opts into the same representation
  for supported nullable scalars. Both null and non-null values are JSON encoded;
  explicitly declared part encodings are not overridden. Use this only when
  the receiving API accepts this convention.
  `assumeJsonMultipartNullableUnions = true` separately opts into JSON parts
  for supported nullable string-enum-or-object unions, including non-null
  strings. It requires sentinel presence and native request validation; server
  parsing is supported for Symfony and Laravel. Both peers must support this
  convention.
  Supported nullable scalar references and nullable unions with a referenced
  string enum use the same encoding. Referenced enums require
  `enumUnknownDefault = EnumUnknownDefault::Throw` to prevent unknown values
  from being silently converted to null. Inline nullable string-enum unions
  are supported as well.
  `assumeBracketedMultipartObjects = true` enables a narrow Symfony/Laravel
  representation for nullable SVG-shaped objects with optional `model` and
  nullable `reasoning.effort`: text parts use `svg[model]` and
  `svg[reasoning][effort]`, while explicit null objects use a JSON `null`
  part at `svg` or `svg[reasoning]`. Omitted fields are not sent; empty
  objects and unknown nested fields are rejected, even for open schemas.
  It requires `symfonyRawMultipart`, sentinel presence, native request
  validation, strict enum handling, and DTO array hydration/serialization.
  Explicit part encodings are not overridden. Both peers must support this
  convention.
  Numeric `minimum` and `maximum`, string `minLength` and `maxLength`, and
  string enums including null are supported when request validation is
  enabled; other constraints on these nullable scalar parts are not supported.
  Other nullable multipart fields remain unsupported. Methods with file parts
  accept an optional final `$multipartFiles` argument keyed by wire field
  name, for example `['file' => ['filename' => 'audio.wav', 'contentType' => 'audio/wav']]`.
  An explicitly declared multipart encoding content type cannot be overridden.
  Existing calls remain valid; custom implementations of generated client
  interfaces must add the new optional argument.
- Binary file arrays are available only for inline, non-nullable array fields
  with `minItems` of at least one and `x-php-multipart-array: bracketed`.
  This opt-in uses repeated `field[]` part names for PHP upload parsing, rather
  than the standard repeated `field` names; use it only when the peer expects
  that convention. Field names must be PHP-safe identifiers. Empty arrays
  cannot be represented. For per-file metadata, pass a list in the same order,
  for example `['files' => [['filename' => 'a.bin'], ['filename' => 'b.bin']]]`.
  Enable request validation to enforce additional schema constraints.
- Scalar arrays use standard repeated field names by default in clients. For
  PHP server interoperability, inline non-nullable scalar arrays can instead
  opt in to `x-php-multipart-array: bracketed`, with a PHP-safe field name and
  `minItems` of at least one. This emits repeated `field[]` parts and rejects
  empty lists; use it only if the peer expects bracketed field names. Generated
  Clients can set `symfonyRawMultipart = true` and sentinel presence to use
  repeated unbracketed fields. Symfony and Laravel servers also support this
  option with raw request parsing and `enable_post_data_reading=0`; other
  servers reject unbracketed scalar arrays because their parser may collapse
  them. Empty lists are rejected because they cannot be distinguished from
  omission.
- multipart encoding uses in-memory byte strings and a generated boundary, so
  the generated client does not take ownership of caller streams or resources
- `application/json` and media types with the `+json` structured suffix are
  decoded as JSON. For other known JSON formats, list exact media types in
  `$config->jsonResponseMediaTypes`. Parameters and casing do not affect
  selection; unconfigured vendor formats are not assumed to be JSON.
- `text/*` responses and non-JSON binary media types are returned as
  byte-preserving PHP strings without transcoding; they are not streams or files
- A single wildcard response with a `string`/`binary` schema returns the
  original bytes even when its actual `Content-Type` is JSON. A concrete
  content type, when supplied, must match the declared media range.
- multiple response media types are advertised together and the response
  `Content-Type` selects decoding from the representations declared for that
  status, not from those declared only for another status. Supported client
  alternatives include distinct referenced JSON object models (including
  arrays of model references), a referenced JSON model paired with an
  unconstrained text/binary string, a referenced component or inline
  `oneOf`/`anyOf` of object model references paired with an unconstrained
  text/binary string, a referenced
  model paired with an open JSON object (`additionalProperties: true` and no
  declared properties), and an unconstrained JSON string paired with raw
  string representations such as ZIP, video or image bytes. Open JSON objects are returned as `stdClass` to
  preserve the distinction between `{}` and `[]`. Model responses and
  model-array items must be JSON objects; arrays must be JSON arrays, including
  when empty. Model-based heterogeneous success alternatives require one
  body-bearing success status. Multiple body-bearing success statuses can each
  offer one or more unconstrained string representations, with any combination
  of JSON, text and binary media types. Different encodings require the response
  `Content-Type`. Multiple success statuses may also combine a single
  non-nullable referenced JSON object model on each model status with
  unconstrained string representations on other statuses. Model hydration
  must be enabled; representation selection requires a content type when a
  status offers more than one type. Typed server responses support the documented subset in the
  [server quickstart](./quickstart-server.md#3-use-generated-code).
- multiple concrete raw text and binary representations with unconstrained
  string schemas return unchanged bytes, even when their schemas differ.
  Mixed text and binary representations require a response `Content-Type`.
- if a response omits `Content-Type`, decoding uses that status's declared
  encoding when unambiguous; alternatives requiring representation selection
  require the header. Multiple Content-Type values are rejected for supported
  media alternatives and wildcard binary responses.
- multiple request media types use an explicit content-type argument when
  their schemas and encodings are compatible. In particular, matching
  `application/json` and `multipart/form-data` representations of the same
  referenced object select the JSON or multipart encoder respectively.
  Distinct referenced models are also supported when the JSON model is a
  closed scalar object and the multipart model is closed, otherwise supported,
  and has no read-only fields. Pass the DTO matching the selected media type.
  All client adapters support certain open JSON/multipart models with repeated
  single-or-list file uploads and nested JSON image references that require
  exactly one of two properties, including supported nullable scalar and
  referenced-object JSON fields. This requires `symfonyRawMultipart`,
  sentinel presence, native request validation, and strict unknown-enum handling.
  A required request can also select between an unconstrained
  `application/sdp` string and a supported referenced multipart object;
  pass the string or DTO matching the selected media type. Empty SDP strings
  are preserved. Multipart file metadata is invalid for non-multipart requests. Unsupported
  combinations and encoding options are rejected by preflight.
- other nested multipart objects and non-`form` multipart styles are not currently generated
- array responses are mapped item by item; hydrated union wrappers preserve
  nested JSON object and array shapes
- JSON request content without a schema accepts a `mixed` body. For an optional
  body, passing `null` omits it; it cannot represent an explicit JSON null.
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
- with typed responses, all client adapters expose declared successful
  `text/event-stream` responses as a single-use `ServerSentEventStream`.
  Iterate it for framed events, call `cancel()` to stop, and use
  `decodeDataAs()` to hydrate a JSON object event into a generated model.
  Union wrappers retain the original object and array shapes. Incomplete
  events at end-of-stream are discarded; transport errors are surfaced. A
  streaming status requires one declared `Content-Type`; duplicate, missing or
  undeclared types are rejected before consuming the body. Guzzle enables its
  response streaming option for these operations. PSR-18 has no streaming
  request option, so incremental delivery depends on the selected client's
  PSR-7 response body implementation.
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
`responseBody`, `headers` and `payload`. When the error response documents a JSON model
(by exact code, `4XX`/`5XX` range or `default`), `payload` is the hydrated
model; otherwise it is the decoded JSON value, raw text/binary body, or `null`
for an empty body or invalid JSON. When Content-Type is absent, the client
attempts JSON decoding; `responseBody` always preserves the original bytes.
JSON arrays remain decoded arrays rather than being hydrated as object models;
hydrated union wrappers preserve nested object and array shapes.
If multiple Content-Type header values are received, `payload` is null and the
original headers and response body remain available on the exception.

For exact 4xx and 5xx statuses, clients also support one JSON and one
unconstrained text or binary representation with different schemas. Two
different JSON schemas under distinct JSON media types are supported as well.
With typed errors, each must reference a generated object model, selected by
the response Content-Type; an absent or unrecognized media type leaves the
decoded payload unhydrated. With typed errors disabled, operations declaring
either kind of alternative throw
`Exception\ApiException` for non-2xx responses; it retains `responseBody` and
`headers`, while `payload` is null. Other operations retain their ordinary
`RuntimeException` behavior. This does not enable alternative success
representations or streaming responses.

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

Successful no-content variants and explicitly documented bodyless `304 Not
Modified` responses return an `ApiResponse<...>` with a `null` body. Other
non-2xx responses continue to follow the normal error behavior, including
`typedErrorResponses` when enabled.

## Choosing an HTTP Adapter

- `HttpClientAdapter::SymfonyHttpClient`: default, compact code, great for Symfony ecosystems
- `HttpClientAdapter::Guzzle`: good if your stack already uses Guzzle middleware
- `HttpClientAdapter::Psr18`: framework-neutral and portable


See [HTTP Client Adapters](./http-client-adapters.md) for concrete adapter examples.

## Optional Validation Hooks

If enabled in config, generated clients can validate request and response DTOs around HTTP calls.

See [Validation Strategies](./validation.md).

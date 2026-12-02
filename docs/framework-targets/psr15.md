# PSR-15 Server Target

Set `generationTarget` to `GenerationTarget::Server` and `frameworkTarget` to
`FrameworkTarget::Psr15`, or pass `--framework=psr15`. The generator emits the
normal API interfaces and a `Psr15Router` implementing
`Psr\Http\Server\RequestHandlerInterface`. It does not change the framework-free,
Symfony, or Laravel targets.

Install `psr/http-server-handler`, `psr/http-factory`, and a PSR-7 and PSR-17
implementation in the consuming application. Pass a PSR-17 response factory and
an implementation of each generated API interface to the router, in the order
shown by its constructor:

```php
$router = new \Generated\Api\Psr15Router(
    responseFactory: $responseFactory,
    api0: $ordersApi,
    api1: $catalogApi,
    useNotFoundResponses: true,
);
$response = $router->handle($serverRequest);
```

By default, unmatched paths and methods return **501**. Set
`useNotFoundResponses` to `true` for **404** on unknown paths and **405** with
an `Allow` header on unsupported methods. Literal paths take precedence over
templated paths. Ambiguous templates with the same shape are rejected during
preflight. The router expects the URI path to be relative to its mount point;
strip any application base path before calling it.

The router maps path, query, header and cookie parameters; JSON, raw text/binary,
and multipart request bodies; and JSON or single unambiguous raw text/binary
success responses. With typed responses, exact 4xx and 5xx responses with a
single unconstrained text or binary string body preserve bytes and headers.
Typed errors may also select between a referenced JSON object and an
unconstrained raw string using an explicit `Content-Type` response header.
Matching JSON and multipart request representations of the same referenced
object are selected by the incoming content type. Distinct supported closed
JSON and multipart models are also selected by
content type for required or optional requests.
Required `application/sdp`
string and supported multipart object alternatives are also selected by content
type and passed to the handler as a string or DTO. Declared raw response
headers and wildcard binary media ranges require typed responses. A wildcard
binary response must supply a concrete matching `Content-Type`. Typed responses
also support selected JSON model, JSON string, open-object, model-array and raw
alternatives, and exact JSON or bodyless errors; see the
[server quickstart](../quickstart-server.md#3-use-generated-code).
Event streams remain unsupported. Multipart requires upstream
PSR-7 parsing to populate `getParsedBody()` and `getUploadedFiles()`. Repeated
multipart numeric and boolean fields are converted to their declared element
types, and invalid values are rejected. Scalar arrays require the explicit
PHP-style bracketed multipart opt-in described in
[client generation](../client-generation.md); the upstream parser must provide
the resulting list. Supported open scalar object fields
are parsed as JSON with either compatible presence mode; Symfony constraints
cannot be combined with sentinel presence. Closed scalar object fields require
native validation and sentinel presence. Both shapes accept a
single-reference `allOf` wrapper. They are read from
`getParsedBody()`; per-part content-type headers are not available through
that API. Nullable scalar JSON parts are supported under the explicit
conditions in [client generation](../client-generation.md), preserving null
and enforcing required parts. Repeated
query values are read from the URI query string; when it is empty, the router
uses `getQueryParams()`. Supported optional `deepObject` string maps enforce
their key, value and entry-count bounds using `ext-mbstring`; malformed or
duplicate entries are rejected. Fallback query parameters must contain string
values, and duplicates cannot be detected after parsing. Missing required
multipart fields and failed uploads
return 400, as do other invalid request mappings. With native or
Symfony validation enabled, invalid request payloads return 422; response
validation and application exceptions propagate to the host application.
Laravel validation is not supported by this target. DTO hydration and
serialization helpers must be enabled.

The router does not authenticate or authorize requests. Applications can
consume the generated [operation security metadata](../configuration-reference.md#operation-security-metadata)
in their own middleware.

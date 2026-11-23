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
and multipart request bodies; and JSON responses. Multipart requires upstream
PSR-7 parsing to populate `getParsedBody()` and `getUploadedFiles()`. Repeated
query values are read from the URI query string; when it is empty, the router
uses `getQueryParams()`. Invalid request mapping returns 400. With native or
Symfony validation enabled, invalid request payloads return 422; response
validation and application exceptions propagate to the host application.
Laravel validation is not supported by this target. DTO hydration and
serialization helpers must be enabled.

The router does not authenticate or authorize requests. Applications can
consume the generated [operation security metadata](../configuration-reference.md#operation-security-metadata)
in their own middleware.

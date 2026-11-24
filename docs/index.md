# php-openapi-generator Docs

Use these guides to integrate `maxbeckers/php-openapi-generator` into your own project and generate production-ready PHP code from OpenAPI specs.

## Start Here

- [Getting Started](./getting-started.md)
- [Server Quickstart](./quickstart-server.md)
- [Client Quickstart](./quickstart-client.md)
- [Configuration Reference](./configuration-reference.md)

## Server Generation

- [Framework Targets Overview](./framework-targets.md)
- [Plain PHP (`FrameworkTarget::None`)](./framework-targets/plain-php.md)
- [Symfony Target](./framework-targets/symfony.md)
- [Laravel Target](./framework-targets/laravel.md)

## Client Generation

- [Client Generation Overview](./client-generation.md)
- [HTTP Client Adapters Overview](./http-client-adapters.md)
- [Symfony HttpClient Adapter](./http-client-adapters/symfony-http-client.md)
- [Guzzle Adapter](./http-client-adapters/guzzle.md)
- [PSR-18 Adapter](./http-client-adapters/psr18.md)

## Advanced Topics

- [Applying overlays](./overlays.md)
- [Bundling local references](./bundling.md)
- [Validation Strategies](./validation.md)
- [Contract-test Scaffolds](./contract-testing.md)
- [Generated Runtime Dependencies](./runtime-dependencies.md)
- [Extension Plugins (`x-*`)](./plugins.md)
- [Readonly Model Classes](./readonly-classes.md)

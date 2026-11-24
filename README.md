# PHP OpenAPI Generator

[![PHP Version](https://img.shields.io/badge/php-%5E8.2-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Tests](https://github.com/maxbeckers/php-openapi-generator/workflows/Tests/badge.svg)](https://github.com/maxbeckers/php-openapi-generator/actions)

Generate strongly typed PHP 8.2+ models, server contracts, and API clients directly from OpenAPI 3.x specs.

This package is designed for teams that want generated code to feel like hand-written application code: explicit types, predictable method signatures, and minimal runtime magic.

## Why This Project

- **PHP-native workflow**: no npm toolchain required for day-to-day generation
- **Lightweight by design**: generate plain PHP classes/interfaces you can read and own
- **Framework-friendly**: Symfony and Laravel server glue, plus multiple client adapters
- **Great for contract-first teams**: keep OpenAPI as source of truth and regenerate safely

## Features

- Typed model generation from `components/schemas` (classes, enums, nested objects)
- Server contract generation from `paths` with selectable framework target (`None`, `Symfony`, `Laravel`)
- Client generation with pluggable HTTP adapters (`Symfony HttpClient`, `Guzzle`, `PSR-18`)
- Optional framework and adapter version flags for version-specific code generation when upstream APIs change
- DTO hydration/serialization helpers (`fromArray()` and `toArray()`)
- Operation filtering by tags, operation IDs, and path patterns
- Extension plugin system for `x-*` vendor extensions (for example `x-trim`)
- Local external `$ref` support across YAML and JSON documents
- Pre-generation diagnostics with source pointers and a validate-only CLI command

## Requirements

- PHP `>=8.2`
- Composer `>=2.0`

## Installation

```bash
composer require --dev maxbeckers/php-openapi-generator
```

Because this package is a Composer plugin, allow it in `composer.json`:

```json
{
  "config": {
	"allow-plugins": {
	  "maxbeckers/php-openapi-generator": true
	}
  }
}
```

The CLI binary is available at `vendor/bin/openapi-gen`.
Composer also installs `maxbeckers/php-openapi-tools`, which provides
`vendor/bin/openapi-tools` for overlays and bundling.
These commands implement documented offline, local-file subsets; they do not
fetch remote documents or provide general URI and JSON Schema identity
resolution. See the overlay and bundling guides for supported forms and
blocking restrictions.

## Quick Start

### 1) Create `php-openapi-generator.php`

```php
<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;

$config = new GeneratorConfig();

$config->specFile = 'openapi.yaml';
$config->outputDir = 'generated';

$config->modelNamespace = 'App\\Model';
$config->modelOutputDir = 'Model';

$config->apiNamespace = 'App\\Api';
$config->apiOutputDir = 'Api';

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::None;

// $config->httpClient = HttpClientAdapter::Guzzle;

$config->phpReadonly = true;
$config->generateFromArray = true;
$config->generateToArray = true;

return $config;
```

The target PHP version defaults to the running PHP version (`PHP_VERSION`).
Override it with `$config->phpVersion = '8.5'` if needed. Templates automatically
fall back to the highest available version not newer than the target; currently,
PHP `8.4.22` and `8.5` both use the shipped PHP 8.2 templates.
See [PHP version and template fallback](docs/configuration-reference.md#php-version-and-template-fallback).

### 2) Generate code

```bash
vendor/bin/openapi-gen
```

### 3) Choose a practical quickstart path

#### Server quickstart (Symfony or Laravel)

```php
$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Symfony; // or FrameworkTarget::Laravel
```

Then:

1. Generate code with `vendor/bin/openapi-gen`
2. Implement generated `*ApiInterface` methods
3. Keep generated controllers/routes as thin transport glue

#### Client quickstart (typed API consumers)

```php
$config->generationTarget = GenerationTarget::Client;
$config->httpClient = HttpClientAdapter::SymfonyHttpClient; // or Guzzle / Psr18
```

Then:

1. Generate code with `vendor/bin/openapi-gen`
2. Inject `*ApiClient` into your services
3. Use generated DTOs for request/response mapping

### 4) Optional overrides from CLI

```bash
vendor/bin/openapi-gen --target=server --framework=symfony
vendor/bin/openapi-gen --target=server --framework=laravel
vendor/bin/openapi-gen --target=client --http-client=psr18
vendor/bin/openapi-gen validate --strict
```

`validate` uses the same preparation pipeline without writing generated files.
Compatibility diagnostics warn by default; `--strict` or
`$config->strictSpecValidation = true` makes them errors. Malformed input,
reference failures, and unsafe generated-name collisions always fail.
See [Pre-generation validation](docs/validation.md#pre-generation-validation).

## What Gets Generated

Models are always generated.

### Server target (`GenerationTarget::Server`)

- `FrameworkTarget::None`: `*ApiInterface` only (pure contract)
- `FrameworkTarget::Symfony`: `*ApiInterface` + generated `*ApiController` actions with `#[Route]`
- `FrameworkTarget::Laravel`: `*ApiInterface` + generated `*ApiController` + `*ApiRoutes` helper


### Client target (`GenerationTarget::Client`)

- `*ApiClientInterface`
- `*ApiClient`

Adapters:

- `HttpClientAdapter::SymfonyHttpClient`
- `HttpClientAdapter::Guzzle`
- `HttpClientAdapter::Psr18`


## Recommended Workflow

1. Keep your OpenAPI spec in source control.
2. Regenerate code when the spec changes.
3. Implement generated server interfaces or inject generated clients.
4. Decide as a team whether to commit generated code or regenerate in CI.

## Examples

- `examples/petstore-client-symfony`
- `examples/petstore-server-symfony`

### Split OpenAPI specifications

`$ref` values may point to YAML or JSON files relative to the document that
declares the reference. JSON Pointer fragments, including escaped `~0` and
`~1` tokens, are supported:

```yaml
components:
  schemas:
    User:
      $ref: './schemas/models.json#/components/schemas/User'
```

Nested references are resolved relative to each referenced document. Parsed
documents are cached for one `loadFile()` call. By default, references must
remain inside the root specification's directory; applications that explicitly
trust files outside that tree can construct
`new OpenApiLoader(new LocalReferenceResolver(true))`.

OpenAPI 3.1 schema `$ref` siblings are preserved, including descriptions,
defaults, read/write annotations and extensions. Reference Objects outside
schemas support `summary` and `description` overrides. Constraint siblings
that cannot be generated faithfully produce explicit capability errors instead
of being ignored or overwriting referenced constraints. OpenAPI 3.0 `$ref`
siblings, remote URI references and query strings remain rejected.
`load(array $data)` remains intended for self-contained,
already-parsed specifications and does not resolve external references.

## Documentation

- [Docs Index](docs/index.md)
- [Getting Started](docs/getting-started.md)
- [Server Quickstart](docs/quickstart-server.md)
- [Client Quickstart](docs/quickstart-client.md)
- [Configuration Reference](docs/configuration-reference.md)
- [Framework Targets (Server)](docs/framework-targets.md)
- [Client Generation](docs/client-generation.md)
- [HTTP Client Adapters](docs/http-client-adapters.md)
- [Validation Strategies](docs/validation.md)
- [Extension Plugins (`x-*`)](docs/plugins.md)

## Development

```bash
composer test
composer cs
```

## License

MIT - see `LICENSE`.

---

Issues and feedback: [github.com/maxbeckers/php-openapi-generator/issues](https://github.com/maxbeckers/php-openapi-generator/issues)

---

**Built with ❤️ for PHP developers**

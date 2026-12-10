# Client Quickstart

Generate typed clients and DTOs from an OpenAPI specification.

## 1) Minimal config

```php
<?php

declare(strict_types=1);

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

$config->generationTarget = GenerationTarget::Client;
$config->httpClient = HttpClientAdapter::SymfonyHttpClient; // or Guzzle / Psr18

return $config;
```

## 2) Generate

```bash
vendor/bin/openapi-gen
```

## 3) Use generated code

- Inject generated `*ApiClient` in your services.
- Call typed client methods per operation.
- Work with generated model DTOs for request/response payloads.

See also: [Client Generation](./client-generation.md) and [HTTP Client Adapters](./http-client-adapters.md).

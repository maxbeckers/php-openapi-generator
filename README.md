# PHP OpenAPI Generator

[![PHP Version](https://img.shields.io/badge/php-%5E8.2-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Tests](https://github.com/maxbeckers/php-openapi-generator/workflows/Tests/badge.svg)](https://github.com/maxbeckers/php-openapi-generator/actions)

Generate typed PHP models, server contracts and API clients from OpenAPI 3.x
specifications. Requires PHP 8.2+ and Composer 2.

## Install

```bash
composer require --dev maxbeckers/php-openapi-generator
```

Allow the Composer plugin when prompted, or add this to `composer.json`:

```json
{
  "config": {
    "allow-plugins": {
      "maxbeckers/php-openapi-generator": true
    }
  }
}
```

## Generate

Create `php-openapi-generator.php` in your project root:

```php
<?php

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
$config->frameworkTarget = FrameworkTarget::None;

return $config;
```

```bash
vendor/bin/openapi-gen
vendor/bin/openapi-gen validate --strict
```

Configure your application's autoloader for the generated namespaces. Implement
the generated `*ApiInterface` methods, or select `Symfony`, `Laravel` or `Psr15`
for generated server handling. To generate clients, select
`GenerationTarget::Client` and a Symfony HttpClient, Guzzle or PSR-18 adapter.
Install the [runtime dependencies](docs/runtime-dependencies.md) for your target.

Generation protects unowned or modified files. See the
[configuration reference](docs/configuration-reference.md#plugin-and-runtime-controls)
before adopting or cleaning generated output.

## Documentation

- [Getting started](docs/getting-started.md) and [documentation index](docs/index.md)
- [Server quickstart](docs/quickstart-server.md) and [framework targets](docs/framework-targets.md)
- [Client quickstart](docs/quickstart-client.md) and [client generation](docs/client-generation.md)
- [Configuration](docs/configuration-reference.md) and [validation](docs/validation.md)
- [Overlays](docs/overlays.md) and [bundling local references](docs/bundling.md)
- [Extension plugins](docs/plugins.md) and [contract-test scaffolds](docs/contract-testing.md)

See `examples/` for sample projects and [CONTRIBUTING.md](CONTRIBUTING.md)
for development guidelines.

## License

MIT - see [LICENSE](LICENSE).

---

Issues and feedback: [github.com/maxbeckers/php-openapi-generator/issues](https://github.com/maxbeckers/php-openapi-generator/issues)

---

**Built with ❤️ for PHP developers**

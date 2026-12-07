# Guzzle adapter

```php
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;

$config->generationTarget = GenerationTarget::Client;
$config->httpClient = HttpClientAdapter::Guzzle;
```

Provide a `GuzzleHttp\ClientInterface` and base URL to the generated client.
See [client generation](../client-generation.md) for encoding and response behavior.

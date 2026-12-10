# PSR-18 adapter

```php
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;

$config->generationTarget = GenerationTarget::Client;
$config->httpClient = HttpClientAdapter::Psr18;
```

Provide a PSR-18 client, base URL, PSR-17 request factory and stream factory
to the generated client. See [client generation](../client-generation.md)
for encoding and response behavior.

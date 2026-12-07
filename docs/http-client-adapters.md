# HTTP client adapters

Client generation supports three transports with the same generated API
interfaces. Install the selected adapter's [runtime dependencies](./runtime-dependencies.md).

| Adapter | Required constructor dependencies |
|---|---|
| [Symfony HttpClient](./http-client-adapters/symfony-http-client.md) | HTTP client, base URL |
| [Guzzle](./http-client-adapters/guzzle.md) | HTTP client, base URL |
| [PSR-18](./http-client-adapters/psr18.md) | HTTP client, base URL, request factory, stream factory |

Generated clients may also accept credentials and validation dependencies,
depending on configuration. See [client generation](./client-generation.md)
for request encoding, responses, authentication and streaming.

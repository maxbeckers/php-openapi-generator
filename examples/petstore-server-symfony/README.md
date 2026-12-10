# Petstore Symfony server example

The shared `../openapi.yaml` specification generates models, an API interface
and an abstract Symfony controller into `generated/`. The concrete controller
and application code live in `src/`.

From this directory, install dependencies and regenerate:

```bash
composer install
vendor/bin/openapi-gen
```

The Composer plugin also generates code on autoload updates. Generated files
are managed by the generator; unowned or modified files are protected. Keep
application code outside `generated/`.

See the [Symfony target guide](../../docs/framework-targets/symfony.md) and
[server quickstart](../../docs/quickstart-server.md).

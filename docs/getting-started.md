# Getting started

Follow the [README](../README.md#install) to install the package, create a
configuration file and generate code. Add the generated namespaces to your
application's autoloader.

Choose a target:

- [Server](./quickstart-server.md): implement generated API interfaces.
- [Client](./quickstart-client.md): call generated methods using an HTTP adapter.

Regenerate after specification changes, either with `vendor/bin/openapi-gen`
or through the Composer plugin. Use `vendor/bin/openapi-gen validate --strict`
to check the specification without writing generated files.

See the [configuration reference](./configuration-reference.md) for options
and output ownership rules.

# Contract-test Scaffolds

Set `$config->generateContractTests = true` to generate one PHPUnit test scaffold
per API group. By default, files are written under
`$config->outputDir/ContractTests` in the `Generated\ContractTests` namespace.
Use `$config->contractTestOutputDir` and `$config->contractTestNamespace` to
change those locations. Enabling the option also generates operation contracts
for a server target when API output was otherwise disabled.

The generated provider records operation IDs, HTTP methods and paths, parameter
serialization metadata, request-body types and media types, and response status
categories, body types and media types. These checks run offline and verify the
generated contract metadata only. They do not send HTTP requests, execute an
application, or verify its status/body behavior. Extend the generated test with
project-owned request and response examples to exercise your client or server.
Examples are not synthesized from OpenAPI schemas; keep those payloads with
the project-owned tests.

The scaffold includes helpers for passing and failing model examples when
`ValidationStrategy::NativeMethod` is selected. With `None`,
`SymfonyConstraints`, or `LaravelValidation`, those helpers mark the case
incomplete rather than claiming validation passed; configure the corresponding
validator in project-owned tests. PHPUnit is needed only in the consuming
project's development dependencies. Keep application-specific tests and
fixtures outside generated output because regeneration owns those files.

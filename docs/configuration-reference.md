# Configuration Reference

This page covers the most important options in `php-openapi-generator.php`.

## Core Inputs

- `$config->specFile` (default: `openapi.yaml`)
- `$config->outputDir` (default: `generated`)
- `$config->phpVersion` (default: `PHP_VERSION`, the PHP version running the generator)

### PHP Version and Template Fallback

You can leave `phpVersion` unset or override it directly or with
`$config->setPhpVersion('8.5')`. Any target version can be configured; it does not
need a matching template directory. Full versions such as `8.4.22` are supported.

Template selection uses the major and minor version, ignoring the patch level:

1. Use the matching directory if available (for example, `8.2.30` uses `templates/php82`).
2. Otherwise, use the highest available template version not newer than the target.
3. If all available templates are newer than the target, use the highest available template version.

Currently, only `templates/php82` is shipped. Running the generator on PHP
`8.4.22` without configuring `phpVersion`, or explicitly setting it to `8.5`,
therefore uses the PHP 8.2 templates. The configured version is not changed by
template fallback.

Setting an older target does not make these templates compatible with older PHP:
the generator and the shipped templates require PHP 8.2 or newer.

## Namespaces and Output Directories

- `$config->modelNamespace` (default: `Generated\\Model`)
- `$config->modelOutputDir` (default: `Model`)
- `$config->apiNamespace` (default: empty)
- `$config->apiOutputDir` (default: empty)

## Server vs Client Generation

- `$config->generationTarget = GenerationTarget::Server|Client`
- `$config->frameworkTarget = FrameworkTarget::None|Symfony|Laravel|Psr15` (server mode)
- `$config->httpClient = HttpClientAdapter::SymfonyHttpClient|Guzzle|Psr18` (client mode)

## Model Generation Options

- `$config->generateConstructor` (default: `true`)
- `$config->phpReadonly` (default: `true`)
- `$config->generatePhpDoc` (default: `true`)
- `$config->generateFromArray` (default: `true`)
- `$config->generateToArray` (default: `true`)
- `$config->omitNullsInToArray` (default: `true`)
- `$config->propertyPresenceMode = PropertyPresenceMode::Null|Sentinel` (default: `Null`)
- `$config->splitReadWriteDtos` (default: `false`)
- `$config->allowNullableObjectIntersection` (default: `false`)

Set `allowNullableObjectIntersection = true` to treat a component property
that intersects `type: [null]` with a single referenced object as the
referenced object **or** null.
This best-effort interpretation is useful for specifications that encode
nullable references as contradictory intersections. It intentionally changes
schema semantics, including runtime validation; it does not alter the source
document. Other constraints and intersections are not relaxed. The default
`false` retains strict rejection.

`PropertyPresenceMode::Null` preserves the existing behavior: an omitted
optional property hydrates as `null` (or its schema default). With
`PropertyPresenceMode::Sentinel`, generated DTOs use the `UnsetValue::Value`
case for omitted optional properties. Optional non-nullable properties have a
`T|UnsetValue` type; optional nullable properties include `null` as well.
Hydration distinguishes a missing key from an explicit `null`, and
`toArray()` omits only `UnsetValue::Value`, retaining explicit nulls even when
`omitNullsInToArray` is enabled. Missing optional properties remain unset in
this mode even when the schema declares a default. To apply defaults explicitly,
use `YourModel::fromArrayWithDefaults($data)`: it fills missing optional keys,
including defaults declared on referenced schemas, without replacing supplied
values or explicit nulls. Required properties must still be supplied. The
factory applies defaults only to the current DTO; nested DTOs can use their
own factory. Applied defaults are serialized as present values. This mode requires
`generateConstructor`, `generateFromArray` and `generateToArray`; it is not
compatible with `ValidationStrategy::SymfonyConstraints`. Use
`ValidationStrategy::NativeMethod` when generated runtime validation is needed.

## Type and Naming Controls

- `$config->dateTimeClass` (default: `DateTimeImmutable::class`)
- `$config->dateClass` (default: `DateTimeImmutable::class`)
- `$config->typeMapping` (default: `[]`)
- `$config->propertyNaming` (default: `PropertyNaming::CamelCase`)
- `$config->classPrefix`, `$config->classSuffix`
- `$config->interfaceSuffix`, `$config->enumSuffix`
- `$config->reservedWordSuffix` (default: `_`)

Property and generated model names that normalize to the same PHP identifier
are disambiguated automatically, preferring readable names. Names that do not
collide retain their existing spelling. Property names support `CamelCase`,
`SnakeCase` and `Original`; generated types use PascalCase.

| Collision | Default generated names |
|---|---|
| Properties `+1` / `-1` | `plus1` / `minus1` |
| Properties `record-id` / `record_id` | `recordIdHyphenated` / `recordIdUnderscored` |
| Properties `class` / `class_` | `classReserved` / `classUnderscored` |
| Schemas `user-id` / `user_id` | `UserIdHyphenated` / `UserIdUnderscored` |
| Inline `repository-ruleset.conditions` / named `repository-ruleset-conditions` | `RepositoryRulesetConditionsInline` / `RepositoryRulesetConditions` |

Readable property suffixes follow the selected casing, for example
`record_id_hyphenated` in snake_case. `Original` preserves the sanitized base
spelling and appends a PascalCase descriptor when needed. Common symbols
(`+`, `-`, `@`, `$`, `%`, `&`, `*`, `#`, `/`, `\`, `=`, `<`, `>`, `!`, `?`)
can be spelled out; separator distinctions and case descriptors are tried as
needed. These translations apply to collisions, not ordinary non-colliding
names. Conversion remains ASCII-based; Unicode is not transliterated.

Only when readable alternatives are exhausted is `__` followed by a stable
SHA-256 prefix appended. The prefix is extended if necessary to avoid another
collision, including collisions with already-suffixed names. Class, enum and
interface names share a case-insensitive namespace; property names are
case-sensitive. Reserved PHP identifiers are escaped before disambiguation.

Property names are resolved together across an inheritance family so inherited
declarations, constructor arguments and mappings stay consistent. Anonymous
object schemas receive separate component keys instead of replacing an
existing named schema. Resolution is independent of specification traversal
order. JSON keys are unchanged in hydration, serialization and validation.
Operation, parameter, API-tag and output-file/symbol collisions that cannot be
resolved safely still produce explicit errors.

### Same-named schemas in multiple files

External schemas are identified by their canonical document path and JSON
Pointer, not merely their short name or shape. Repeated references to the same
target reuse its imported component. Distinct targets are not merged, even if
their structures currently match.

When two imported `User` schemas collide, the file stem supplies context:
`customers.yaml` and `administration.yaml` produce `CustomersUser` and
`AdministrationUser`. Parent directory names are added if file stems also
collide. Existing root component keys are reserved. Final hash fallbacks use
root-relative source identities rather than absolute checkout paths.
Conflicting imports in non-schema component categories still fail explicitly.

You can supply domain-specific root aliases instead:

```yaml
components:
  schemas:
    CustomerUser:
      $ref: './customers.yaml#/components/schemas/User'
    AdminUser:
      $ref: './administration.yaml#/components/schemas/User'
```

### Exact PHP name overrides

Use `x-php-class-name` on an object/enum schema and `x-php-name` on a model
property to choose exact PHP identifiers without changing JSON keys:

```yaml
components:
  schemas:
    Record:
      type: object
      x-php-class-name: CustomerRecord
      properties:
        record-id:
          type: string
          x-php-name: externalRecordId
        record_id:
          type: string
          x-php-name: databaseRecordId
```

These are exact names: casing rules and class prefixes/suffixes are not
applied. Put class overrides on schema definitions, not `$ref` usages.
An inline object property may carry both extensions: one names its property,
the other its generated type. Overrides must be valid, non-reserved ASCII PHP
identifiers. Conflicting explicit overrides fail rather than being renamed;
automatic names yield to explicit ones. Inherited declarations of the same
wire property must agree on any explicit override.

Resolution is independent of traversal order, but adding new colliding names
can change previously generated names. Use overrides for public identifiers
that must remain stable as the specification evolves. Independent generator
runs sharing an output namespace are not coordinated; use separate namespaces
and output directories to avoid overwriting each other's files.

Regenerating code produced by the previous hash-first strategy changes
colliding PHP identifiers to readable names. Update PHP call sites accordingly;
JSON contracts are unchanged.

## Validation Controls

- `$config->strictSpecValidation` (default: `false`): promote pre-generation
  compatibility warnings to errors. Also available as `--strict` on `generate`
  and `validate`; the CLI flag enables strict mode without mutating the config
  file. Structural/reference failures and unsafe collisions always fail.
- `$config->validationStrategy` (`ValidationStrategy::None|SymfonyConstraints|NativeMethod|LaravelValidation`)
- `$config->validateServerRequest`
- `$config->validateServerResponse`
- `$config->validateClientRequest`
- `$config->validateClientResponse`

These four flags inject runtime validation calls in generated server/client API classes when `validationStrategy` is `ValidationStrategy::NativeMethod`, `ValidationStrategy::SymfonyConstraints`, or `ValidationStrategy::LaravelValidation`.

See [Validation Strategies](./validation.md) for behavior and recommended defaults.
See [Generated Runtime Dependencies](./runtime-dependencies.md) for the
consumer-side package requirements of each strategy and target.
Preflight checks are independent of these runtime flags. Run
`vendor/bin/openapi-gen validate --strict` to check generation input without
creating generated output.

## Operation Filtering

Generate only selected operations and their reachable schema graph:

- `$config->includeTags`, `$config->excludeTags`
- `$config->includeOperationIds`, `$config->excludeOperationIds`
- `$config->includePaths`, `$config->excludePaths`

## Operation Security Metadata

When API or webhook operations are generated, the API namespace also contains
`OperationSecurityMetadata::OPERATIONS`. It is a dependency-free PHP array
with separate `paths` and `webhooks` maps, keyed by the original path or
webhook name and then by lowercase HTTP method:

```php
$entry = \Generated\Api\OperationSecurityMetadata::OPERATIONS['paths']['/pets']['get'];
// ['operationId' => 'listPets', 'security' => [['oauth' => ['pets:read']]]]
```

`operationId` is the original OpenAPI value, or `null` if absent. `security` is
the effective requirement: operation-level security overrides document-level
security. The outer list represents alternatives (OR), and each map groups
schemes that must be used together (AND), with their declared scope lists.
An empty `security` list disables security; an empty map (`[]` in PHP) within
that list is an anonymous alternative. Filtering applies to both maps.

The map describes requirements only: it does not authenticate or authorize
requests. It is generated for clients and all server targets independently of
`generateSecuritySchemes`, and includes schemes regardless of client support.
It is not emitted for model-only generation or when no operations remain.

## Plugin and Runtime Controls

- `$config->autoGenerate` (run on Composer hook)
- `$config->addPlugin` (enable plugin hook integration)
- `$config->typedErrorResponses` (client: throw `Exception\ApiException` subclasses per error status, see [Client Generation](./client-generation.md#typed-error-responses))
- `$config->typedResponses` (client and server: use `ApiResponse` wrappers to preserve successful status, headers, and typed body; servers also support [specific raw error responses](./quickstart-server.md#3-use-generated-code); see [Typed Success Responses](./client-generation.md#typed-success-responses))
- `$config->autoEnableSymfonyCompatibility` (default: `false`; infer typed responses and multipart settings for Symfony when the specification needs them)
- `$config->autoEnableClientCompatibility` (default: `false`; apply the same inference to any client adapter)
- `$config->autoEnableServerCompatibility` (default: `false`; apply the same inference to Symfony, Laravel, or PSR-15 servers)
- `$config->jsonResponseMediaTypes` (default: `[]`; exact nonstandard response media types known to contain JSON)

With these compatibility options, vendor response media types under
`application/vnd.*.object` are inferred to contain JSON.
Otherwise, use `jsonResponseMediaTypes` for nonstandard JSON media types;
verify inferred formats against the API's documentation.

For Symfony client and server generation, opt into
`autoEnableSymfonyCompatibility = true` to enable typed responses when
response alternatives, streaming, or status headers need them. For multipart
request bodies it selects sentinel property presence, native validation,
strict enum handling, and the supported JSON, bracketed, and raw multipart
conventions. These automatic choices are best-effort generation assumptions
and modify the supplied configuration. Leave it `false` to manage these
settings explicitly.

For any client adapter, `autoEnableClientCompatibility = true` applies the
same client inference without enabling it for server generation.

For servers, use `autoEnableServerCompatibility = true` instead of the client
option. Symfony and Laravel use raw multipart parsing where needed; PSR-15
expects middleware to provide parsed fields and uploads, as described in
[Server Quickstart](./quickstart-server.md). The Symfony-specific option
remains available for Symfony clients and servers.

- `$config->generateSecuritySchemes` (client: generate `ApiCredentials` and apply security schemes, see [Client Generation](./client-generation.md#authentication))
- `$config->generateContractTests` (generate offline PHPUnit contract-test scaffolds; see [Contract-test Scaffolds](./contract-testing.md))
- `$config->contractTestOutputDir` (default: `ContractTests`)
- `$config->contractTestNamespace` (default: `Generated\\ContractTests`)

JSON response media types are matched case-insensitively without parameters.
Only configure formats whose wire encoding is known to be JSON. Wildcards,
parameters and `text/event-stream` are not valid entries. The option affects
responses, not request-body encoding.

For `x-*` extension usage and custom plugin hooks, see [Extension Plugins](./plugins.md).

The Composer hook does nothing when no `php-openapi-generator.php` file is
present. Set either `autoGenerate=false` or `addPlugin=false` to disable
generation from `post-autoload-dump`.

Generation records generated paths and content hashes in
`.openapi-generator-files.json` in the output directory. Existing files not in
the manifest are protected: generation fails on a collision rather than
overwriting them. For migration, `generate --adopt` explicitly adopts and
overwrites unowned files at paths generated by the current configuration; inspect
those files first. The Composer hook never adopts files. Files whose contents
have changed since generation are protected even with `--adopt`.

Generation retains stale owned files. `clean` removes only unmodified files
recorded in the manifest, including stale owned files, and leaves unowned files
and directories in place. It fails before deleting anything if a recorded file
has been modified. Without a manifest, `clean` does not remove existing files.
Do not edit or remove the ownership manifest unless intentionally relinquishing
ownership of the listed files. If a generated file was edited, save any changes
you need elsewhere and remove that file before regenerating. An interrupted or
failed write can also leave output inconsistent with the manifest; inspect the
files before recovering. Do not run generation or cleanup concurrently against
the same output directory, or modify that directory during either operation.
Generated paths and the output directory itself must not be symbolic links.
Generation and cleanup also reject detected hard-linked generated files.
Paths leading to the configured output directory are not checked for links;
choose a trusted output location.

The `validate` command renders in memory without writing generated files, but
does not compare them with existing output. `generate --check` runs the same
generation pipeline and reports missing, changed, unowned and stale owned paths;
it exits unsuccessfully when differences are found. Unowned files at unrelated
paths are ignored. It ignores only timestamps in standard generated headers:
generator-version changes and other content changes still cause differences.
The check itself does not write output, but configuration and plugins execute
and can have side effects or produce nondeterministic content. Generated headers
include a UTC generation timestamp and, when available, the installed generator
version, so raw output can change between runs.

## Example Config

```php
<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;

$config = new GeneratorConfig();

$config->specFile = 'openapi.yaml';
$config->outputDir = 'generated';

$config->modelNamespace = 'App\\Model';
$config->apiNamespace = 'App\\Api';

$config->generationTarget = GenerationTarget::Server;
$config->frameworkTarget = FrameworkTarget::Symfony;

$config->phpReadonly = true;
$config->validationStrategy = ValidationStrategy::SymfonyConstraints;
$config->validateServerRequest = true;

// Client-only example when generating HTTP clients instead of server glue:
// $config->generationTarget = GenerationTarget::Client;
// $config->httpClient = HttpClientAdapter::Guzzle;

$config->includeTags = ['pets'];
$config->excludeOperationIds = ['deletePet'];

return $config;
```

## CLI Overrides

- `--config=<path>`
- `--target=server|client`
- `--framework=none|symfony|laravel|psr15`
- `--http-client=symfony|guzzle|psr18`

## Complete Option List

For all properties and defaults, see `src/Config/GeneratorConfig.php`.

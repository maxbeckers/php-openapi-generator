# Generated Runtime Dependency Matrix

The generator's Composer dependencies are not automatically copied into a
generated application. Install only the runtime packages for the generated
targets and features you use. Optional Composer packages are listed in this
package's `suggest` section.

## Validation strategy

| Strategy | Generated runtime requirement |
| --- | --- |
| `None` | No Composer package beyond PHP. |
| `NativeMethod` | No Composer package beyond PHP. `ext-mbstring` is required when validation evaluates schema string `minLength` or `maxLength` constraints. |
| `SymfonyConstraints` | `symfony/validator` for constraint attributes and validation execution. |
| `LaravelValidation` | `illuminate/validation` when generated rules are run through Laravel or generated API validation hooks are enabled. |

`NativeMethod` validates supported constraints in generated PHP. Other JSON
Schema/OpenAPI semantics are not implied to be fully validated. Generated
Symfony/Laravel validation hooks also require the corresponding framework
validator packages. Laravel validation is not supported by the PSR-15 target.

## Client adapter

| `HttpClientAdapter` | Required runtime packages |
| --- | --- |
| `SymfonyHttpClient` | `symfony/http-client-contracts`; a concrete client such as `symfony/http-client` must be supplied by the application. |
| `Guzzle` | `guzzlehttp/guzzle`. |
| `Psr18` | `psr/http-client`, `psr/http-message`, and `psr/http-factory`; supply concrete client, request-factory and stream-factory implementations. |

Selecting `SymfonyConstraints` or `LaravelValidation` adds that validator's
requirements when the generated client validation hooks are enabled.

## Server framework target

| `FrameworkTarget` | Required runtime packages |
| --- | --- |
| `None` | PHP only for contracts and models, subject to the selected validation strategy above. |
| `Symfony` | `symfony/http-foundation`, `symfony/http-kernel`, and `symfony/routing`. Add the selected validator package when validation hooks are enabled. |
| `Laravel` | `illuminate/http`, `illuminate/routing`, `symfony/http-foundation`, and `symfony/http-kernel`. Add `illuminate/validation` when Laravel validation hooks are enabled. |
| `Psr15` | `psr/http-message`, `psr/http-server-handler`, and `psr/http-factory`; supply PSR-7 request objects, a PSR-17 response factory, and the application's PSR-7/PSR-17 implementation. Symfony validation can be enabled with `symfony/validator`; Laravel validation is unsupported. |

Typed response wrappers and typed client error exceptions add no runtime
Composer dependencies of their own.

## Verification

`DependencyVerificationTest` generates each client adapter and server framework
target, checks their emitted external symbols, and runs plain PHP server
contracts and models in a child PHP process with a generated-code-only
autoloader. That process does not load Composer autoload or generator
development packages. It retains the PHP installation's normal extensions;
native string-length validation therefore relies on `ext-mbstring` as listed
above.

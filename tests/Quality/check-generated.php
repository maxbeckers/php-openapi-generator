<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;

require_once __DIR__ . '/../../vendor/autoload.php';

$projectRoot = dirname(__DIR__, 2);
$outputRoot = $projectRoot . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'generated-quality';

removeDirectory($outputRoot);

$service = new OpenApiService(new OpenApiLoader(), new FileWriter());
$generatedDirectories = [];

foreach (FrameworkTarget::cases() as $framework) {
    $multipartValidations = [ValidationStrategy::None, ValidationStrategy::SymfonyConstraints];
    if ($framework === FrameworkTarget::Laravel) {
        $multipartValidations[] = ValidationStrategy::LaravelValidation;
    }
    foreach ($multipartValidations as $validation) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'openai-files-multipart-server-' . $framework->value . '-' . $validation->value,
            GenerationTarget::Server,
            $framework,
            null,
            $validation,
            'openai-files-multipart.yaml',
        );
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'openai-files-composed-server-' . $framework->value . '-' . $validation->value,
            GenerationTarget::Server,
            $framework,
            null,
            $validation,
            'openai-files-multipart-composed.yaml',
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'status-strings-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'status-string-media-alternatives.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'status-model-strings-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'status-model-string-responses.yaml',
        false,
        true,
    );
    foreach (ValidationStrategy::cases() as $validation) {
        if ($framework === FrameworkTarget::Psr15 && $validation === ValidationStrategy::LaravelValidation) {
            continue;
        }
        $case = 'server-' . $framework->value . '-' . $validation->value;
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            $case,
            GenerationTarget::Server,
            $framework,
            null,
            $validation,
        );
    }
}

foreach (HttpClientAdapter::cases() as $adapter) {
    foreach ([ValidationStrategy::None, ValidationStrategy::SymfonyConstraints] as $validation) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'openai-files-multipart-client-' . $adapter->value . '-' . $validation->value,
            GenerationTarget::Client,
            null,
            $adapter,
            $validation,
            'openai-files-multipart.yaml',
        );
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'openai-files-composed-client-' . $adapter->value . '-' . $validation->value,
            GenerationTarget::Client,
            null,
            $adapter,
            $validation,
            'openai-files-multipart-composed.yaml',
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'status-strings-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'status-string-media-alternatives.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'status-model-strings-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'status-model-string-responses.yaml',
        false,
        true,
    );
    foreach (ValidationStrategy::cases() as $validation) {
        $case = 'client-' . $adapter->value . '-' . $validation->value;
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            $case,
            GenerationTarget::Client,
            null,
            $adapter,
            $validation,
        );
    }
}

// OpenAPI 3.1, aliases, nested inline objects, compositions, enum parameters,
// default/empty responses, and renamed PHP identifiers.
$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'edge-server-symfony-native',
    GenerationTarget::Server,
    FrameworkTarget::Symfony,
    null,
    ValidationStrategy::NativeMethod,
    'spec-edge-cases.yaml',
);
$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'edge-client-symfony-native',
    GenerationTarget::Client,
    null,
    HttpClientAdapter::SymfonyHttpClient,
    ValidationStrategy::NativeMethod,
    'spec-edge-cases.yaml',
);

foreach ([
    'nullable-enums' => 'nullable-enums.yaml',
    'boolean-enums' => 'boolean-enums.yaml',
    'generated-name-collisions' => 'generated-name-collisions.yaml',
    'property-name-collisions' => 'property-name-collisions.yaml',
    'name-collisions' => 'name-collisions.yaml',
    'readable-name-collisions' => 'readable-name-collisions/openapi.yaml',
    'github-markdown-raw' => 'github-markdown-raw.yaml',
    'response-json-objects' => 'response-json-objects.yaml',
    'raw-server-responses' => 'raw-server-responses.yaml',
    'openai-live-model-id' => 'openai-live-model-id.yaml',
    'openai-metadata-query' => 'openai-metadata-query.yaml',
    'multipart-scalar-fields' => 'multipart-scalar-fields.yaml',
    'multipart-file-metadata' => 'multipart-file-metadata.yaml',
] as $fixture => $specFile) {
    foreach (HttpClientAdapter::cases() as $adapter) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            $fixture . '-client-' . $adapter->value,
            GenerationTarget::Client,
            null,
            $adapter,
            ValidationStrategy::NativeMethod,
            $specFile,
        );
    }

    foreach (FrameworkTarget::cases() as $framework) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'openai-raw-errors-typed-server-' . $framework->value,
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            'openai-raw-server-errors.yaml',
            false,
            true,
        );
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            $fixture . '-server-' . $framework->value,
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            $specFile,
        );
    }
}

foreach (FrameworkTarget::cases() as $framework) {
    foreach (['multipart-nullable-json-scalars-30.yaml', 'multipart-nullable-json-bounds-30.yaml', 'multipart-nullable-json-string-bounds-30.yaml'] as $specFile) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            basename($specFile, '.yaml') . '-server-' . $framework->value,
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            $specFile,
            false,
            false,
            true,
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'distinct-json-multipart-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'distinct-json-multipart.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-multipart-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-scalars.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-bounds-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-bounds.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-string-bounds-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-string-bounds.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'sdp-multipart-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-sdp-selection.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'github-json-error-alternatives-typed-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'github-json-error-alternatives.yaml',
        false,
        true,
    );
    foreach ([false, true] as $typed) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'status-json-' . $framework->value . ($typed ? '-typed' : '-untyped'),
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            'status-json-media-types.yaml',
            false,
            $typed,
            false,
            ['application/vnd.example.queued'],
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-audio-raw-typed-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'openai-audio-raw-responses.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'github-markdown-typed-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'github-markdown-typed.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'required-property-union-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'required-property-union.yaml',
        false,
        false,
        true,
    );
}
foreach (HttpClientAdapter::cases() as $adapter) {
    foreach (['multipart-nullable-json-scalars-30.yaml', 'multipart-nullable-json-bounds-30.yaml', 'multipart-nullable-json-string-bounds-30.yaml'] as $fixture) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            basename($fixture, '.yaml') . '-client-' . $adapter->value,
            GenerationTarget::Client,
            null,
            $adapter,
            ValidationStrategy::NativeMethod,
            $fixture,
            false,
            false,
            true,
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'distinct-json-multipart-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'distinct-json-multipart.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-multipart-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-scalars.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-bounds-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-bounds.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'nullable-json-string-bounds-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-nullable-json-string-bounds.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'sdp-multipart-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-sdp-selection.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-audio-raw-typed-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'openai-audio-raw-responses.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'type-unions-typed-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::None,
        'type-unions.yaml',
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'github-markdown-typed-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'github-markdown-typed.yaml',
        true,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'required-property-union-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'required-property-union.yaml',
        false,
        false,
        true,
    );
}

$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'audio-response-unions-client',
    GenerationTarget::Client,
    null,
    HttpClientAdapter::Guzzle,
    ValidationStrategy::NativeMethod,
    'openai-audio-response-unions.yaml',
    false,
    false,
    true,
);
$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'shared-union-server',
    GenerationTarget::Server,
    FrameworkTarget::Symfony,
    null,
    ValidationStrategy::NativeMethod,
    'shared-union.yaml',
    false,
    false,
    true,
);
$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'shared-union-client',
    GenerationTarget::Client,
    null,
    HttpClientAdapter::Guzzle,
    ValidationStrategy::NativeMethod,
    'shared-union.yaml',
    false,
    false,
    true,
);

foreach ([
    'nested-object-union-wrappers' => 'nested-object-union-wrappers.yaml',
    'mapped-discriminator-existing-parent' => 'mapped-discriminator-existing-parent.yaml',
    'shared-discriminator-unions' => 'shared-discriminator-unions.yaml',
] as $case => $fixture) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        $case,
        GenerationTarget::Server,
        FrameworkTarget::Symfony,
        null,
        ValidationStrategy::NativeMethod,
        $fixture,
        false,
        false,
        true,
    );
}

foreach (FrameworkTarget::cases() as $framework) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'raw-response-headers-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'raw-server-response-headers.yaml',
        false,
        true,
    );
    if ($framework !== FrameworkTarget::None) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'wildcard-binary-server-' . $framework->value,
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            'wildcard-binary-response.yaml',
            false,
            true,
        );
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'event-alternatives-server-' . $framework->value,
            GenerationTarget::Server,
            $framework,
            null,
            ValidationStrategy::NativeMethod,
            'server-sent-event-alternatives.yaml',
            false,
            true,
        );
    }
}

// Client runtime fixture: query styles, array/enum parameters, nullable and union success responses.
foreach (HttpClientAdapter::cases() as $adapter) {
    foreach ([false, true] as $typed) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'nested-array-responses-' . $adapter->value . ($typed ? '-typed' : '-untyped'),
            GenerationTarget::Client,
            null,
            $adapter,
            ValidationStrategy::NativeMethod,
            'nested-array-responses.yaml',
            $typed,
        );
    }
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'github-json-error-alternatives-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'github-json-error-alternatives.yaml',
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'github-json-error-alternatives-typed-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'github-json-error-alternatives.yaml',
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-error-alternatives-default-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'openai-error-alternatives.yaml',
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-error-alternatives-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'openai-error-alternatives.yaml',
        true,
    );
    foreach ([ValidationStrategy::None, ValidationStrategy::NativeMethod] as $validation) {
        $case = 'client-runtime-' . $adapter->value . '-' . $validation->value;
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            $case,
            GenerationTarget::Client,
            null,
            $adapter,
            $validation,
            'client-runtime.yaml',
        );
    }

    // Typed error exceptions on top of security schemes and date parameters.
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'client-runtime-' . $adapter->value . '-typed_errors',
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::None,
        'client-runtime.yaml',
        true,
    );
}

// Server controllers for the runtime fixture: parameter parsing, body parsing, request validation, status codes.
foreach ([FrameworkTarget::Symfony, FrameworkTarget::Laravel] as $framework) {
    $validations = [ValidationStrategy::None, ValidationStrategy::NativeMethod, ValidationStrategy::SymfonyConstraints];
    if ($framework === FrameworkTarget::Laravel) {
        $validations[] = ValidationStrategy::LaravelValidation;
    }
    foreach ($validations as $validation) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'server-runtime-' . $framework->value . '-' . $validation->value,
            GenerationTarget::Server,
            $framework,
            null,
            $validation,
            'client-runtime.yaml',
        );
    }
}

foreach (FrameworkTarget::cases() as $framework) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'multipart-json-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-json-object.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-files-multipart-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'openai-files-multipart.yaml',
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'multipart-file-array-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'multipart-file-array.yaml',
    );
}
foreach (HttpClientAdapter::cases() as $adapter) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'multipart-json-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-json-object.yaml',
        false,
        false,
        true,
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openai-files-multipart-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'openai-files-multipart.yaml',
    );
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'multipart-file-array-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'multipart-file-array.yaml',
    );
}

foreach ([ValidationStrategy::None, ValidationStrategy::NativeMethod, ValidationStrategy::SymfonyConstraints] as $validation) {
    foreach (['client-runtime.yaml', 'psr15-runtime.yaml'] as $fixture) {
        $generatedDirectories[] = generateCombination(
            $service,
            $projectRoot,
            $outputRoot,
            'server-psr15-' . $validation->value . '-' . basename($fixture, '.yaml'),
            GenerationTarget::Server,
            FrameworkTarget::Psr15,
            null,
            $validation,
            $fixture,
        );
    }
}

foreach (FrameworkTarget::cases() as $framework) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openapi32-query-server-' . $framework->value,
        GenerationTarget::Server,
        $framework,
        null,
        ValidationStrategy::NativeMethod,
        'openapi-32-query.yaml',
    );
}
foreach (HttpClientAdapter::cases() as $adapter) {
    $generatedDirectories[] = generateCombination(
        $service,
        $projectRoot,
        $outputRoot,
        'openapi32-query-client-' . $adapter->value,
        GenerationTarget::Client,
        null,
        $adapter,
        ValidationStrategy::NativeMethod,
        'openapi-32-query.yaml',
    );
}

$generatedDirectories[] = generateCombination(
    $service,
    $projectRoot,
    $outputRoot,
    'openapi32-query-same-path-psr15',
    GenerationTarget::Server,
    FrameworkTarget::Psr15,
    null,
    ValidationStrategy::NativeMethod,
    'openapi-32-query-same-path.yaml',
);

$phpstan = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR
    . 'phpstan' . DIRECTORY_SEPARATOR . 'phpstan' . DIRECTORY_SEPARATOR . 'phpstan.phar';
$fixer = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin'
    . DIRECTORY_SEPARATOR . 'php-cs-fixer';

if (!is_file($phpstan) || !is_file($fixer)) {
    fwrite(STDERR, "Generated-code quality checks require PHPStan and PHP-CS-Fixer in vendor/.\n");
    exit(1);
}

$directoriesPerProcess = 20;
foreach (array_chunk($generatedDirectories, $directoriesPerProcess) as $index => $directories) {
    $phpstanCommand = [
        PHP_BINARY,
        $phpstan,
        'analyse',
        '--configuration=' . __DIR__ . '/phpstan.generated.neon',
        '--memory-limit=1G',
        ...$directories,
        '--no-progress',
        '--error-format=table',
    ];
    if (runCommand($phpstanCommand, 'PHPStan batch ' . ($index + 1)) !== 0) {
        printTemplateMap($generatedDirectories);
        exit(1);
    }
}

foreach (array_chunk($generatedDirectories, $directoriesPerProcess) as $index => $directories) {
    $fixerCommand = [
        PHP_BINARY,
        $fixer,
        'fix',
        '--config=' . __DIR__ . '/.php-cs-fixer.generated.php',
        '--dry-run',
        '--diff',
        '--allow-risky=yes',
        ...$directories,
    ];
    if (runCommand($fixerCommand, 'PHP-CS-Fixer batch ' . ($index + 1)) !== 0) {
        printTemplateMap($generatedDirectories);
        exit(1);
    }
}

fwrite(STDOUT, 'Generated code passed PHPStan and PHP-CS-Fixer for ' . count($generatedDirectories) . " combinations.\n");
exit(0);

/**
 * @return string generated output directory
 */
function generateCombination(
    OpenApiService $service,
    string $projectRoot,
    string $outputRoot,
    string $case,
    GenerationTarget $target,
    ?FrameworkTarget $framework,
    ?HttpClientAdapter $adapter,
    ValidationStrategy $validation,
    string $specFile = 'feature-test.yaml',
    bool $typedErrorResponses = false,
    bool $typedResponses = false,
    bool $sentinel = false,
    array $jsonResponseMediaTypes = [],
): string {
    $namespaceSuffix = implode('', array_map('ucfirst', explode('-', $case)));
    $directory = $outputRoot . DIRECTORY_SEPARATOR . $case;
    $config = new GeneratorConfig();
    $config->specFile = $specFile;
    $config->outputDir = $directory;
    $config->modelNamespace = 'Generated\\Quality\\' . $namespaceSuffix . '\\Model';
    $config->modelOutputDir = 'Model';
    $config->apiNamespace = 'Generated\\Quality\\' . $namespaceSuffix . '\\Api';
    $config->apiOutputDir = 'Api';
    $config->phpVersion = '8.2';
    $config->generationTarget = $target;
    $config->validationStrategy = $validation;
    $config->generateFromArray = true;
    $config->generateToArray = true;
    $config->frameworkTarget = $framework ?? FrameworkTarget::None;
    $config->validateServerRequest = $target === GenerationTarget::Server && $validation !== ValidationStrategy::None;
    $config->validateServerResponse = $target === GenerationTarget::Server && $validation !== ValidationStrategy::None;
    $config->validateClientRequest = $target === GenerationTarget::Client && $validation !== ValidationStrategy::None;
    $config->validateClientResponse = $target === GenerationTarget::Client && $validation !== ValidationStrategy::None;
    $config->typedErrorResponses = $typedErrorResponses;
    $config->typedResponses = $typedResponses;
    $config->jsonResponseMediaTypes = $jsonResponseMediaTypes;
    if ($sentinel) {
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
    }
    if ($adapter !== null) {
        $config->httpClient = $adapter;
    }

    fwrite(STDOUT, "Generating {$case}\n");
    $service->generate($config, $projectRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Fixtures');

    return $directory;
}

/**
 * @param list<string> $command
 */
function runCommand(array $command, string $label): int
{
    fwrite(STDOUT, "\n{$label}: " . implode(' ', array_map('escapeshellarg', $command)) . "\n");
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "Unable to start {$label}.\n");

        return 1;
    }

    return proc_close($process);
}

function removeDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

/**
 * Print the source template for each generated file after a tool failure.
 *
 * @param list<string> $directories
 */
function printTemplateMap(array $directories): void
{
    fwrite(STDERR, "\nGenerated-file template map:\n");

    foreach ($directories as $directory) {
        $case = basename($directory);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                substr($file->getPathname(), strlen($directory) + 1),
            );
            $template = match (true) {
                str_starts_with($relativePath, 'Model/')
                    && str_ends_with($relativePath, 'Interface.php') => 'templates/php82/model/interface.php.twig',
                str_starts_with($relativePath, 'Model/')
                    && preg_match('/^enum\s/m', (string) file_get_contents($file->getPathname())) === 1 => 'templates/php82/model/enum.php.twig',
                str_starts_with($relativePath, 'Model/') => 'templates/php82/model/class.php.twig',
                str_ends_with($relativePath, 'ClientInterface.php') => 'templates/php82/client/interface.php.twig',
                str_ends_with($relativePath, 'ApiCredentials.php') => 'templates/php82/client/credentials.php.twig',
                str_ends_with($relativePath, 'Exception/ApiException.php') => 'templates/php82/client/exception/api-exception.php.twig',
                str_contains($relativePath, 'Exception/') => 'templates/php82/client/exception/status-exception.php.twig',
                str_ends_with($relativePath, 'Client.php') => 'templates/php82/client/class.php.twig + templates/php82/client/operation/'
                        . explode('-', str_replace('client-runtime-', 'client-', $case))[1] . '.php.twig',
                str_ends_with($relativePath, 'Controller.php') => 'templates/php82/server/controller.php.twig + templates/php82/server/controller/'
                        . explode('-', str_replace('server-runtime-', 'server-', $case))[1] . '-action.php.twig',
                str_ends_with($relativePath, 'Routes.php') => 'templates/php82/server/laravel-routes.php.twig',
                str_ends_with($relativePath, 'Psr15Router.php') => 'templates/php82/server/psr15-router.php.twig',
                str_ends_with($relativePath, 'Interface.php') => 'templates/php82/server/interface.php.twig',
                default => 'unmapped',
            };

            fwrite(STDERR, "  {$case}/{$relativePath} -> {$template}\n");
        }
    }
}

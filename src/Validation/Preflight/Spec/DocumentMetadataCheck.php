<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class DocumentMetadataCheck implements SpecCheck
{
    private const SUPPORTED_VERSION_PATTERN = '/^3\.(0|1|2)\.\d+$/';
    private const REQUIRED_INFO_FIELDS = [OpenApi::TITLE, 'version'];

    public function check(SpecValidationContext $context): void
    {
        $reporter = $context->reporter;
        if (preg_match(self::SUPPORTED_VERSION_PATTERN, $context->spec->openapi) !== 1) {
            $reporter->report('openapi.version', '/openapi', 'Only OpenAPI 3.0.x, 3.1.x and the supported subset of 3.2.x are supported.', 'Convert the document to a supported OpenAPI version.');
        }
        foreach (self::REQUIRED_INFO_FIELDS as $field) {
            if (($context->raw[OpenApi::INFO][$field] ?? '') === '') {
                $reporter->report('openapi.required', '/info/' . $field, 'Required OpenAPI metadata is missing.', 'Provide a non-empty ' . $field . '.');
            }
        }
        if (!empty($context->raw[OpenApi::CALLBACKS])) {
            $reporter->report('feature.unsupported', '/callbacks', 'This generator does not generate callbacks.', 'Remove them from the generation input or implement them separately.');
        }
    }
}

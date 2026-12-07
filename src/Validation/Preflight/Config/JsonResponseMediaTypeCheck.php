<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

final class JsonResponseMediaTypeCheck implements ConfigCheck
{
    private const MEDIA_TYPE_PATTERN = '/^[a-z0-9!#$%&\'`.+^_|~-]+\/[a-z0-9!#$%&\'`.+^_|~-]+$/i';
    private const EVENT_STREAM = 'text/event-stream';

    public function check(GeneratorConfig $config, DiagnosticReporter $reporter): void
    {
        foreach ($config->jsonResponseMediaTypes as $key => $type) {
            if (!$this->isValid($type)) {
                $reporter->error(
                    'config.json-response-media-type',
                    Diagnostic::append('/jsonResponseMediaTypes', (string) $key),
                    'Invalid custom JSON response media type.',
                    'Use a concrete media type without parameters; event streams are not JSON responses.',
                );
            }
        }
    }

    private function isValid(mixed $type): bool
    {
        return is_string($type)
            && preg_match(self::MEDIA_TYPE_PATTERN, $type) === 1
            && strtolower($type) !== self::EVENT_STREAM;
    }
}

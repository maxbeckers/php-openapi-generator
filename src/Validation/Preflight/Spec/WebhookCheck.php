<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\PathItem;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Webhook operations need a typed, referenced request-body schema to generate a payload contract.
 */
final class WebhookCheck implements SpecCheck
{
    private const QUERY_METHOD = 'query';
    private const OPENAPI_32_PATTERN = '/^3\.2\.\d+$/';

    public function check(SpecValidationContext $context): void
    {
        foreach ($context->raw[OpenApi::WEBHOOKS] ?? [] as $name => $webhook) {
            if (!is_array($webhook)) {
                continue;
            }
            $webhookPointer = Diagnostic::append('/webhooks', (string) $name);
            $context->checkFeatures($webhook, $webhookPointer);
            foreach ($this->supportedMethods($context) as $method) {
                $operation = $webhook[$method] ?? null;
                if (is_array($operation)) {
                    $this->checkPayload($operation, Diagnostic::append($webhookPointer, $method) . '/requestBody', $context);
                }
            }
        }
    }

    /** @return array<int, string> */
    private function supportedMethods(SpecValidationContext $context): array
    {
        $supportsQuery = preg_match(self::OPENAPI_32_PATTERN, $context->spec->openapi) === 1;

        return array_filter(
            PathItem::METHODS,
            static fn (string $method): bool => $method !== self::QUERY_METHOD || $supportsQuery,
        );
    }

    /** @param array<string, mixed> $operation */
    private function checkPayload(array $operation, string $bodyPointer, SpecValidationContext $context): void
    {
        $requestBody = $operation[OpenApi::REQUEST_BODY] ?? null;
        $body = is_array($requestBody) ? $context->nodeAt(RawNode::referencePointer($requestBody, $bodyPointer)) : [];
        $content = $body[OpenApi::CONTENT] ?? [];
        $schemas = array_filter(
            array_map(static fn (mixed $media): mixed => is_array($media) ? ($media[OpenApi::SCHEMA] ?? null) : null, is_array($content) ? $content : []),
            is_array(...),
        );
        if ($schemas === []) {
            $context->reporter->report(
                'feature.webhook-payload',
                $bodyPointer,
                'Webhook operations without a typed request-body schema cannot generate a payload contract.',
                'Add a request body that references a component schema or uses a supported scalar/array schema.',
            );

            return;
        }
        foreach ($schemas as $schema) {
            if (!isset($schema[OpenApi::REF]) && (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || isset($schema[OpenApi::PROPERTIES]))) {
                $context->reporter->report(
                    'feature.webhook-payload',
                    $bodyPointer,
                    'Inline object webhook payloads are not hoisted into generated model classes.',
                    'Extract the payload schema into components/schemas and reference it.',
                );

                return;
            }
        }
    }
}

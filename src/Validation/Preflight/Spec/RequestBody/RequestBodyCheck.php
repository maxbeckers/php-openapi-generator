<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;

/**
 * Checks that every request media type has a generated body encoder and that alternatives share a selector.
 */
final class RequestBodyCheck implements OperationCheck
{
    public static function bodyPointer(OperationScope $scope): string
    {
        $rawBody = $scope->raw[OpenApi::REQUEST_BODY] ?? [];

        return RawNode::referencePointer(is_array($rawBody) ? $rawBody : [], $scope->pointer . '/requestBody');
    }

    public function check(OperationScope $scope, SpecValidationContext $context): void
    {
        $content = $scope->operation->requestBody->content ?? [];
        if ($content === []) {
            return;
        }
        $bodyPointer = self::bodyPointer($scope);
        $jsonSchema = null;
        foreach ($content as $type => $_media) {
            if (MediaTypeSyntax::essence($type) === MediaTypeSyntax::JSON) {
                $jsonMedia = $context->nodeAt(Diagnostic::append($bodyPointer . '/content', $type));
                $jsonSchema = is_array($jsonMedia[OpenApi::SCHEMA] ?? null) ? $jsonMedia[OpenApi::SCHEMA] : null;

                break;
            }
        }
        $representations = [];
        foreach ($content as $type => $media) {
            $representations[] = $this->checkMediaType(
                $type,
                Diagnostic::append($bodyPointer . '/content', $type),
                $context,
                $jsonSchema,
            );
        }
        $required = $scope->operation->requestBody->required ?? false;
        if (count($representations) > 1 && !(new RepresentationCompatibility($context))->isCompatible($representations, $required === true)) {
            $context->reporter->report(
                'representation.request',
                $bodyPointer,
                'Multiple request media types do not match a supported generated selector.',
                'Use equivalent supported representations, a supported SDP/multipart pair, or split the request into separate operations.',
                true,
            );
        }
    }

    /** @param array<string, mixed>|null $jsonSchema */
    private function checkMediaType(
        string $type,
        string $pointer,
        SpecValidationContext $context,
        ?array $jsonSchema,
    ): RequestRepresentation {
        if (!MediaTypeSyntax::isValidHeaderValue($type)) {
            $context->reporter->report('representation.request-content-type', $pointer, 'Request Content-Type is invalid.', 'Use a valid media type without line breaks.', true);
        }
        $media = $context->nodeAt($pointer);
        $schema = is_array($media[OpenApi::SCHEMA] ?? null) ? $media[OpenApi::SCHEMA] : [];
        $representation = new RequestRepresentation(
            MediaTypeSyntax::essence($type),
            $schema,
            RawNode::resolveLocalSchema($schema, $context->raw),
            $media[OpenApi::ENCODING] ?? [],
        );
        $findings = $this->isJsonEquivalentRawAlternative($representation, $jsonSchema)
            ? new RepresentationFindings()
            : $this->inspect($representation, $media, $context);
        if ($findings->isUnsupported()) {
            $context->reporter->report(
                'representation.request',
                $pointer,
                'Request content type "' . $type . '" has no generated body encoder for its schema or encoding metadata.',
                $findings->hint(),
                true,
            );
        }

        return $representation->withUnsupported($findings->isUnsupported());
    }

    /** @param array<string, mixed>|null $jsonSchema */
    private function isJsonEquivalentRawAlternative(RequestRepresentation $representation, ?array $jsonSchema): bool
    {
        return $jsonSchema !== null
            && !$representation->isJson()
            && in_array($representation->type, ['text/plain', 'application/octet-stream'], true)
            && $representation->schema === $jsonSchema
            && !$representation->hasMediaEncoding();
    }

    /** @param array<string, mixed> $media */
    private function inspect(RequestRepresentation $representation, array $media, SpecValidationContext $context): RepresentationFindings
    {
        $findings = new RepresentationFindings();
        if ($representation->type === MediaTypeSyntax::MULTIPART) {
            (new MultipartBodyInspector($context))->inspect($representation->schema, $media, $findings);
        } elseif ($representation->type === MediaTypeSyntax::FORM_URL_ENCODED) {
            (new FormBodyInspector($context->raw))->inspect($representation->schema, $representation->resolvedSchema, $media, $findings);
        } elseif ($representation->type === 'application/octet-stream'
            && (($representation->resolvedSchema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
                || isset($representation->resolvedSchema[OpenApi::PROPERTIES]))
        ) {
            return $findings;
        } elseif (!$representation->isJson()) {
            $this->inspectRawBody($representation, $findings);
        }

        return $findings;
    }

    /** Raw bodies are sent as non-nullable PHP strings. */
    private function inspectRawBody(RequestRepresentation $representation, RepresentationFindings $findings): void
    {
        $types = $representation->resolvedType() ?? [];
        $types = is_array($types) ? $types : [$types];
        if (($representation->schema !== [] && $representation->resolvedType() !== 'string')
            || ($representation->resolvedSchema[OpenApi::NULLABLE] ?? false) === true
            || in_array('null', $types, true)
        ) {
            $findings->markUnsupported();
        }
    }
}

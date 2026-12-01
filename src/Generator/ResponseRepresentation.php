<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class ResponseRepresentation
{
    public static function supportsClientStringSuccessAlternatives(Operation $operation, string $status): bool
    {
        return (new ResponseRepresentationRules())->supportsClientStringSuccessAlternatives($operation, $status);
    }

    public static function hasSingleBodySuccess(Operation $operation, string $status): bool
    {
        return (new ResponseRepresentationRules())->hasSingleBodySuccess($operation, $status);
    }

    public static function supportsUntypedJsonErrorAlternatives(Response $response): bool
    {
        return (new ResponseRepresentationRules())->supportsUntypedJsonErrorAlternatives($response);
    }

    public static function supportsTypedJsonErrorAlternatives(Response $response, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsTypedJsonErrorAlternatives($response, $components);
    }

    public static function supportsServerJsonErrorAlternatives(Response $response, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsServerJsonErrorAlternatives($response, $components);
    }

    public static function supportsSingleServerJsonError(Response $response, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsSingleServerJsonError($response, $components);
    }

    public static function supportsClientSuccessModelAlternatives(Response $response, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsClientSuccessModelAlternatives($response, $components);
    }

    public static function supportsServerSuccessAlternatives(Operation $operation, string $status, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsServerSuccessAlternatives($operation, $status, $components);
    }

    public static function supportsRawSuccessAlternatives(Response $response): bool
    {
        return (new ResponseRepresentationRules())->supportsRawSuccessAlternatives($response);
    }

    public static function isOpenJsonObject(Schema $schema): bool
    {
        return (new ResponseRepresentationRules())->isOpenJsonObject($schema);
    }

    public static function isInlineObjectReferenceUnion(Schema $schema, Components $components): bool
    {
        return (new ResponseRepresentationRules())->isInlineObjectReferenceUnion($schema, $components);
    }

    public static function supportsErrorAlternatives(Response $response): bool
    {
        return (new ResponseRepresentationRules())->supportsErrorAlternatives($response);
    }

    public static function supportsServerErrorAlternatives(Response $response, Components $components): bool
    {
        return (new ResponseRepresentationRules())->supportsServerErrorAlternatives($response, $components);
    }

    public static function normalize(string $mediaType): string
    {
        return (new ResponseRepresentationRules())->normalize($mediaType);
    }

    public static function kind(string $mediaType): string
    {
        return (new ResponseRepresentationRules())->kind($mediaType);
    }

    public static function singleRawErrorContentType(Response $response): ?string
    {
        return (new ResponseRepresentationRules())->singleRawErrorContentType($response);
    }

    public static function isRawWildcard(string $type, ?Schema $schema): bool
    {
        return (new ResponseRepresentationRules())->isRawWildcard($type, $schema);
    }

    public static function serverRawSuccessContentType(Operation $operation, bool $typedResponses): ?string
    {
        return (new ResponseRepresentationRules())->serverRawSuccessContentType($operation, $typedResponses);
    }
}

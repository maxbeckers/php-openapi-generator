<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

/**
 * Operation data grouped by identity, parameters, request, response, and security.
 */
final readonly class OperationContext
{
    public function __construct(
        public OperationIdentity $identity,
        public OperationParameters $parameters,
        public RequestBodyContext $request,
        public ResponseContext $response,
        public SecurityRequirements $security,
    ) {
    }

    public function hasMultipartFiles(): bool
    {
        return $this->request->hasMultipartFiles();
    }

    public function multipartRequestModelType(): string
    {
        return $this->request->multipartRequestModelType();
    }

    public function jsonRequestModelType(): string
    {
        return $this->request->jsonRequestModelType();
    }

    /**
     * Numeric 4xx/5xx status codes mapped to their generated exception class names.
     *
     * @return array<int, string>
     */
    public function errorExceptionClasses(): array
    {
        return $this->response->errorExceptionClasses();
    }

    /**
     * PHP match-arm conditions (on $statusCode) mapped to the short model name of the documented JSON error payload,
     * ordered from the most to the least specific status key.
     *
     * @return list<array{string, string|null, array<string, string>}>
     */
    public function errorModelArms(): array
    {
        return $this->response->errorModelArms();
    }

    /**
     * PHP return type for method signatures, using short class names.
     */
    public function signatureReturnType(): string
    {
        return $this->response->signatureReturnType();
    }

    /**
     * Status codes whose success response has no content.
     *
     * @return list<int>
     */
    public function emptySuccessCodes(): array
    {
        return $this->response->emptySuccessCodes();
    }

    public function hasEmptyNotModifiedResponse(): bool
    {
        return $this->response->hasEmptyNotModifiedResponse();
    }

    /** @return list<int> */
    public function serverBodylessErrorCodes(): array
    {
        return $this->response->serverBodylessErrorCodes();
    }

    public function hasErrorAlternatives(): bool
    {
        return $this->response->hasErrorAlternatives();
    }

    /** @return array<int, string> */
    public function serverRawErrorContentTypes(): array
    {
        return $this->response->serverRawErrorContentTypes();
    }

    /** @return array<int, array{json: string, raw: string, model: string}> */
    public function serverErrorMediaAlternatives(): array
    {
        return $this->response->serverErrorMediaAlternatives();
    }

    /**
     * The unique representations advertised to the server for this operation.
     *
     * @return list<string>
     */
    public function responseContentTypes(): array
    {
        return $this->response->responseContentTypes();
    }

    public function responseAcceptHeader(): string
    {
        return $this->response->responseAcceptHeader();
    }

    /** @return array<string, list<string>> */
    public function responseContentTypesByStatus(): array
    {
        return $this->response->responseContentTypesByStatus();
    }

    /**
     * @return list<int>
     */
    public function clientServerSentEventSuccessStatuses(): array
    {
        return $this->response->clientServerSentEventSuccessStatuses();
    }

    public function hasClientServerSentEventSuccessResponse(): bool
    {
        return $this->response->hasClientServerSentEventSuccessResponse();
    }

    /** @return list<int> */
    public function clientExclusiveServerSentEventStatuses(): array
    {
        return $this->response->clientExclusiveServerSentEventStatuses();
    }

    /**
     * @return list<int>
     */
    public function serverSentEventSuccessStatuses(): array
    {
        return $this->response->serverSentEventSuccessStatuses();
    }

    public function hasServerSentEventSuccessResponse(): bool
    {
        return $this->response->hasServerSentEventSuccessResponse();
    }

    /** @return list<int> */
    public function serverSentEventMediaSelectionStatuses(): array
    {
        return $this->response->serverSentEventMediaSelectionStatuses();
    }

    public function hasStatusSpecificResponseContentTypes(): bool
    {
        return $this->response->hasStatusSpecificResponseContentTypes();
    }

    public function serverRawSuccessContentType(bool $typedResponses): ?string
    {
        return $this->response->serverRawSuccessContentType($typedResponses);
    }

    public function serverSingleNonDefaultJsonSuccessContentType(): ?string
    {
        return $this->response->serverSingleNonDefaultJsonSuccessContentType();
    }

    /** @return array<int, string> */
    public function serverJsonSuccessContentTypes(): array
    {
        return $this->response->serverJsonSuccessContentTypes();
    }

    /** @return array<int, string> */
    public function clientRawWildcardSuccessTypes(): array
    {
        return $this->response->clientRawWildcardSuccessTypes();
    }

    /** @return array<int, array<string, string>> */
    public function serverMediaAlternatives(): array
    {
        return $this->response->serverMediaAlternatives();
    }

    /** @return array<int, string> */
    public function serverSingleSuccessMediaTypes(): array
    {
        return $this->response->serverSingleSuccessMediaTypes();
    }

    /**
     * @return list<array{string, string|null}>
     */
    public function responseEncodingArms(): array
    {
        return $this->response->responseEncodingArms();
    }

    /**
     * Normalized media types mapped to the generated model or raw-string return type.
     *
     * @return array<string, string>
     */
    public function clientSuccessMediaArms(): array
    {
        return $this->response->clientSuccessMediaArms();
    }

    public function isClientArrayObjectUnionResponseMediaType(string $mediaType): bool
    {
        return $this->response->isClientArrayObjectUnionResponseMediaType($mediaType);
    }

    /** @return array<string, string> */
    public function multiSegmentRequirements(): array
    {
        return $this->parameters->multiSegmentRequirements();
    }

    /** @return array<string, list<string>> */
    public function clientStringSuccessMediaTypes(): array
    {
        return $this->response->clientStringSuccessMediaTypes();
    }

    public function responseArrayDocType(): string
    {
        return $this->response->responseArrayDocType();
    }

    /**
     * Success status codes mapped to short model names, for status-based hydration of union returns.
     *
     * @return array<int, string>
     */
    public function typedSuccessCodes(): array
    {
        return $this->response->typedSuccessCodes();
    }

    /**
     * Short model names mapped to the first success status code returning them.
     *
     * @return array<string, int>
     */
    public function successCodesByType(): array
    {
        return $this->response->successCodesByType();
    }

    /**
     * Status code used by server controllers for a non-null (single-type) result.
     */
    public function primarySuccessCode(): int
    {
        return $this->response->primarySuccessCode();
    }

    /**
     * Exact documented successful response codes with numeric status codes.
     *
     * @return list<int>
     */
    public function documentedSuccessStatusCodes(): array
    {
        return $this->response->documentedSuccessStatusCodes();
    }

    public function hasDefaultSuccessResponse(): bool
    {
        return $this->response->hasDefaultSuccessResponse();
    }

    /**
     * Whether the (single) return type is a generated model rather than a scalar/builtin type.
     */
    public function returnsModel(): bool
    {
        return $this->response->returnsModel();
    }

    /**
     * Short item/return type name without namespace and without "[]".
     */
    public function shortReturnItemType(): string
    {
        return $this->response->shortReturnItemType();
    }

    /**
     * PHP type for an operation body parameter, using short class names.
     */
    public function requestBodySignatureType(): string
    {
        return $this->request->requestBodySignatureType();
    }

    public function requestBodyIsModel(): bool
    {
        return $this->request->requestBodyIsModel();
    }

    public function requestBodyDocType(): ?string
    {
        return $this->request->requestBodyDocType();
    }

    public function requestBodyWireExpression(bool $nullable = false, bool $json = false): string
    {
        return $this->request->requestBodyWireExpression($nullable, $json);
    }

    /**
     * All parameters in declaration order: path, query, header, cookie, then optional body.
     *
     * @return ParameterContext[]
     */
    public function allParams(): array
    {
        return $this->parameters->allParams();
    }
}

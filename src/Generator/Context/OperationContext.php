<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\HttpStatus;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Spec\Operation;

/**
 * All information about a single API operation needed by server/client templates.
 */
readonly class OperationContext
{
    private ResponseRepresentationRules $responseRepresentation;

    /**
     * @param string $operationId Cleaned PHP method name (camelCase)
     * @param string $httpMethod Lowercase HTTP verb
     * @param string $path OAS path string, e.g. /pets/{petId}
     * @param string $phpPath Path as PHP string literal with {$param} placeholders for interpolation
     * @param ParameterContext[] $pathParams Path parameters
     * @param ParameterContext[] $queryParams Query parameters
     * @param ParameterContext[] $headerParams Header parameters
     * @param ParameterContext[] $cookieParams Cookie parameters
     * @param string|null $requestBodyType FQCN or scalar type string, null if no body
     * @param bool $requestBodyRequired
     * @param string|null $requestBodyContentType
     * @param list<string> $requestBodyContentTypes
     * @param string $requestMediaTypeParameterName
     * @param string $multipartFilesParameterName
     * @param string $requestBodyEncoding json, raw, multipart, json-multipart, json-multipart-distinct, raw-multipart, or form
     * @param array<string, array{binary: bool, contentType: string|null, array?: bool, scalarArray?: bool, repeatedScalarArray?: bool, binaryChoice?: bool, repeatedBinaryChoice?: bool, maxItems?: int, binaryObjectChoice?: bool, json?: bool, jsonScalar?: bool, jsonStringObject?: bool, bracketedObject?: bool}> $requestBodyMultipartFields
     * @param array<string, array{type: string, array: bool, required?: bool}> $requestBodyFormFields
     * @param list<string> $requestBodyJsonFields
     * @param string $returnType PHP return type (e.g. 'PetDto', 'PetDto[]', 'void')
     * @param bool $returnsArray Whether the primary return type is an array of models
     * @param string|null $summary
     * @param string|null $description
     * @param bool $deprecated
     * @param string[] $tags
     * @param string[] $successCodes HTTP success status codes e.g. ['200', '201']
     * @param string[] $errorCodes HTTP error status codes
     * @param array<string, string|null> $successResponses Success status code (or 'default') => PHP type, null for no content
     * @param string[] $returnTypes Distinct non-null success payload types
     * @param bool $returnsNullable Whether some success responses have no content while others do
     * @param array<string, string|null> $errorResponses Error status code ('404', '4XX', 'default') => model FQCN, null for no model
     * @param array<string, array<string, string>> $errorMediaModels Exact status and normalized media type => model FQCN
     * @param array<string, array<string, string>> $successMediaResponses Exact success status and normalized media type => PHP type
     * @param array<int, array<string, string>> $serverMediaAlternatives Supported typed server representations
     * @param array<int, string> $serverSingleJsonSuccessModels Exact success status => non-nullable model type
     * @param array<string, array<string, string>> $clientStatusMediaResponses Status-specific model/string representations
     * @param array<int, array<string, true>> $clientArrayObjectUnionMedia JSON media types accepting object or array unions
     * @param list<list<string>>|null $security Alternative security requirements (scheme names), null when not secured
     * @param bool $returnsEnum Whether the operation returns a generated backed enum
     */
    public function __construct(
        public string $operationId,
        public string $httpMethod,
        public string $path,
        public string $phpPath,
        public array $pathParams,
        public array $queryParams,
        public array $headerParams,
        public array $cookieParams,
        public ?string $requestBodyType,
        public bool $requestBodyRequired,
        public string $returnType,
        public bool $returnsArray,
        public ?string $summary,
        public ?string $description,
        public bool $deprecated,
        public array $tags,
        public array $successCodes,
        public array $errorCodes,
        public Operation $operation,
        public array $successResponses = [],
        public array $returnTypes = [],
        public bool $returnsNullable = false,
        public array $errorResponses = [],
        public ?array $security = null,
        public bool $returnsEnum = false,
        public ?string $requestBodyContentType = null,
        public array $requestBodyContentTypes = [],
        public string $requestMediaTypeParameterName = 'requestMediaType',
        public string $requestBodyEncoding = 'json',
        public array $requestBodyMultipartFields = [],
        public bool $requestBodyIsEnum = false,
        public array $requestBodyFormFields = [],
        public array $requestBodyJsonFields = [],
        public string $multipartFilesParameterName = 'multipartFiles',
        public array $errorMediaModels = [],
        public array $successMediaResponses = [],
        public array $serverMediaAlternatives = [],
        ?ResponseRepresentationRules $responseRepresentation = null,
        public array $serverSingleJsonSuccessModels = [],
        public array $clientStatusMediaResponses = [],
        public array $clientArrayObjectUnionMedia = [],
        public bool $unmodeledJsonObjectResponse = false,
        public bool $requestBodyMultipartAllowsAdditionalProperties = false,
        public bool $requestBodyJsonAllowsAdditionalProperties = false,
        public bool $requestBodyAllowsNull = false,
        public bool $requestBodyRequiresJsonObject = false,
        public bool $requestBodyMultipartTypeCheckRequired = true,
        public bool $requestBodyJsonTypeCheckRequired = true,
    ) {
        $this->responseRepresentation = $responseRepresentation ?? new ResponseRepresentationRules();
    }

    public function hasMultipartFiles(): bool
    {
        foreach ($this->requestBodyMultipartFields as $field) {
            if ($field['binary']) {
                return true;
            }
        }

        return false;
    }

    public function multipartRequestModelType(): string
    {
        return explode('|', $this->requestBodyType ?? '')[0];
    }

    public function jsonRequestModelType(): string
    {
        return explode('|', $this->requestBodyType ?? '')[1] ?? '';
    }

    /**
     * Numeric 4xx/5xx status codes mapped to their generated exception class names.
     *
     * @return array<int, string>
     */
    public function errorExceptionClasses(): array
    {
        $classes = [];
        foreach (array_keys($this->errorResponses) as $code) {
            if (HttpStatus::isErrorCode((string) $code)) {
                $classes[(int) $code] = HttpStatus::exceptionClassName((int) $code);
            }
        }
        ksort($classes);

        return $classes;
    }

    /**
     * PHP match-arm conditions (on $statusCode) mapped to the short model name of the documented JSON error payload,
     * ordered from the most to the least specific status key.
     *
     * @return list<array{string, string|null, array<string, string>}>
     */
    public function errorModelArms(): array
    {
        $exact = [];
        $ranges = [];
        $default = [];
        foreach ($this->errorResponses as $code => $type) {
            $code = (string) $code;
            $shortType = $type === null ? null : TypeName::short($type);
            if (ctype_digit($code)) {
                $exact[] = ['$statusCode === ' . (int) $code, $shortType, $this->errorMediaModels[$code] ?? []];
            } elseif (preg_match('/^([1-5])XX$/i', $code, $matches) === 1) {
                $lower = (int) $matches[1] * 100;
                $ranges[] = ['$statusCode >= ' . $lower . ' && $statusCode < ' . ($lower + 100), $shortType, []];
            } elseif ($code === 'default') {
                $default[] = ['true', $shortType, []];
            }
        }

        return [...$exact, ...$ranges, ...$default];
    }

    /**
     * PHP return type for method signatures, using short class names.
     */
    public function signatureReturnType(): string
    {
        if ($this->returnType === 'void' || $this->returnType === 'mixed') {
            return $this->returnType;
        }

        if ($this->returnsArray) {
            return ($this->returnsNullable ? '?' : '') . 'array';
        }

        $types = array_map(
            static fn (string $type): string => TypeName::short($type),
            $this->returnTypes !== [] ? $this->returnTypes : [$this->returnType],
        );

        if (count($types) === 1) {
            if (!$this->returnsNullable) {
                return $types[0];
            }

            return str_contains($types[0], '|') ? $types[0] . '|null' : '?' . $types[0];
        }

        return implode('|', $types) . ($this->returnsNullable ? '|null' : '');
    }

    /**
     * Status codes whose success response has no content.
     *
     * @return list<int>
     */
    public function emptySuccessCodes(): array
    {
        $codes = [];
        foreach ($this->successResponses as $code => $type) {
            if ($type === null && is_numeric($code)) {
                $codes[] = (int) $code;
            }
        }

        return $codes;
    }

    public function hasEmptyNotModifiedResponse(): bool
    {
        $response = $this->operation->responses['304'] ?? null;

        return $response !== null && $response->content === [];
    }

    /** @return list<int> */
    public function serverBodylessErrorCodes(): array
    {
        $codes = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^[45][0-9]{2}$/', (string) $status) === 1 && $response->content === []) {
                $codes[] = (int) $status;
            }
        }

        return $codes;
    }

    public function hasErrorAlternatives(): bool
    {
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                && ($this->responseRepresentation->supportsErrorAlternatives($response)
                    || $this->responseRepresentation->supportsUntypedJsonErrorAlternatives($response))
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    public function serverRawErrorContentTypes(): array
    {
        if ($this->httpMethod === 'head') {
            return [];
        }
        $types = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^[45][0-9]{2}$/', (string) $status) !== 1) {
                continue;
            }
            $type = $this->responseRepresentation->singleRawErrorContentType($response);
            if ($type !== null) {
                $types[(int) $status] = $type;
            }
        }

        return $types;
    }

    /** @return array<int, array{json: string, raw: string, model: string}> */
    public function serverErrorMediaAlternatives(): array
    {
        if ($this->httpMethod === 'head') {
            return [];
        }
        $result = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^[45][0-9]{2}$/', (string) $status) !== 1
                || !$this->responseRepresentation->supportsErrorAlternatives($response)
                || ($this->errorResponses[(string) $status] ?? null) === null
            ) {
                continue;
            }
            $json = null;
            $raw = null;
            foreach ($response->content as $type => $media) {
                if ($this->responseRepresentation->kind((string) $type) === 'json') {
                    $json = $this->responseRepresentation->normalize((string) $type);
                } else {
                    $raw = $this->responseRepresentation->normalize((string) $type);
                }
            }
            if ($json !== null && $raw !== null) {
                $result[(int) $status] = ['json' => $json, 'raw' => $raw, 'model' => $this->errorResponses[(string) $status]];
            }
        }

        return $result;
    }

    /**
     * The unique representations advertised to the server for this operation.
     *
     * @return list<string>
     */
    public function responseContentTypes(): array
    {
        $contentTypes = [];
        foreach ($this->operation->responses as $response) {
            foreach (array_keys($response->content) as $contentType) {
                $normalized = $this->responseRepresentation->normalize((string) $contentType);
                if ($normalized !== '' && !in_array($normalized, $contentTypes, true)) {
                    $contentTypes[] = $normalized;
                }
            }
        }

        return $contentTypes;
    }

    public function responseAcceptHeader(): string
    {
        return implode(', ', $this->responseContentTypes());
    }

    /** @return array<string, list<string>> */
    public function responseContentTypesByStatus(): array
    {
        $result = [];
        foreach ($this->operation->responses as $status => $response) {
            $result[(string) $status] = array_map(
                fn (string $contentType): string => $this->responseRepresentation->normalize($contentType),
                array_keys($response->content),
            );
        }

        return $result;
    }

    /**
     * @return list<int>
     */
    public function clientServerSentEventSuccessStatuses(): array
    {
        $statuses = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^2\d\d$/', (string) $status) !== 1) {
                continue;
            }
            foreach (array_keys($response->content) as $contentType) {
                if ($this->responseRepresentation->normalize((string) $contentType) === 'text/event-stream') {
                    $statuses[] = (int) $status;
                    break;
                }
            }
        }

        return $statuses;
    }

    public function hasClientServerSentEventSuccessResponse(): bool
    {
        return $this->clientServerSentEventSuccessStatuses() !== [];
    }

    /** @return list<int> */
    public function clientExclusiveServerSentEventStatuses(): array
    {
        return array_values(array_filter(
            $this->clientServerSentEventSuccessStatuses(),
            fn (int $status): bool => count($this->operation->responses[$status]->content) === 1,
        ));
    }

    /**
     * @return list<int>
     */
    public function serverSentEventSuccessStatuses(): array
    {
        return $this->clientServerSentEventSuccessStatuses();
    }

    public function hasServerSentEventSuccessResponse(): bool
    {
        return $this->serverSentEventSuccessStatuses() !== [];
    }

    /** @return list<int> */
    public function serverSentEventMediaSelectionStatuses(): array
    {
        $statuses = [];
        foreach ($this->serverMediaAlternatives as $status => $representations) {
            if (($representations['text/event-stream'] ?? null) === 'stream') {
                $statuses[] = (int) $status;
            }
        }

        return $statuses;
    }

    public function hasStatusSpecificResponseContentTypes(): bool
    {
        $allTypes = $this->responseContentTypes();
        foreach ($this->responseContentTypesByStatus() as $types) {
            if ($types !== [] && (array_diff($allTypes, $types) !== [] || array_diff($types, $allTypes) !== [])) {
                return true;
            }
        }

        return false;
    }

    public function serverRawSuccessContentType(bool $typedResponses): ?string
    {
        return $this->responseRepresentation->serverRawSuccessContentType($this->operation, $typedResponses);
    }

    public function serverSingleNonDefaultJsonSuccessContentType(): ?string
    {
        $successResponses = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^2[0-9]{2}$/', (string) $status) === 1 && $response->content !== []) {
                $successResponses[(string) $status] = $response;
            }
        }
        if (count($successResponses) !== 1) {
            return null;
        }

        $response = reset($successResponses);
        if (count($response->content) !== 1) {
            return null;
        }
        $mediaType = $this->responseRepresentation->normalize((string) array_key_first($response->content));

        return $this->responseRepresentation->kind($mediaType) === 'json'
            && $mediaType !== 'application/json' ? $mediaType : null;
    }

    /** @return array<int, string> */
    public function serverJsonSuccessContentTypes(): array
    {
        $types = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^2[0-9]{2}$/', (string) $status) !== 1 || count($response->content) !== 1) {
                continue;
            }
            if (isset($this->serverMediaAlternatives[(int) $status])) {
                continue;
            }
            $type = $this->responseRepresentation->normalize((string) array_key_first($response->content));
            if (!str_contains($type, '*') && $this->responseRepresentation->kind($type) === 'json') {
                $types[(int) $status] = $type;
            }
        }

        return $types;
    }

    /** @return array<int, string> */
    public function clientRawWildcardSuccessTypes(): array
    {
        $result = [];
        foreach ($this->operation->responses as $status => $response) {
            if (preg_match('/^2[0-9]{2}$/', (string) $status) !== 1 || count($response->content) !== 1) {
                continue;
            }
            $type = (string) array_key_first($response->content);
            if ($this->responseRepresentation->isRawWildcard($type, $response->content[$type]->schema)) {
                $result[(int) $status] = $this->responseRepresentation->normalize($type);
            }
        }

        return $result;
    }

    /** @return array<int, array<string, string>> */
    public function serverMediaAlternatives(): array
    {
        return $this->serverMediaAlternatives;
    }

    /** @return array<int, string> */
    public function serverSingleSuccessMediaTypes(): array
    {
        $types = [];
        foreach ($this->serverMediaAlternatives as $status => $representations) {
            if ($status >= 200 && $status < 300 && count($representations) === 1) {
                $types[$status] = (string) array_key_first($representations);
            }
        }

        return $types;
    }

    /**
     * @return list<array{string, string|null}>
     */
    public function responseEncodingArms(): array
    {
        $exact = [];
        $ranges = [];
        $default = [];
        foreach ($this->operation->responses as $status => $response) {
            if ($response->content === []) {
                continue;
            }
            $kinds = array_values(array_unique(array_map(
                fn (string $contentType): string => $this->responseRepresentation->kind($contentType),
                array_keys($response->content),
            )));
            $encoding = count($kinds) === 1 && $kinds[0] !== 'stream' ? $kinds[0] : null;
            $status = (string) $status;
            if (ctype_digit($status)) {
                if ((int) $status < 200 || (int) $status >= 300) {
                    continue;
                }
                $exact[] = ['$statusCode === ' . (int) $status, $encoding];
            } elseif (preg_match('/^[1-5]XX$/i', $status) === 1) {
                continue;
            } elseif ($status === 'default') {
                $default[] = ['true', $encoding];
            }
        }

        return [...$exact, ...$ranges, ...$default];
    }

    /**
     * Normalized media types mapped to the generated model or raw-string return type.
     *
     * @return array<string, string>
     */
    public function clientSuccessMediaArms(): array
    {
        $successStatuses = array_filter(
            $this->successMediaResponses,
            static fn (array $representations): bool => $representations !== [],
        );
        if (count($successStatuses) !== 1) {
            return [];
        }

        $representations = reset($successStatuses);
        $hasStream = in_array('stream', $representations, true);
        if ($hasStream) {
            $representations = array_filter($representations, static fn (string $type): bool => $type !== 'stream');
            if (count($representations) === 1 && str_contains((string) reset($representations), '\\')) {
                return $representations;
            }
        }
        if (count($representations) < 2) {
            return [];
        }
        $modelTypes = array_values(array_unique(array_filter(
            $representations,
            static fn (string $type): bool => str_contains($type, '\\'),
        )));
        $rawTypes = array_values(array_unique(array_filter(
            $representations,
            static fn (string $type): bool => !str_contains($type, '\\'),
        )));
        if ($modelTypes === [] || count($rawTypes) > 1
            || ($rawTypes !== [] && (
                count($modelTypes) !== 1 || !in_array($rawTypes, [['string'], ['object']], true)
            ))
            || count(array_unique(array_values($representations))) < 2
        ) {
            return [];
        }

        return $representations;
    }

    public function isClientArrayObjectUnionResponseMediaType(string $mediaType): bool
    {
        foreach ($this->clientArrayObjectUnionMedia as $mediaTypes) {
            if (isset($mediaTypes[$mediaType])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    public function multiSegmentRequirements(): array
    {
        $requirements = [];
        foreach ($this->pathParams as $parameter) {
            if ($parameter->multiSegment) {
                $requirements[$parameter->wireName] = '[^/]+(?:/[^/]+)*';
            }
        }

        return $requirements;
    }

    /** @return array<string, list<string>> */
    public function clientStringSuccessMediaTypes(): array
    {
        $result = [];
        foreach ($this->operation->responses as $status => $response) {
            $status = (string) $status;
            if ($this->responseRepresentation->supportsClientStringSuccessAlternatives($this->operation, $status)) {
                $result[$status] = array_map(
                    fn (string $mediaType): string => $this->responseRepresentation->normalize($mediaType),
                    array_keys($response->content),
                );
            }
        }

        return $result;
    }

    public function responseArrayDocType(): string
    {
        if ($this->returnType === 'array') {
            $items = array_map(
                static fn (string $type): string => '\\' . substr($type, 0, -2),
                array_values(array_unique(array_filter(
                    $this->clientSuccessMediaArms(),
                    static fn (string $type): bool => str_ends_with($type, '[]') && str_contains($type, '\\'),
                ))),
            );

            return $items === [] ? 'list<mixed>' : 'list<' . implode('|', $items) . '>';
        }

        $item = substr($this->returnType, 0, -2);

        return 'list<' . (str_contains($item, '\\') ? '\\' : '') . $item . '>';
    }

    /**
     * Success status codes mapped to short model names, for status-based hydration of union returns.
     *
     * @return array<int, string>
     */
    public function typedSuccessCodes(): array
    {
        $codes = [];
        foreach ($this->successResponses as $code => $type) {
            if ($type !== null && is_numeric($code)) {
                $codes[(int) $code] = TypeName::short($type);
            }
        }

        return $codes;
    }

    /**
     * Short model names mapped to the first success status code returning them.
     *
     * @return array<string, int>
     */
    public function successCodesByType(): array
    {
        $codes = [];
        foreach ($this->typedSuccessCodes() as $code => $type) {
            $codes[$type] ??= $code;
        }

        return $codes;
    }

    /**
     * Status code used by server controllers for a non-null (single-type) result.
     */
    public function primarySuccessCode(): int
    {
        foreach ($this->successResponses as $code => $type) {
            if ($type !== null && is_numeric($code)) {
                return (int) $code;
            }
        }

        foreach ($this->successCodes as $code) {
            if (is_numeric($code)) {
                return (int) $code;
            }
        }

        return 200;
    }

    /**
     * Exact documented successful response codes with numeric status codes.
     *
     * @return list<int>
     */
    public function documentedSuccessStatusCodes(): array
    {
        $codes = [];
        foreach (array_keys($this->successResponses) as $code) {
            if (ctype_digit((string) $code)) {
                $codes[] = (int) $code;
            }
        }

        return $codes;
    }

    public function hasDefaultSuccessResponse(): bool
    {
        return array_key_exists('default', $this->successResponses);
    }

    /**
     * Whether the (single) return type is a generated model rather than a scalar/builtin type.
     */
    public function returnsModel(): bool
    {
        return str_contains($this->returnType, '\\');
    }

    /**
     * Short item/return type name without namespace and without "[]".
     */
    public function shortReturnItemType(): string
    {
        return TypeName::short(str_ends_with($this->returnType, '[]') ? substr($this->returnType, 0, -2) : $this->returnType);
    }


    /**
     * PHP type for an operation body parameter, using short class names.
     */
    public function requestBodySignatureType(): string
    {
        if ($this->requestBodyType === null) {
            return '';
        }

        $types = array_map(static function (string $type): string {
            if (str_ends_with($type, '[]')) {
                return 'array';
            }

            $parts = explode('\\', $type);

            return (string) end($parts);
        }, explode('|', $this->requestBodyType));
        $type = implode('|', array_values(array_unique($types)));

        if ($this->requestBodyRequired || $type === 'mixed' || $type === 'null' || in_array('null', $types, true)) {
            return $type;
        }

        return str_contains($type, '|') ? $type . '|null' : '?' . $type;
    }

    public function requestBodyIsModel(): bool
    {
        return $this->requestBodyType !== null
            && str_contains($this->requestBodyType, '\\')
            && !str_contains($this->requestBodyType, '|')
            && !str_ends_with($this->requestBodyType, '[]');
    }

    public function requestBodyDocType(): ?string
    {
        if ($this->requestBodyType === null || (!str_contains($this->requestBodyType, '[]') && !in_array('array', explode('|', $this->requestBodyType), true))) {
            return null;
        }
        $types = array_map(static function (string $type): string {
            if ($type === 'array') {
                return 'array<array-key, mixed>';
            }
            if (str_ends_with($type, '[]')) {
                $item = substr($type, 0, -2);

                return 'list<' . (str_contains($item, '\\') ? '\\' : '') . $item . '>';
            }

            return (str_contains($type, '\\') ? '\\' : '') . $type;
        }, explode('|', $this->requestBodyType));
        if (!$this->requestBodyRequired && !in_array('null', $types, true)) {
            $types[] = 'null';
        }

        return implode('|', $types);
    }

    public function requestBodyWireExpression(bool $nullable = false, bool $json = false): string
    {
        $method = $json ? 'toRequestJsonValue()' : 'toRequestArray()';
        if ($this->requestBodyIsModel()) {
            return '$body' . ($nullable ? '?->' : '->') . $method;
        }

        if ($this->requestBodyType !== null && str_ends_with($this->requestBodyType, '[]') && str_contains($this->requestBodyType, '\\')) {
            $expression = 'array_map(static fn($item) => $item->' . $method . ', $body)';

            return $nullable ? '$body !== null ? ' . $expression . ' : null' : $expression;
        }

        return '$body';
    }

    /**
     * All parameters in declaration order: path, query, header, cookie, then optional body.
     *
     * @return ParameterContext[]
     */
    public function allParams(): array
    {
        return array_merge($this->pathParams, $this->queryParams, $this->headerParams, $this->cookieParams);
    }
}

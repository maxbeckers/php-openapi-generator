<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

/**
 * Operation details used to generate webhook publisher and handler contracts.
 */
readonly class WebhookOperationContext
{
    public function __construct(
        public OperationContext $operation,
        public string $providerMethod,
        public string $handlerMethod,
    ) {
    }

    /**
     * PHP type for the webhook payload parameter.
     */
    public function payloadType(): string
    {
        return $this->operation->requestBodyType !== null
            ? $this->operation->requestBodySignatureType()
            : 'mixed';
    }

    /**
     * Status-to-payload mapping used to document webhook acknowledgements.
     */
    public function responseMapping(): string
    {
        $mapping = [];
        foreach ($this->operation->successResponses as $status => $type) {
            $mapping[] = $status . ' => ' . ($type === null ? 'no content' : TypeName::short($type));
        }
        foreach ($this->operation->errorResponses as $status => $type) {
            $mapping[] = $status . ' => ' . ($type === null ? 'no content' : TypeName::short($type));
        }

        return $mapping === [] ? '' : implode(', ', $mapping);
    }

}

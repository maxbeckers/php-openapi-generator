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
            $mapping[] = $status . ' => ' . ($type === null ? 'no content' : $this->shortType($type));
        }
        foreach ($this->operation->errorResponses as $status => $type) {
            $mapping[] = $status . ' => ' . ($type === null ? 'no content' : $this->shortType($type));
        }

        return $mapping === [] ? '' : implode(', ', $mapping);
    }

    private function shortType(string $type): string
    {
        return implode('|', array_map(static function (string $member): string {
            $isArray = str_ends_with($member, '[]');
            $name = $isArray ? substr($member, 0, -2) : $member;
            $parts = explode('\\', $name);

            return (string) end($parts) . ($isArray ? '[]' : '');
        }, explode('|', $type)));
    }
}

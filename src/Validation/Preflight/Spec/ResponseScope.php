<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\Response;

final readonly class ResponseScope
{
    private const SUCCESS_STATUS_PATTERN = '/^2\d\d$/';
    private const ERROR_STATUS_PATTERN = '/^[45][0-9]{2}$/';

    public function __construct(
        public OperationScope $operation,
        public string $status,
        public Response $response,
        public string $pointer,
        public bool $serverSuccessAlternatives,
        public bool $serverJsonErrorAlternatives,
    ) {
    }

    public static function isErrorStatus(string $status): bool
    {
        return preg_match(self::ERROR_STATUS_PATTERN, $status) === 1;
    }

    public function isSuccess(): bool
    {
        return preg_match(self::SUCCESS_STATUS_PATTERN, $this->status) === 1;
    }

    public function isError(): bool
    {
        return self::isErrorStatus($this->status);
    }

    public function isHead(): bool
    {
        return $this->operation->method === 'head';
    }
}

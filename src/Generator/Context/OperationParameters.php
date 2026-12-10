<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class OperationParameters
{
    /**
     * @param array<ParameterContext> $path
     * @param array<ParameterContext> $query
     * @param array<ParameterContext> $header
     * @param array<ParameterContext> $cookie
     */
    public function __construct(
        public array $path,
        public array $query,
        public array $header,
        public array $cookie,
    ) {
    }

    /** @return array<string, string> */
    public function multiSegmentRequirements(): array
    {
        $requirements = [];
        foreach ($this->path as $parameter) {
            if ($parameter->serialization->multiSegment) {
                $requirements[$parameter->identity->wireName] = '[^/]+(?:/[^/]+)*';
            }
        }

        return $requirements;
    }


    /**
     * All parameters in declaration order: path, query, header, cookie, then optional body.
     *
     * @return ParameterContext[]
     */
    public function allParams(): array
    {
        return array_merge($this->path, $this->query, $this->header, $this->cookie);
    }

}

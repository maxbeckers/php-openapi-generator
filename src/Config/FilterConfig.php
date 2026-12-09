<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class FilterConfig
{
    /** @var string[] */
    public array $includeTags = [];

    /** @var string[] */
    public array $excludeTags = [];

    /** @var string[] */
    public array $includeOperationIds = [];

    /** @var string[] */
    public array $excludeOperationIds = [];

    /** @var string[] */
    public array $includePaths = [];

    /** @var string[] */
    public array $excludePaths = [];

    public function __clone()
    {
        $includeTags = $this->includeTags;
        $excludeTags = $this->excludeTags;
        $includeOperationIds = $this->includeOperationIds;
        $excludeOperationIds = $this->excludeOperationIds;
        $includePaths = $this->includePaths;
        $excludePaths = $this->excludePaths;

        unset(
            $this->includeTags,
            $this->excludeTags,
            $this->includeOperationIds,
            $this->excludeOperationIds,
            $this->includePaths,
            $this->excludePaths,
        );

        $this->includeTags = $includeTags;
        $this->excludeTags = $excludeTags;
        $this->includeOperationIds = $includeOperationIds;
        $this->excludeOperationIds = $excludeOperationIds;
        $this->includePaths = $includePaths;
        $this->excludePaths = $excludePaths;
    }
}

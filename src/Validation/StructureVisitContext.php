<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use Closure;

final readonly class StructureVisitContext
{
    /**
     * @param Closure(string): array{?string, string}|null $source
     * @param array<string, StructureNodeRule> $rules
     */
    public function __construct(
        public DiagnosticBag $diagnostics,
        public ?string $document,
        public ?Closure $source,
        public bool $openApi32,
        public array $rules,
    ) {
    }

    /**
     * @param callable(string): array{?string, string}|null $source
     */
    public static function from(
        DiagnosticBag $diagnostics,
        ?string $document,
        ?callable $source,
        bool $openApi32,
    ): self {
        return new self(
            $diagnostics,
            $document,
            $source !== null ? Closure::fromCallable($source) : null,
            $openApi32,
            StructureNodeRuleRegistry::forVersion($openApi32),
        );
    }
}

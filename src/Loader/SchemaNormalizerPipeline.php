<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class SchemaNormalizerPipeline
{
    /** @var list<class-string<SchemaNormalizer>> */
    private array $normalizers;

    /** @var list<class-string<SchemaNormalizer>> */
    private array $nullableUnionNormalizers;

    /**
     * @param list<class-string<SchemaNormalizer>>|null $normalizers
     * @param list<class-string<SchemaNormalizer>>|null $nullableUnionNormalizers
     */
    public function __construct(?array $normalizers = null, ?array $nullableUnionNormalizers = null)
    {
        $this->normalizers = $normalizers ?? [RedundantStringUnion::class];
        $this->nullableUnionNormalizers = $nullableUnionNormalizers ?? [
            NullableBooleanUnion::class,
            NullableBoundedIntegerUnion::class,
            NullableStringEnumUnion::class,
        ];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public function normalize(array $schema, bool $normalizeNullableUnions = false): array
    {
        foreach ($this->normalizers as $normalizer) {
            $schema = $normalizer::normalize($schema);
        }

        if ($normalizeNullableUnions) {
            foreach ($this->nullableUnionNormalizers as $normalizer) {
                $schema = $normalizer::normalize($schema);
            }
        }

        return $schema;
    }
}

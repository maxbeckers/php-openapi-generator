<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class ReferenceCycleGuard
{
    /**
     * @param list<string> $activeReferences
     */
    public static function assertNoExternalCycle(string $targetId, array $activeReferences, bool $isExternal): void
    {
        if ($isExternal) {
            self::assertNoCycle($targetId, $activeReferences);
        }
    }

    /**
     * @param list<string> $activeReferences
     */
    public static function assertNoCycle(string $targetId, array $activeReferences): void
    {
        $cycleStart = array_search($targetId, $activeReferences, true);
        if ($cycleStart === false) {
            return;
        }

        $chain = [...array_slice($activeReferences, $cycleStart), $targetId];

        throw new ReferenceResolutionException(
            sprintf('Circular external $ref detected: %s', implode(' -> ', $chain)),
        );
    }
}

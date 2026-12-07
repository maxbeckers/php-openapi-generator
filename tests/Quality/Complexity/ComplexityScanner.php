<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Measures file length, method length and method parameter count of PHP sources.
 */
final class ComplexityScanner
{
    /**
     * @return list<CodeMetric>
     */
    public function scanDirectory(string $directory): array
    {
        $metrics = [];
        foreach ($this->phpFiles($directory) as $file) {
            $subject = $this->relativePath($directory, $file);
            $metrics = [...$metrics, ...$this->scanSource($subject, (string) file_get_contents($file->getPathname()))];
        }

        return $metrics;
    }

    /**
     * @return list<CodeMetric>
     */
    public function scanSource(string $subject, string $source): array
    {
        $metrics = [new CodeMetric($subject, CodeMetric::FILE_LINES, substr_count($source, "\n") + 1)];
        $tokens = token_get_all($source);
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION) {
                $metrics = [...$metrics, ...$this->scanFunction($subject, $tokens, $index)];
            }
        }

        return $metrics;
    }

    /**
     * @param array<int, mixed> $tokens
     *
     * @return list<CodeMetric>
     */
    private function scanFunction(string $subject, array $tokens, int $functionIndex): array
    {
        $nameIndex = $this->nextSignificant($tokens, $functionIndex + 1);
        if (!is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
            return [];
        }
        [$parameterCount, $signatureEnd] = $this->countParameters($tokens, $nameIndex);
        $bodyStart = $this->findBodyStart($tokens, $signatureEnd);
        if ($bodyStart === null) {
            return [];
        }
        $methodSubject = $subject . '::' . $tokens[$nameIndex][1];
        $length = $this->lineOf($tokens, $this->findBodyEnd($tokens, $bodyStart)) - $tokens[$functionIndex][2] + 1;

        return [
            new CodeMetric($methodSubject, CodeMetric::METHOD_LINES, $length),
            new CodeMetric($methodSubject, CodeMetric::METHOD_PARAMETERS, $parameterCount),
        ];
    }

    /**
     * @param array<int, mixed> $tokens
     *
     * @return array{int, int} parameter count and index of the closing parenthesis
     */
    private function countParameters(array $tokens, int $nameIndex): array
    {
        $depth = 0;
        $count = 0;
        for ($index = $nameIndex; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            if ($token === '(') {
                $depth++;
            } elseif ($token === ')' && --$depth === 0) {
                return [$count, $index];
            } elseif ($depth === 1 && is_array($token) && $token[0] === T_VARIABLE) {
                $count++;
            }
        }

        return [$count, $index];
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function findBodyStart(array $tokens, int $from): ?int
    {
        for ($index = $from; $index < count($tokens); $index++) {
            if ($tokens[$index] === ';') {
                return null;
            }
            if ($tokens[$index] === '{') {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function findBodyEnd(array $tokens, int $bodyStart): int
    {
        $depth = 0;
        for ($index = $bodyStart; $index < count($tokens); $index++) {
            $depth += $this->braceDelta($tokens[$index]);
            if ($depth === 0) {
                return $index;
            }
        }

        return $index - 1;
    }

    private function braceDelta(mixed $token): int
    {
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            return 1;
        }

        return $token === '}' ? -1 : 0;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function lineOf(array $tokens, int $index): int
    {
        for (; $index > 0; $index--) {
            if (is_array($tokens[$index])) {
                return $tokens[$index][2] + substr_count($tokens[$index][1], "\n");
            }
        }

        return 1;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function nextSignificant(array $tokens, int $index): int
    {
        while (isset($tokens[$index]) && is_array($tokens[$index]) && $tokens[$index][0] === T_WHITESPACE) {
            $index++;
        }

        return $index;
    }

    /**
     * @return list<SplFileInfo>
     */
    private function phpFiles(string $directory): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file;
            }
        }
        usort($files, static fn (SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));

        return $files;
    }

    private function relativePath(string $directory, SplFileInfo $file): string
    {
        return str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($directory, '/\\')) + 1));
    }
}

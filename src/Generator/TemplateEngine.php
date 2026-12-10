<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use MaxBeckers\OpenApiGenerator\Generator\Context\PhpExportable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Thin wrapper around Twig that loads templates from the versioned template
 * directory (e.g. templates/php82/), with a fallback to the highest available
 * version not newer than the target, or the highest available version if none qualify.
 */
class TemplateEngine
{
    private Environment $twig;

    /**
     * @param string               $templateBasePath Absolute path to the templates/ directory
     * @param string               $phpVersion       Target PHP version, e.g. "8.5" or "8.4.22"
     * @param array<string, mixed> $globals          Shared Twig globals available in every template
     */
    public function __construct(string $templateBasePath, string $phpVersion, array $globals = [])
    {
        $versionedDir = $this->resolveTemplateDir($templateBasePath, $phpVersion);

        if ($versionedDir === null) {
            throw new InvalidArgumentException(sprintf(
                'Template directory not found for PHP %s under %s',
                $phpVersion,
                $templateBasePath
            ));
        }

        $loader = new FilesystemLoader($versionedDir);

        $this->twig = new Environment($loader, [
            'autoescape'       => false,
            'strict_variables' => true,
            'trim_blocks'      => true,
        ]);

        $defaultGlobals = [
            'generationMeta' => [
                'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
                'openapiVersion' => null,
                'apiVersion' => null,
                'generatorVersion' => null,
            ],
        ];

        foreach (array_merge($defaultGlobals, $globals) as $name => $value) {
            $this->twig->addGlobal($name, $value);
        }

        $this->registerFilters();
    }

    /**
     * Render a template file with the given context variables.
     *
     * @param array<string, mixed> $context
     */
    public function render(string $templateName, array $context): string
    {
        return $this->twig->render($templateName, $context);
    }

    // -------------------------------------------------------------------------
    // Custom Twig filters / functions
    // -------------------------------------------------------------------------

    private function registerFilters(): void
    {
        $this->twig->addFilter(new TwigFilter('php_doc', static fn (string $text): string => str_replace('*/', '* /', $text)));

        // camel_case: converts "foo_bar" or "FooBar" to "fooBar"
        $this->twig->addFilter(new TwigFilter('camel_case', function (string $input): string {
            $words = preg_split('/[^a-zA-Z0-9]+/', $input) ?: [$input];
            $result = array_map('ucfirst', $words);

            return lcfirst(implode('', $result));
        }));

        // pascal_case: converts "foo_bar" to "FooBar"
        $this->twig->addFilter(new TwigFilter('pascal_case', function (string $input): string {
            $words = preg_split('/[^a-zA-Z0-9]+/', $input) ?: [$input];

            return implode('', array_map('ucfirst', $words));
        }));

        // php_export: like var_export but returns the string
        $this->twig->addFilter(new TwigFilter('php_export', function (mixed $value): string {
            return var_export($this->normalizePhpExportValue($value), true);
        }));

        $this->twig->addFilter(new TwigFilter('php_export_array', function (mixed $value): string {
            $value = $this->normalizePhpExportValue($value);

            return is_array($value) ? $this->exportPhpArray($value) : var_export($value, true);
        }));

        $this->twig->addFilter(new TwigFilter('php_export_inline', fn (mixed $value): string => $this->exportPhpInline($value)));

        $this->twig->addFilter(new TwigFilter(
            'pcre_regex',
            static fn (string $pattern): string => RegexPattern::toPcre($pattern),
        ));

        $this->twig->addFilter(new TwigFilter('php_fqcn', static function (string $className): string {
            return '\\' . ltrim($className, '\\');
        }));
    }

    private function exportPhpInline(mixed $value): string
    {
        if ($value instanceof PhpExportable) {
            return $this->exportPhpInline($value->toArray());
        }
        if (!is_array($value)) {
            return match ($value) {
                null => 'null',
                true => 'true',
                false => 'false',
                default => var_export($value, true),
            };
        }

        $list = array_is_list($value);
        $items = [];
        foreach ($value as $key => $item) {
            $items[] = ($list ? '' : $this->exportPhpInline($key) . ' => ') . $this->exportPhpInline($item);
        }

        return '[' . implode(', ', $items) . ']';
    }

    private function normalizePhpExportValue(mixed $value): mixed
    {
        if ($value instanceof PhpExportable) {
            return $this->normalizePhpExportValue($value->toArray());
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->normalizePhpExportValue($item);
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function exportPhpArray(array $value, int $depth = 0): string
    {
        if ($value === []) {
            return '[]';
        }

        $lines = [];
        foreach ($value as $key => $item) {
            $exportedKey = is_int($key) ? (string) $key : var_export($key, true);
            $exportedValue = match (true) {
                is_array($item) => $this->exportPhpArray($item, $depth + 1),
                $item === null => 'null',
                is_bool($item) => $item ? 'true' : 'false',
                default => var_export($item, true),
            };
            $lines[] = str_repeat(' ', 8 + $depth * 4) . $exportedKey . ' => ' . $exportedValue . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . str_repeat(' ', 4 + $depth * 4) . ']';
    }

    private function resolveTemplateDir(string $templateBasePath, string $phpVersion): ?string
    {
        $requestedVersion = $this->normalizePhpVersion($phpVersion);
        $exactDir = $templateBasePath . DIRECTORY_SEPARATOR . 'php' . $requestedVersion;

        if (is_dir($exactDir)) {
            return $exactDir;
        }

        $requestedVersionValue = $this->versionToInt($requestedVersion);
        $bestMatch = null;
        $bestMatchValue = null;
        $highestMatch = null;
        $highestMatchValue = null;

        foreach (glob($templateBasePath . DIRECTORY_SEPARATOR . 'php*', GLOB_ONLYDIR) ?: [] as $candidateDir) {
            if (!preg_match('/php(\d+)(\d+)$/', basename($candidateDir), $matches)) {
                continue;
            }

            $candidateVersion = $matches[1] . $matches[2];
            $candidateValue = $this->versionToInt($candidateVersion);

            if ($candidateValue <= $requestedVersionValue && ($bestMatchValue === null || $candidateValue > $bestMatchValue)) {
                $bestMatch = $candidateDir;
                $bestMatchValue = $candidateValue;
            }

            if ($highestMatchValue === null || $candidateValue > $highestMatchValue) {
                $highestMatch = $candidateDir;
                $highestMatchValue = $candidateValue;
            }
        }

        return $bestMatch ?? $highestMatch;
    }

    private function normalizePhpVersion(string $phpVersion): string
    {
        if (preg_match('/^(\d+)\.(\d+)/', trim($phpVersion), $matches) === 1) {
            return $matches[1] . $matches[2];
        }

        return preg_replace('/\D+/', '', $phpVersion) ?: $phpVersion;
    }

    private function versionToInt(string $phpVersion): int
    {
        if (strlen($phpVersion) >= 2) {
            $major = (int) substr($phpVersion, 0, 1);
            $minor = (int) substr($phpVersion, 1);

            return ($major * 100) + $minor;
        }

        return (int) $phpVersion;
    }
}

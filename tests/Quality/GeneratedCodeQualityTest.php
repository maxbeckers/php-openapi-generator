<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Quality;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GeneratedCodeQualityTest extends TestCase
{
    #[Group('quality')]
    public function testGeneratedCodePassesStaticAnalysisAndFormatting(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $phpstan = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR
            . 'phpstan' . DIRECTORY_SEPARATOR . 'phpstan' . DIRECTORY_SEPARATOR . 'phpstan.phar';
        $fixer = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'php-cs-fixer';

        if (!is_file($phpstan) || !is_file($fixer)) {
            self::markTestSkipped('Install PHPStan and PHP-CS-Fixer to run generated-code quality checks.');
        }

        $command = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($projectRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Quality'
                . DIRECTORY_SEPARATOR . 'check-generated.php');
        exec($command . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode("\n", $output));
    }

    public function testClassStyleRulesDetectMethodSpacingAndOrdering(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $fixer = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'php-cs-fixer';
        if (!is_file($fixer)) {
            self::markTestSkipped('Install PHP-CS-Fixer to test generated model style rules.');
        }

        $path = tempnam(sys_get_temp_dir(), 'model-style-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary model file.');
        }

        $methods = [
            'valid' => "    public static function create(): void\n    {\n        \$value = 1;\n    }\n\n    public function run(): void\n    {\n        \$value = 1;\n    }\n\n    private function helper(): void\n    {\n        \$value = 1;\n    }\n",
            'class_attributes_separation' => "    public function first(): void\n    {\n        \$value = 1;\n    }\n    public function second(): void\n    {\n        \$value = 1;\n    }\n",
            'ordered_class_elements' => "    private function helper(): void\n    {\n        \$value = 1;\n    }\n\n    public function run(): void\n    {\n        \$value = 1;\n    }\n",
            'public_static_order' => "    public function run(): void\n    {\n        \$value = 1;\n    }\n\n    public static function create(): void\n    {\n        \$value = 1;\n    }\n",
        ];

        try {
            foreach ($methods as $rule => $body) {
                if (file_put_contents($path, "<?php\n\ndeclare(strict_types=1);\n\nclass Model\n{\n" . $body . "}\n") === false) {
                    throw new RuntimeException('Unable to write the temporary model file.');
                }
                $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixer)
                    . ' fix --dry-run --verbose --path-mode=override --config='
                    . escapeshellarg(__DIR__ . DIRECTORY_SEPARATOR . '.php-cs-fixer.generated.php')
                    . ' ' . escapeshellarg($path);
                $output = [];
                exec($command . ' 2>&1', $output, $exitCode);

                if ($rule === 'valid') {
                    self::assertSame(0, $exitCode, implode("\n", $output));
                    continue;
                }
                self::assertSame(8, $exitCode, implode("\n", $output));
                $expectedRule = $rule === 'public_static_order' ? 'ordered_class_elements' : $rule;
                self::assertStringContainsString($expectedRule, implode("\n", $output));
            }
        } finally {
            unlink($path);
        }
    }
}

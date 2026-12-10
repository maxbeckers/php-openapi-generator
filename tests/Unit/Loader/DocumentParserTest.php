<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\DocumentParser;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use PHPUnit\Framework\TestCase;

final class DocumentParserTest extends TestCase
{
    public function testParsesYamlAndJsonDocumentsAsArrays(): void
    {
        $parser = new DocumentParser();

        self::assertSame(
            'Split API',
            $parser->parse(__DIR__ . '/../../Fixtures/split-spec/openapi.yaml')['info']['title'],
        );
        $json = $parser->parse(__DIR__ . '/../../Fixtures/split-spec/components/models.json');
        self::assertSame('object', $json['components']['schemas']['User']['type']);
    }

    public function testRejectsDocumentsThatDoNotContainAnArray(): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'openapi-document-');
        self::assertNotFalse($temporaryFile);

        try {
            file_put_contents($temporaryFile, 'scalar');
            $this->expectException(ReferenceResolutionException::class);
            $this->expectExceptionMessage('must contain an object or array');

            (new DocumentParser())->parse($temporaryFile);
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    public function testMalformedJsonHasActionableError(): void
    {
        $this->assertMalformedDocument('json', '{"type":');
    }

    public function testMalformedYamlHasActionableError(): void
    {
        $this->assertMalformedDocument('yaml', "type: object\n  invalid: indentation\n");
    }

    private function assertMalformedDocument(string $extension, string $contents): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'openapi-document-');
        self::assertNotFalse($temporaryFile);
        $documentPath = $temporaryFile . '.' . $extension;
        self::assertTrue(rename($temporaryFile, $documentPath));

        try {
            self::assertNotFalse(file_put_contents($documentPath, $contents));
            $this->expectException(ReferenceResolutionException::class);
            $this->expectExceptionMessage('Unable to parse OpenAPI document');

            (new DocumentParser())->parse($documentPath);
        } finally {
            if (is_file($documentPath)) {
                unlink($documentPath);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CorpusSupportTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'openapi-corpus-');
        file_put_contents($this->file, 'pinned input');
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testVerifiedCachedInputsDoNotRequireNetwork(): void
    {
        $checksum = hash('sha256', 'pinned input');
        CorpusSupport::verifyInput($this->file, $checksum);
        CorpusSupport::download('https://invalid.example/not-contacted', $this->file, $checksum);

        self::assertSame('pinned input', file_get_contents($this->file));
    }

    public function testCorruptedCacheIsRejectedRatherThanTrustedOrSilentlyReplaced(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Checksum mismatch');

        CorpusSupport::download('https://invalid.example/not-contacted', $this->file, str_repeat('0', 64));
    }

    public function testOfflineChecksRejectMissingInputs(): void
    {
        unlink($this->file);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Run composer corpus:download first');

        CorpusSupport::verifyInput($this->file, hash('sha256', 'pinned input'));
    }

    public function testSnapshotsAreIndependentOfAbsolutePathsAndDiagnosticInsertionOrder(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('reference.invalid', 'error', '/z', 'Unsupported.', 'Fix.', 'C:\\local\\spec.yaml'));
        $bag->add(new Diagnostic('feature.unsupported', 'error', '/a', 'Unsupported.', 'Fix.', '/ci/spec.yaml'));

        self::assertSame([
            'error feature.unsupported /a',
            'error reference.invalid /z',
        ], CorpusSupport::snapshot($bag));
    }

    public function testUnreadableDocumentsCannotBecomeExpectedUnsupportedBaselines(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('document.unreadable', 'error', '', 'Parsing failed.', 'Fix.'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must parse successfully');

        CorpusSupport::snapshot($bag);
    }

    /** @param list<string> $actual */
    #[DataProvider('changedSnapshots')]
    public function testBothRegressionsAndSupportImprovementsRequireReview(array $actual): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corpus diagnostics changed');

        CorpusSupport::assertSnapshot(['error reference.invalid /a'], $actual);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function changedSnapshots(): iterable
    {
        yield 'missing' => [[]];
        yield 'added' => [['error reference.invalid /a', 'error reference.invalid /b']];
        yield 'new pointer' => [['error reference.invalid /b']];
        yield 'changed severity' => [['warning reference.invalid /a']];
        yield 'changed code' => [['error structure.type /a']];
    }

    public function testIdenticalSnapshotsPass(): void
    {
        CorpusSupport::assertSnapshot(['error reference.invalid /a'], ['error reference.invalid /a']);
        $this->addToAssertionCount(1);
    }

    public function testManifestUsesPinnedRedistributableInputsWithExplicitExpectations(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['github', 'openai', 'adyen'], array_keys($manifest));
        foreach ($manifest as $id => $entry) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $entry['revision']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $entry['sha256']);
            self::assertStringContainsString('/' . $entry['revision'] . '/', $entry['url']);
            self::assertStringContainsString('/' . $entry['revision'] . '/', $entry['licenseUrl']);
            self::assertStringStartsWith('https://raw.githubusercontent.com/', $entry['url']);
            self::assertSame('MIT', $entry['license']);
            self::assertContains($entry['support'], ['supported', 'unsupported']);
            self::assertNotEmpty($entry['reason']);
            if ($entry['support'] === 'unsupported') {
                $expectedFile = __DIR__ . '/expected/' . $id . '.json';
                self::assertFileExists($expectedFile);
                $rows = json_decode(file_get_contents($expectedFile), true, 512, JSON_THROW_ON_ERROR);
                self::assertNotEmpty($rows);
                $snapshots = array_is_list($rows) ? ['server-contracts' => $rows] : $rows;
                foreach ($snapshots as $snapshot) {
                    self::assertIsArray($snapshot);
                    $sorted = $snapshot;
                    sort($sorted, SORT_STRING);
                    self::assertSame($sorted, $snapshot);
                }
            }
        }
    }

    public function testWorkflowDoesNotAddDownloadsToOrdinaryBuilds(): void
    {
        $workflow = (new YamlParser())->parsePlainArray(file_get_contents(
            dirname(__DIR__, 2) . '/.github/workflows/corpus.yml',
        ));

        self::assertSame(['workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame(['github', 'openai', 'adyen'], $workflow['jobs']['corpus']['strategy']['matrix']['spec']);
        $steps = $workflow['jobs']['corpus']['steps'];
        $commands = array_column($steps, 'run');
        self::assertContains('composer corpus:download -- ${{ matrix.spec }}', $commands);
        self::assertContains('composer check-corpus -- ${{ matrix.spec }}', $commands);
    }

    public function testLongCorpusRunsDisableOnlyTheirOwnComposerTimeout(): void
    {
        $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Composer\\Config::disableProcessTimeout', $composer['scripts']['check-corpus'][0]);
        self::assertSame('Composer\\Config::disableProcessTimeout', $composer['scripts']['corpus:download'][0]);
        self::assertArrayNotHasKey('process-timeout', $composer['config']);
    }
}

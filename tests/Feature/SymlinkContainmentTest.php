<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Core\Logger;
use MdViewer\Files\FileManager;
use MdViewer\Files\MarkdownRepository;
use MdViewer\Tests\TestCase;

/**
 * A symlink inside the corpus is a tunnel: scan()/tree() used to follow it and
 * list files outside the browse root, and ensureParentDirs()/createFolder()
 * created directories through it. Links are now skipped by the walkers and the
 * directory chain is checked segment by segment (a link that resolves back
 * inside the root — the documented content/ layout — still works).
 */
final class SymlinkContainmentTest extends TestCase
{
    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outside = $this->tmpRoot . '/outside';
        @mkdir($this->outside, 0o777, true);
        file_put_contents($this->outside . '/secret.md', "# outside secret\n");
    }

    private function link(string $target, string $linkPath): bool
    {
        if (!@symlink($target, $linkPath)) {
            self::markTestSkipped('symlinks are not permitted here (Windows needs a privilege); CI covers this');
        }

        return true;
    }

    private function repository(): MarkdownRepository
    {
        return new MarkdownRepository($this->config(), new Logger(null, $this->tmpRoot . '/storage'));
    }

    private function fileManager(): FileManager
    {
        $config = $this->config();
        $logger = new Logger($config, $this->tmpRoot . '/storage');

        return new FileManager($config, new MarkdownRepository($config, $logger), $logger);
    }

    public function testScanAndTreeSkipSymlinksInsideTheCorpus(): void
    {
        $this->writeContent('index.md', "# Home\n");
        $this->link($this->outside, $this->tmpRoot . '/content/escape');

        $paths = array_column($this->repository()->scan(), 'path');
        self::assertSame(['index.md'], $paths, 'scan must not follow a symlink out of the root');

        $tree = $this->fileManager()->tree();
        $treePaths = array_merge(
            array_column($tree['directories'], 'path'),
            array_column($tree['files'], 'path'),
        );
        self::assertNotContains('escape', $treePaths);
        self::assertNotContains('escape/secret.md', $treePaths);
        self::assertContains('index.md', $treePaths);
    }

    public function testWriteThroughASymlinkOutsideTheRootIsRefused(): void
    {
        $this->link($this->outside, $this->tmpRoot . '/content/escape');

        $result = $this->fileManager()->write('escape/new.md', "# nope\n", 'tester');

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(400, $result['status'] ?? null);
        self::assertFileDoesNotExist($this->outside . '/new.md');
    }

    public function testCreateFolderThroughASymlinkOutsideTheRootIsRefused(): void
    {
        $this->link($this->outside, $this->tmpRoot . '/content/escape');

        $result = $this->fileManager()->createFolder('escape/newdir', 'tester');

        self::assertFalse($result['ok'] ?? true);
        self::assertDirectoryDoesNotExist($this->outside . '/newdir');
    }

    public function testSymlinkThatStaysInsideTheRootStillWorks(): void
    {
        $this->writeContent('real/keep.md', "# keep\n");
        $this->link($this->tmpRoot . '/content/real', $this->tmpRoot . '/content/alias');

        $result = $this->fileManager()->write('alias/new.md', "# via alias\n", 'tester');

        self::assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? ''));
        self::assertFileExists($this->tmpRoot . '/content/real/new.md');
    }

    public function testMediaValidatorRefusesASymlinkWithAnotherExtension(): void
    {
        $this->writeContent('img/ok.png', "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 8));
        // link named .svg pointing at a .png: the extension changes on resolution
        $this->link($this->tmpRoot . '/content/img/ok.png', $this->tmpRoot . '/content/img/link.svg');

        $validator = $this->repository()->validator();

        self::assertNotNull($validator->validateMedia('img/ok.png', $this->tmpRoot . '/content'));
        self::assertNull($validator->validateMedia('img/link.svg', $this->tmpRoot . '/content'));
    }
}

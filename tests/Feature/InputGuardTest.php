<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Api\RenderError;
use MdViewer\Api\RenderService;
use MdViewer\Core\Logger;
use MdViewer\Files\MarkdownRepository;
use MdViewer\Files\Uploader;
use MdViewer\Markdown\InputGuard;
use MdViewer\Tests\TestCase;

/**
 * A single 100 kB line of inline Markdown parses for seconds (measured on PHP
 * 8.5.14 / commonmark 2.10.15: ~10 s for `*b* `, ~5.6 s for links). User input
 * with a line over 4000 bytes is refused before the parser sees it.
 */
final class InputGuardTest extends TestCase
{
    public function testLineAtTheLimitIsAccepted(): void
    {
        self::assertTrue(InputGuard::accepts(str_repeat('a', InputGuard::MAX_LINE_LENGTH)));
        self::assertTrue(InputGuard::accepts(str_repeat('a', InputGuard::MAX_LINE_LENGTH) . "\nshort"));
    }

    public function testLineOverTheLimitIsRejectedWithItsNumber(): void
    {
        self::assertSame(2, InputGuard::tooLongLine("ok\n" . str_repeat('a', InputGuard::MAX_LINE_LENGTH + 1)));
        self::assertNull(InputGuard::tooLongLine("ok\nshort\n"));
    }

    public function testCrLfLinesAreCountedSeparately(): void
    {
        self::assertSame(2, InputGuard::tooLongLine("a\r\n" . str_repeat('b', InputGuard::MAX_LINE_LENGTH + 1) . "\r\nc"));
    }

    public function testMachineRenderRefusesALongInlineLineBeforeParsing(): void
    {
        $service = new RenderService();
        $payload = str_repeat('*b* ', 30000); // 120 kB on one line
        $started = microtime(true);
        try {
            $service->process($payload, 'markdown');
            self::fail('a line over the limit must be refused');
        } catch (RenderError $error) {
            self::assertSame('line_too_long', $error->errorCode());
            self::assertSame(413, $error->statusCode());
        }
        self::assertLessThan(2.0, microtime(true) - $started, 'the guard must answer before the parser runs');
    }

    public function testPlainTextFormatIsNotSubjectToTheMarkdownLineLimit(): void
    {
        $fragment = (new RenderService())->process(str_repeat('a', 5000), 'text');

        self::assertSame('text', $fragment->format);
    }

    public function testUploaderRefusesALongLineAndWritesNothing(): void
    {
        $config = $this->config(['DISABLE_UPLOAD' => false]);
        $logger = new Logger($config, $this->tmpRoot . '/storage');
        $uploader = new Uploader($config, new MarkdownRepository($config, $logger), $logger);

        $result = $uploader->saveMarkdown("# t\n" . str_repeat('x', 4001) . "\n", 'doc.md', '', 'tester');

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(413, $result['status'] ?? null);
        self::assertSame([], glob($this->tmpRoot . '/content/*.md') ?: [], 'the rejected upload must not create a file');
    }
}

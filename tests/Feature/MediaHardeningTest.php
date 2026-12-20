<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Core\App;
use MdViewer\Core\Response;
use MdViewer\Http\Controllers\MediaController;
use MdViewer\Tests\TestCase;

/**
 * Media served through ?media= must be what its extension claims: SVG stays an
 * attachment, and a text/HTML file renamed to .png or .svg is refused before a
 * byte reaches the browser (the allowlist alone let the rename through).
 */
final class MediaHardeningTest extends TestCase
{
    protected function tearDown(): void
    {
        App::reset();
        parent::tearDown();
    }

    private function serve(string $relative): Response
    {
        $app = App::boot('test', '/index.php', '');
        // App installs its own error/exception handlers; hand them back to
        // PHPUnit so the test is not flagged as leaking handlers.
        restore_error_handler();
        restore_exception_handler();

        return (new MediaController($app))->serve($relative);
    }

    public function testRealSvgIsServedAsAttachmentWithNosniff(): void
    {
        $this->writeContent(
            'img/real.svg',
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>',
        );

        $response = $this->serve('img/real.svg');

        self::assertSame(200, $response->status());
        $headers = $response->headers();
        self::assertSame('image/svg+xml', $headers['Content-Type'] ?? null);
        self::assertStringStartsWith('attachment;', $headers['Content-Disposition'] ?? '');
        self::assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
    }

    public function testHtmlDisguisedAsSvgIsRefused(): void
    {
        $this->writeContent(
            'img/evil.svg',
            '<!doctype html><html><body><svg></svg><script>alert(1)</script></body></html>',
        );

        self::assertSame(404, $this->serve('img/evil.svg')->status());
    }

    public function testTextDisguisedAsPngIsRefused(): void
    {
        $this->writeContent('img/fake.png', 'this is not a png');

        self::assertSame(404, $this->serve('img/fake.png')->status());
    }

    public function testPngMagicIsAccepted(): void
    {
        $this->writeContent('img/real.png', "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 16));

        $response = $this->serve('img/real.png');

        self::assertSame(200, $response->status());
        self::assertSame('image/png', $response->headers()['Content-Type'] ?? null);
    }

    public function testTextFormatsAreNotSniffed(): void
    {
        $this->writeContent('docs/note.txt', 'plain text');

        $response = $this->serve('docs/note.txt');

        self::assertSame(200, $response->status());
        self::assertSame('text/plain; charset=utf-8', $response->headers()['Content-Type'] ?? null);
    }
}

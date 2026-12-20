<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Admin\UpdateService;
use MdViewer\Core\HttpClient;
use MdViewer\Core\Logger;
use MdViewer\Core\Paths;
use MdViewer\Tests\TestCase;

/**
 * Trust anchors for the self-updater (3.6.4):
 *  - the GitHub API tag_name must agree with the manifest version inside the archive;
 *  - the downloaded body length must match the asset size the API reported;
 *  - manifest paths must be relative without traversal (refused, not skipped);
 *  - MDSCRIBE_RELEASE_PIN pins the archive by sha256 when the operator sets it;
 *  - release notes are cached with HTML tags stripped.
 */
final class UpdateTrustAnchorTest extends TestCase
{
    private string $assetPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        Paths::ensureStorage();
    }

    protected function tearDown(): void
    {
        putenv('MDSCRIBE_RELEASE_PIN');
        if ($this->assetPath !== '' && is_file($this->assetPath)) {
            @unlink($this->assetPath);
        }
        parent::tearDown();
    }

    /**
     * @param list<array{path: string, content: string}> $files
     * @return array{zip: string, bytes: string, manifest: array<string, mixed>}
     */
    private function buildRelease(array $files, string $manifestVersion = '9.9.9'): array
    {
        $entries = [];
        foreach ($files as $file) {
            $entries[] = [
                'path' => $file['path'],
                'sha256' => hash('sha256', $file['content']),
                'version' => $manifestVersion,
            ];
        }
        $manifest = ['version' => $manifestVersion, 'files' => $entries];

        $this->assetPath = $this->tmpRoot . '/release.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->assetPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('config/manifest.json', (string) json_encode($manifest));
        foreach ($files as $file) {
            $zip->addFromString($file['path'], $file['content']);
        }
        $zip->close();

        return [
            'zip' => $this->assetPath,
            'bytes' => (string) file_get_contents($this->assetPath),
            'manifest' => $manifest,
        ];
    }

    /**
     * @param array{zip: string, bytes: string, manifest: array<string, mixed>} $release
     */
    private function service(array $release, string $tag = 'v9.9.9', int $sizeDelta = 0, string $notes = ''): UpdateService
    {
        $bytes = $release['bytes'];
        $http = new class ($bytes, $tag, $sizeDelta, $notes) extends HttpClient {
            public function __construct(
                private readonly string $bytes,
                private readonly string $tag,
                private readonly int $sizeDelta,
                private readonly string $notes,
            ) {
            }

            public function get(string $url, ?string $ifNoneMatch = null, array $headers = []): array
            {
                return ['status' => 200, 'body' => $this->bytes, 'etag' => null, 'error' => null];
            }

            public function getJson(string $url, array $headers = []): array
            {
                return [
                    'status' => 200,
                    'error' => null,
                    'data' => [
                        'tag_name' => $this->tag,
                        'body' => $this->notes,
                        'html_url' => 'https://example.invalid/releases',
                        'assets' => [[
                            'name' => 'MD.Scribe-9.9.9.zip',
                            'browser_download_url' => 'https://example.invalid/MD.Scribe-9.9.9.zip',
                            'size' => strlen($this->bytes) + $this->sizeDelta,
                        ]],
                    ],
                ];
            }
        };

        $config = $this->config();

        return new UpdateService($config, new Logger($config, $this->tmpRoot . '/storage'), null, $http);
    }

    public function testVersionMismatchBetweenApiTagAndManifestIsRefused(): void
    {
        $release = $this->buildRelease([['path' => 'src/Payload.php', 'content' => "# payload\n"]]);
        $plan = $this->service($release, tag: 'v9.9.8')->plan();

        self::assertFalse($plan['ok'] ?? true);
        self::assertStringContainsString('version mismatch', (string) ($plan['error'] ?? ''));
    }

    public function testAssetSizeMismatchIsRefused(): void
    {
        $release = $this->buildRelease([['path' => 'src/Payload.php', 'content' => "# payload\n"]]);
        $plan = $this->service($release, sizeDelta: 10)->plan();

        self::assertFalse($plan['ok'] ?? true);
        self::assertStringContainsString('size mismatch', (string) ($plan['error'] ?? ''));
    }

    public function testUnsafeManifestPathIsRefused(): void
    {
        $release = $this->buildRelease([['path' => 'C:/evil.php', 'content' => "<?php\n"]]);
        $plan = $this->service($release)->plan();

        self::assertFalse($plan['ok'] ?? true);
        self::assertStringContainsString('Unsafe path in manifest', (string) ($plan['error'] ?? ''));
    }

    public function testPinMismatchIsRefusedAndMatchingPinIsAccepted(): void
    {
        $release = $this->buildRelease([['path' => 'src/Payload.php', 'content' => "# payload\n"]]);

        putenv('MDSCRIBE_RELEASE_PIN=' . str_repeat('0', 64));
        $refused = $this->service($release)->plan();
        self::assertFalse($refused['ok'] ?? true);
        self::assertStringContainsString('MDSCRIBE_RELEASE_PIN', (string) ($refused['error'] ?? ''));

        putenv('MDSCRIBE_RELEASE_PIN=' . hash('sha256', $release['bytes']));
        $accepted = $this->service($release)->plan();
        self::assertTrue($accepted['ok'] ?? false, (string) ($accepted['error'] ?? ''));
    }

    public function testReleaseNotesAreCachedWithoutHtmlTags(): void
    {
        $release = $this->buildRelease([['path' => 'src/Payload.php', 'content' => "# payload\n"]]);
        $check = $this->service($release, notes: '<p>Fixes <b>bugs</b> &amp; more</p>')->check(true);

        self::assertTrue($check['ok'] ?? false, (string) ($check['error'] ?? ''));
        self::assertSame('Fixes bugs &amp; more', $check['notes'] ?? null);
    }
}

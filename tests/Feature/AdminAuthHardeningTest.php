<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Admin\AdminAuth;
use MdViewer\Core\AuditLog;
use MdViewer\Core\Config;
use MdViewer\Core\Logger;
use MdViewer\Core\Paths;
use MdViewer\Core\Request;
use MdViewer\Core\Session;
use MdViewer\Tests\TestCase;

/**
 * AdminAuth hardening: the one-time setup code expires, the password hash never
 * matches an over-long or control-character username before comparison, and
 * failed-attempt counters survive parallel writes (read-modify-write under
 * flock — two file_put_contents calls used to overwrite each other).
 */
final class AdminAuthHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Paths::ensureStorage();
    }

    private function auth(?Config $config = null, string $remoteAddr = '127.0.0.1'): AdminAuth
    {
        $config ??= $this->config();
        $request = new Request('/public/admin.php', '/public', [], [], [], [], [
            'REMOTE_ADDR' => $remoteAddr,
            'REQUEST_METHOD' => 'POST',
        ]);
        $logger = new Logger($config, $this->tmpRoot . '/storage/logs');

        return new AdminAuth($config, new Session(), $request, $logger, new AuditLog($request));
    }

    private function setupLog(): string
    {
        return Paths::logs() . '/setup.log';
    }

    private function attemptFile(string $ip = '127.0.0.1'): string
    {
        return Paths::state() . '/login-' . substr(hash('sha256', $ip), 0, 16) . '.json';
    }

    public function testSetupCodeIsStableInsideItsTtl(): void
    {
        $code = str_repeat('a', 32);
        file_put_contents($this->setupLog(), $code . ':' . (time() - 60));

        self::assertSame($code, $this->auth()->setupCode());
    }

    public function testSetupCodeExpiresAfterItsTtl(): void
    {
        $old = str_repeat('a', 32);
        file_put_contents($this->setupLog(), $old . ':' . (time() - 2 * 86400));

        $fresh = $this->auth()->setupCode();

        self::assertNotSame($old, $fresh);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $fresh);
        self::assertStringNotContainsString($old, (string) file_get_contents($this->setupLog()));
    }

    public function testLegacyBareSetupCodeIsAcceptedAndStamped(): void
    {
        $legacy = str_repeat('b', 32);
        file_put_contents($this->setupLog(), $legacy);

        self::assertSame($legacy, $this->auth()->setupCode());
        self::assertMatchesRegularExpression('/^' . $legacy . ':\d+$/', (string) file_get_contents($this->setupLog()));
    }

    public function testFailedAttemptsAreRecordedWithALock(): void
    {
        $config = $this->config([
            'ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
        ]);
        $auth = $this->auth($config);

        self::assertFalse($auth->attempt('admin', 'wrong-one')['ok']);
        self::assertFalse($auth->attempt('admin', 'wrong-two')['ok']);

        $raw = (string) file_get_contents($this->attemptFile());
        $attempts = json_decode($raw, true);
        self::assertIsArray($attempts);
        self::assertCount(2, $attempts, 'every failed attempt must survive the read-modify-write');
    }

    public function testOverlongUsernameIsRejectedBeforeComparison(): void
    {
        $config = $this->config([
            'ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
        ]);
        $auth = $this->auth($config);

        $result = $auth->attempt(str_repeat('a', 65), 'correct-horse-battery');

        self::assertFalse($result['ok'] ?? true);
        self::assertFileExists($this->attemptFile(), 'the rejection counts as a failed attempt');
    }

    public function testControlCharactersInUsernameAreRejected(): void
    {
        $config = $this->config([
            'ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
        ]);
        $auth = $this->auth($config);

        self::assertFalse($auth->attempt("admin\n", 'correct-horse-battery')['ok']);
    }

    public function testValidLoginStillWorks(): void
    {
        $config = $this->config([
            'ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
        ]);
        $auth = $this->auth($config);

        $result = $auth->attempt('admin', 'correct-horse-battery');

        self::assertTrue($result['ok'] ?? false);
    }
}

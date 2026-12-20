<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Admin\AdminAuth;
use MdViewer\Core\App;
use MdViewer\Core\Csrf;
use MdViewer\Core\Response;
use MdViewer\Http\AdminKernel;
use MdViewer\Tests\TestCase;

/**
 * The admin JSON API states one invariant: every mutating action is
 * POST + CSRF. It used to check the token only on POST, while the action name
 * came from the query string — so a top-level cross-site GET (SameSite=Lax
 * sends the cookie) could run regenerate-key, index.rebuild, cache.clear,
 * update.apply or logout without a token. GET now reaches the read-only
 * allowlist only; anything else answers 405.
 */
final class AdminKernelCsrfTest extends TestCase
{
    private const string CSRF = 'csrf-test-token-0123456789abcdef';
    private const string INITIAL_KEY = 'mdv_initial_key_000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->config([
            'ADMIN_ENABLED' => true,
            'ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT),
            'API_KEY' => self::INITIAL_KEY,
        ]);
        // Start the session once so $_SESSION assignments below stick for the
        // whole test (Session::start() is a no-op while a session is active).
        $this->bootApp();
        $_SESSION = [
            AdminAuth::SESSION_KEY => ['user' => 'admin', 'login_at' => time()],
            Csrf::SESSION_KEY => self::CSRF,
        ];
    }

    protected function tearDown(): void
    {
        App::reset();
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    /** @param array<string, string> $query @param array<string, string> $post */
    private function bootApp(array $query = [], array $post = [], string $method = 'GET'): App
    {
        $_GET = $query;
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/public/admin.php';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        App::reset();

        $app = App::boot('admin', '/public/admin.php', '/public');
        // App installs its own error/exception handlers; hand them back to
        // PHPUnit so the test is not flagged as leaking handlers.
        restore_error_handler();
        restore_exception_handler();

        return $app;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    private function dispatch(array $query, array $post = [], string $method = 'GET', bool $authenticated = true): Response
    {
        $app = $this->bootApp($query, $post, $method);
        $_SESSION = [Csrf::SESSION_KEY => self::CSRF];
        if ($authenticated) {
            $_SESSION[AdminAuth::SESSION_KEY] = ['user' => 'admin', 'login_at' => time()];
        }

        return (new AdminKernel($app))->handle();
    }

    public function testMutatingActionViaGetIsRejected(): void
    {
        $response = $this->dispatch(['action' => 'settings.regenerate-key']);

        self::assertSame(405, $response->status());
        self::assertSame(self::INITIAL_KEY, $this->config()->str('API_KEY'), 'the key must not rotate on a GET');
    }

    public function testMutatingActionViaPostWithoutCsrfIsRejected(): void
    {
        $response = $this->dispatch(['action' => 'settings.regenerate-key'], [], 'POST');

        self::assertSame(403, $response->status());
        self::assertSame(self::INITIAL_KEY, $this->config()->str('API_KEY'));
    }

    public function testMutatingActionViaPostWithCsrfIsAccepted(): void
    {
        $response = $this->dispatch(
            ['action' => 'settings.regenerate-key'],
            ['_token' => self::CSRF],
            'POST',
        );

        self::assertSame(200, $response->status());
        $decoded = json_decode($response->body(), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ok'] ?? false);
        self::assertNotSame(self::INITIAL_KEY, $this->config()->str('API_KEY'));
    }

    public function testForcedUpdateCheckViaGetIsRejected(): void
    {
        $response = $this->dispatch(['action' => 'update.check', 'force' => '1']);

        self::assertSame(405, $response->status());
    }

    public function testLogoutViaGetIsRejected(): void
    {
        $response = $this->dispatch(['action' => 'logout']);

        self::assertSame(405, $response->status());
        self::assertArrayHasKey(AdminAuth::SESSION_KEY, $_SESSION, 'logout must not run on a GET');
    }

    public function testReadOnlyActionViaGetIsAllowedWhenAuthenticated(): void
    {
        $response = $this->dispatch(['action' => 'trash.list']);

        self::assertSame(200, $response->status());
        self::assertStringContainsString('"ok":true', $response->body());
    }

    public function testReadOnlyActionStillRequiresAuthentication(): void
    {
        $response = $this->dispatch(['action' => 'trash.list'], [], 'GET', authenticated: false);

        self::assertSame(401, $response->status());
    }

    public function testPreviewRefusesALongLine(): void
    {
        $response = $this->dispatch(
            ['action' => 'preview'],
            ['_token' => self::CSRF, 'content' => str_repeat('a', 4001)],
            'POST',
        );

        self::assertSame(413, $response->status());
    }
}

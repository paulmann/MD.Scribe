<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Admin\HealthCheck;
use MdViewer\Core\Paths;
use MdViewer\Tests\TestCase;

/**
 * Health checks added in 3.6.4: a leftover setup.log after setup is a stale
 * secret file (warn), and layout B (docroot = project root) is a supported but
 * rule-dependent layout the operator is reminded of.
 */
final class HealthCheckTest extends TestCase
{
    /** @return array<string, array{id: string, label: string, status: string, detail: string}> */
    private function byId(): array
    {
        $out = [];
        foreach ((new HealthCheck($this->config()))->run()['checks'] as $check) {
            $out[$check['id']] = $check;
        }

        return $out;
    }

    public function testLeftoverSetupLogAfterPasswordIsSetIsAWarning(): void
    {
        Paths::ensureStorage();
        $this->config(['ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT)]);
        file_put_contents(Paths::logs() . '/setup.log', str_repeat('a', 32) . ':' . time());

        $checks = $this->byId();

        self::assertSame('warn', $checks['setup-log']['status'] ?? null);
    }

    public function testNoSetupLogIsOk(): void
    {
        Paths::ensureStorage();
        $this->config(['ADMIN_PASSWORD_HASH' => password_hash('correct-horse-battery', PASSWORD_DEFAULT)]);

        self::assertSame('ok', $this->byId()['setup-log']['status'] ?? null);
    }

    public function testDocrootLayoutCheckReportsCliAsNotApplicable(): void
    {
        $checks = $this->byId();

        self::assertSame('ok', $checks['docroot']['status'] ?? null);
        self::assertStringContainsString('CLI', $checks['docroot']['detail'] ?? '');
    }
}

<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The cloud trusts the VPS proxy (so it sees https); a vessel server trusts
 * no proxy, so a crew PC cannot pose as 127.0.0.1 with X-Forwarded-For.
 */
class TrustProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/__proxy-probe', fn () => response()->json([
            'ip' => request()->ip(),
            'secure' => request()->isSecure(),
        ]));
    }

    private function probe(): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->get('http://localhost/__proxy-probe', ['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Proto' => 'https'])
            ->assertOk()->json();
    }

    public function test_the_cloud_trusts_its_proxy_and_sees_https(): void
    {
        config(['navisuite.trusted_proxies' => '*']);

        $this->assertSame(['ip' => '127.0.0.1', 'secure' => true], $this->probe());
    }

    public function test_a_vessel_server_ignores_forwarded_headers(): void
    {
        config(['navisuite.trusted_proxies' => '']);

        $this->assertSame(['ip' => '10.0.0.5', 'secure' => false], $this->probe());
    }

    public function test_a_listed_proxy_is_trusted_and_others_are_not(): void
    {
        config(['navisuite.trusted_proxies' => '10.0.0.5, 10.0.0.6']);
        $this->assertSame('127.0.0.1', $this->probe()['ip']);

        config(['navisuite.trusted_proxies' => '10.0.0.9']);
        $this->assertSame('10.0.0.5', $this->probe()['ip']);
    }

    public function test_a_proxy_subnet_is_trusted(): void
    {
        // Coolify: Traefik on its internal Docker network.
        config(['navisuite.trusted_proxies' => '10.0.0.0/24']);
        $this->assertSame(['ip' => '127.0.0.1', 'secure' => true], $this->probe());

        config(['navisuite.trusted_proxies' => '10.0.1.0/24']);
        $this->assertSame(['ip' => '10.0.0.5', 'secure' => false], $this->probe());
    }

    public function test_the_default_is_all_on_the_cloud_and_none_on_a_vessel(): void
    {
        $default = fn (string $mode) => (function () use ($mode) {
            putenv("APP_MODE={$mode}");
            putenv('TRUSTED_PROXIES');
            $_ENV['APP_MODE'] = $_SERVER['APP_MODE'] = $mode;
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);

            return (require config_path('navisuite.php'))['trusted_proxies'];
        })();

        try {
            $this->assertSame('*', $default('cloud'));
            $this->assertSame('', $default('vessel'));
        } finally {
            putenv('APP_MODE');
            unset($_ENV['APP_MODE'], $_SERVER['APP_MODE']);
        }
    }
}

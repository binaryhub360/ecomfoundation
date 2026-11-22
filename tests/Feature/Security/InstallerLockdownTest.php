<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\InstallController;
use App\Providers\RouteServiceProvider;
use Tests\TestCase;

/**
 * SEC-17: installer routes must be unreachable on an installed application.
 */
class InstallerLockdownTest extends TestCase
{
    /** @dataProvider installerEndpoints */
    public function test_installer_endpoints_are_not_routed_when_installed(string $method, string $uri): void
    {
        $response = $this->call($method, $uri);

        $this->assertContains($response->getStatusCode(), [404, 405], "$method $uri must not reach the installer");
    }

    public static function installerEndpoints(): array
    {
        return [
            ['GET', '/step1'],
            ['GET', '/step2'],
            ['GET', '/step3'],
            ['GET', '/step4'],
            ['GET', '/step5'],
            ['GET', '/import_sql'],
            ['GET', '/import_sql_with_demo'],
            ['POST', '/database_installation'],
            ['POST', '/system_settings'],
        ];
    }

    public function test_installed_flag_comes_from_config(): void
    {
        config(['app.installed' => true]);
        $this->assertTrue(RouteServiceProvider::isInstalled());
    }

    public function test_not_installed_without_flag_or_marker(): void
    {
        config(['app.installed' => false]);
        if (file_exists(storage_path('installed'))) {
            $this->markTestSkipped('storage/installed marker exists in this checkout.');
        }
        $this->assertFalse(RouteServiceProvider::isInstalled());
    }

    public function test_installer_actions_refuse_to_run_when_installed(): void
    {
        config(['app.installed' => true]);
        $controller = new InstallController();
        $middleware = $controller->getMiddleware()[0]['middleware'];

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $middleware(request(), fn () => response('ran'));
    }

    public function test_env_writer_rejects_newline_injection(): void
    {
        config(['app.installed' => false]);
        $controller = new InstallController();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $controller->writeEnvironmentFile('DB_HOST', "localhost\nAPP_DEBUG=true");
    }

    public function test_install_does_not_copy_route_provider_source(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/InstallController.php'));
        $this->assertStringNotContainsString('RouteServiceProvider.txt', $source);
    }
}

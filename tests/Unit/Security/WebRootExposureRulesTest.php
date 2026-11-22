<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

/**
 * SEC-16 / SEC-30: static guard for the web-server deny rules. The live
 * behaviour is verified separately with an Apache container (see
 * docs/audit/09-remediation-log.md).
 */
class WebRootExposureRulesTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function test_root_htaccess_blocks_internal_directories(): void
    {
        $htaccess = file_get_contents($this->root() . '/.htaccess');

        foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'storage', 'vendor', 'sqlupdates', 'tests'] as $dir) {
            $this->assertMatchesRegularExpression(
                '/RewriteRule \^\([^)]*\b' . $dir . '\b[^)]*\)\(\/\|\$\) - \[F,L\]/',
                $htaccess,
                "/$dir must be denied"
            );
        }
    }

    public function test_root_htaccess_blocks_dumps_archives_and_logs(): void
    {
        $htaccess = file_get_contents($this->root() . '/.htaccess');

        foreach (['sql', 'zip', 'log'] as $extension) {
            $this->assertMatchesRegularExpression('/FilesMatch "[^"]*\b' . $extension . '\b/', $htaccess, ".$extension must be denied");
        }
        $this->assertStringContainsString('_ide_helper', $htaccess);
    }

    public function test_deny_rules_come_before_the_front_controller(): void
    {
        $htaccess = file_get_contents($this->root() . '/.htaccess');

        $this->assertLessThan(
            strpos($htaccess, 'RewriteRule ^ index.php'),
            strpos($htaccess, '[F,L]'),
            'Deny rules must run before the front-controller rewrite'
        );
    }

    public function test_uploads_directory_cannot_execute_scripts(): void
    {
        $path = $this->root() . '/public/uploads/.htaccess';
        $this->assertFileExists($path);

        $rules = file_get_contents($path);
        $this->assertStringContainsString('php_flag engine off', $rules);
        $this->assertMatchesRegularExpression('/FilesMatch "[^"]*php/', $rules);
    }

    public function test_iis_config_hides_internal_segments(): void
    {
        $config = file_get_contents($this->root() . '/web.config');

        foreach (['storage', 'vendor', 'config', '.env'] as $segment) {
            $this->assertStringContainsString('<add segment="' . $segment . '" />', $config);
        }
        $this->assertStringContainsString('fileExtension=".sql" allowed="false"', $config);
    }
}

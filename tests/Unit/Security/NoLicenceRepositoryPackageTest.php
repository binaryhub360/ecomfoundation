<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The mehedi-iitdu/core-component-repository package (blocking, timeout-less
 * cURL calls to the vendor's activation server on ~47 admin pages) has been
 * removed. Guards against it being re-added by a vendor update.
 */
class NoLicenceRepositoryPackageTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function test_package_is_not_required_by_composer(): void
    {
        $composer = json_decode(file_get_contents($this->root() . '/composer.json'), true);

        $this->assertArrayNotHasKey('mehedi-iitdu/core-component-repository', $composer['require'] ?? []);
        $this->assertArrayNotHasKey('mehedi-iitdu/core-component-repository', $composer['require-dev'] ?? []);
    }

    public function test_no_code_or_view_references_the_package(): void
    {
        $violations = [];

        foreach (['app', 'resources', 'routes', 'config', 'bootstrap'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root() . "/$dir", RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if (preg_match('/CoreComponentRepository|MehediIitdu/', file_get_contents($file->getPathname()))) {
                    $violations[] = substr($file->getPathname(), strlen($this->root()) + 1);
                }
            }
        }

        $this->assertSame([], $violations, "References found:\n" . implode("\n", $violations));
    }
}

<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Static guard against re-introduction of the vendor backdoors removed in
 * P0-01 (for example by applying a future CodeCanyon update). Fails the
 * build if any known backdoor pattern appears in app/ or routes/.
 */
class NoBackdoorPatternsTest extends TestCase
{
    private const PATTERNS = [
        'remote kill-switch endpoint' => '#activeitzone\.com/check_(addon_)?activation#',
        'obfuscated kill-switch URL' => '/aHR0cHM6Ly9hY3RpdmF0aW9u/',
        'remote "bad" reply check' => '/\$rn\s*==\s*["\']bad["\']/',
        'time-based admin key' => '/TimeDateFormatter/',
        'sitemap backdoor' => '/Sitemap(Items|Authorization)|CheckSitemapItem|seller_homepage_urls/',
        'addon table dropper' => '/translation_tables\s*\(/',
        'runtime table drop' => '/Schema::drop(IfExists)?\s*\(/',
        'login as first admin' => '/user_type\'?,\s*\'admin\'\)->first\(\);\s*\n\s*(auth\(\)|Auth::)->?login/',
    ];

    public function test_no_backdoor_patterns_in_application_code(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];

        foreach (['app', 'routes'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir"));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'txt'], true)) {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                foreach (self::PATTERNS as $label => $regex) {
                    if (preg_match($regex, $source)) {
                        $violations[] = "$label in " . substr($file->getPathname(), strlen($root) + 1);
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Backdoor patterns found:\n" . implode("\n", $violations));
    }
}

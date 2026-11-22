<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * SEC-45: dd()/dump() calls left in request paths print exceptions, gateway
 * responses or configuration to visitors.
 */
class NoDebugDumpsTest extends TestCase
{
    public function test_no_active_dd_or_dump_calls_in_app(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/app"));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $number => $line) {
                $code = preg_replace('#//.*$#', '', $line);
                if (preg_match('/(?<![\w>:$])(dd|dump)\s*\(/', $code)) {
                    $violations[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }

        $this->assertSame([], $violations, "Active dd()/dump() calls:\n" . implode("\n", $violations));
    }
}

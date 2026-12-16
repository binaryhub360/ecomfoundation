<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Uploaded files get a version in their URL, so replacing one beats the browser cache. */
class UploadUrlVersionTest extends TestCase
{
    private const PATH = 'uploads/url-version-test.txt';

    protected function tearDown(): void
    {
        @unlink(public_path(self::PATH));
        parent::tearDown();
    }

    public function test_url_changes_when_the_file_is_replaced(): void
    {
        config(['filesystems.default' => 'local']);
        $file = public_path(self::PATH);
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, 'a');

        foreach ([1700000000, 1700000500] as $time) {
            touch($file, $time);
            clearstatcache();
            $this->assertSame(static_asset(self::PATH) . '?v=' . $time, my_asset(self::PATH));
        }
    }

    public function test_other_paths_stay_unversioned(): void
    {
        config(['filesystems.default' => 'local']);
        foreach (['', 'uploads/no-such-file.jpg', 'assets/img/placeholder.jpg'] as $path) {
            $this->assertSame(static_asset($path), my_asset($path));
        }
        $this->assertSame(static_asset(null), my_asset(null));
    }
}

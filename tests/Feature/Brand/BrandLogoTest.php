<?php

namespace Tests\Feature\Brand;

use App\Services\BrandLogo;
use App\Services\MinimalCheckout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** The logo drawn from the website name and motto in System Setup. */
class BrandLogoTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    private string $file;
    private ?string $original = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('imagettftext')) {
            $this->markTestSkipped('GD with FreeType is not available.');
        }
        $this->file = public_path(BrandLogo::PATH);
        $this->original = is_file($this->file) ? file_get_contents($this->file) : null;
    }

    protected function tearDown(): void
    {
        if ($this->original !== null) {
            file_put_contents($this->file, $this->original);
        } elseif (is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function test_render_makes_a_551_by_90_png(): void
    {
        foreach ([['Ecom Foundation', 'Shop all of Bangladesh'], ['A Very Long Shop Name Indeed Limited', ''], ['Shop', 'x']] as [$name, $motto]) {
            $size = getimagesizefromstring(BrandLogo::render($name, $motto));
            $this->assertSame([551, 90, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
        }
    }

    public function test_url_falls_back_to_the_static_logo(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        $this->assertStringEndsWith('assets/img/logo.png', brand_logo_url());

        $this->assertTrue(BrandLogo::generate());
        $this->assertStringContainsString(BrandLogo::PATH . '?v=', brand_logo_url());
    }

    public function test_saving_the_motto_in_system_setup_redraws_the_logo(): void
    {
        MinimalCheckout::saveSetting('website_name', 'Ecom Foundation');
        MinimalCheckout::saveSetting('site_motto', 'Old motto');
        Cache::forget('business_settings');
        BrandLogo::generate();
        $before = file_get_contents($this->file);

        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');
        $this->actingAs($admin)->post(route('business_settings.update'), [
            'types' => ['website_name', 'site_motto'],
            'website_name' => 'Ecom Foundation',
            'site_motto' => 'Fresh from every district',
        ])->assertRedirect();

        $this->assertSame('Fresh from every district', BrandLogo::motto());
        $this->assertNotSame($before, file_get_contents($this->file));
        $this->assertSame(BrandLogo::render('Ecom Foundation', 'Fresh from every district'), file_get_contents($this->file));
    }
}

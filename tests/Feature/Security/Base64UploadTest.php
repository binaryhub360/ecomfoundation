<?php

namespace Tests\Feature\Security;

use App\Models\Upload;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SEC-08: API base64 image uploads wrote to a client-chosen path.
 */
class Base64UploadTest extends TestCase
{
    use DatabaseTransactions;

    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public static function endpoints(): array
    {
        return [
            ['/api/v2/file/image-upload'],
            ['/api/v2/profile/image-upload'],
            ['/api/v2/profile/update-image'],
        ];
    }

    private function upload(string $uri, string $image, string $filename)
    {
        Sanctum::actingAs($this->makeUser('customer'));

        return $this->postJson($uri, ['image' => $image, 'filename' => $filename], $this->apiHeaders());
    }

    /** @dataProvider endpoints */
    public function test_valid_png_is_stored_under_a_random_name(string $uri): void
    {
        $response = $this->upload($uri, self::PNG_1X1, 'holiday photo.png')->assertJson(['result' => true]);

        $upload = Upload::latest('id')->first();
        $this->createdFiles[] = public_path($upload->file_name);

        $this->assertMatchesRegularExpression('#^uploads/all/[A-Za-z0-9]{40}\.png$#', $upload->file_name);
        $this->assertFileExists(public_path($upload->file_name));
        $this->assertSame('holiday photo', $upload->file_original_name);
        $this->assertNotEmpty($response->json('path'));
    }

    /** @dataProvider endpoints */
    public function test_path_traversal_filename_cannot_write_outside_uploads(string $uri): void
    {
        $target = base_path('sec08-traversal-probe.png');
        @unlink($target);

        $this->upload($uri, self::PNG_1X1, '../../sec08-traversal-probe.png');

        $this->assertFileDoesNotExist($target);
        if ($upload = Upload::latest('id')->first()) {
            $this->createdFiles[] = public_path($upload->file_name);
            $this->assertStringStartsWith('uploads/all/', $upload->file_name);
        }
    }

    /** @dataProvider endpoints */
    public function test_traversal_cannot_delete_existing_files(string $uri): void
    {
        $victim = base_path('sec08-victim.txt');
        file_put_contents($victim, 'keep me');
        $this->createdFiles[] = $victim;

        $this->upload($uri, base64_encode('not an image'), '../../sec08-victim.txt')->assertJson(['result' => false]);

        $this->assertFileExists($victim);
        $this->assertSame('keep me', file_get_contents($victim));
    }

    /** @dataProvider endpoints */
    public function test_php_payload_is_rejected_and_never_written(string $uri): void
    {
        $before = glob(public_path('uploads/all/*.php')) ?: [];

        $this->upload($uri, base64_encode('<?php echo "pwned";'), 'shell.php')->assertJson(['result' => false]);

        $this->assertSame($before, glob(public_path('uploads/all/*.php')) ?: []);
    }

    /** @dataProvider endpoints */
    public function test_svg_is_rejected(string $uri): void
    {
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->upload($uri, $svg, 'logo.svg')->assertJson(['result' => false]);
    }

    /** @dataProvider endpoints */
    public function test_png_bytes_with_php_extension_are_saved_as_png(string $uri): void
    {
        $this->upload($uri, self::PNG_1X1, 'image.php')->assertJson(['result' => true]);

        $upload = Upload::latest('id')->first();
        $this->createdFiles[] = public_path($upload->file_name);
        $this->assertStringEndsWith('.png', $upload->file_name);
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v2/file/image-upload', ['image' => self::PNG_1X1, 'filename' => 'a.png'], $this->apiHeaders())
            ->assertUnauthorized();
    }
}

<?php

namespace App\Services;

use App\Models\Upload;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The shop logo drawn from Admin > Website Setup > System Setup: the bag
 * icon, the Website Name (first word green, the rest red) and the Site
 * Motto between two rules, 551x90 like the original logo placeholder.
 *
 * Saved to public/uploads/brand/logo.png and served by brand_logo_url()
 * everywhere the old static logo was used. An uploaded Header Logo still
 * takes precedence in the storefront header.
 */
class BrandLogo
{
    public const WIDTH = 551;
    public const HEIGHT = 90;
    public const PATH = 'uploads/brand/logo.png';

    private const GREEN = [10, 138, 92];   // #0A8A5C
    private const RED = [244, 42, 65];     // #F42A41

    public static function name(): string
    {
        $name = trim((string) (get_setting('website_name') ?: get_setting('site_name') ?: config('app.name')));
        return $name !== '' ? $name : 'Ecom Foundation';
    }

    public static function motto(): string
    {
        return trim((string) get_setting('site_motto'));
    }

    /** Redraws the logo; returns false (and logs) when GD cannot. */
    public static function generate(): bool
    {
        try {
            if (!function_exists('imagettftext')) {
                Log::warning('Brand logo: GD with FreeType is not available.');
                return false;
            }
            $png = self::render(self::name(), self::motto());
            $file = public_path(self::PATH);
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            file_put_contents($file, $png);
            return true;
        } catch (\Throwable $e) {
            Log::warning('Brand logo could not be generated: ' . $e->getMessage());
            return false;
        }
    }

    /** PNG bytes for this name and motto. */
    public static function render(string $name, string $motto): string
    {
        $font = resource_path('brand/fonts/DejaVuSans-Bold.ttf');
        $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagealphablending($img, true);

        // Icon (88x90 tile).
        $icon = imagecreatefrompng(resource_path('brand/img/icon-tile.png'));
        imagecopy($img, $icon, 0, 0, 0, 0, imagesx($icon), imagesy($icon));
        imagedestroy($icon);

        $green = imagecolorallocate($img, ...self::GREEN);
        $red = imagecolorallocate($img, ...self::RED);
        $left = 92;
        $areaWidth = self::WIDTH - $left - 6;

        // Name: first word green, the rest red, as large as fits.
        $name = mb_strtoupper($name);
        $words = preg_split('/\s+/u', $name, 2);
        $first = $words[0];
        $rest = $words[1] ?? '';
        $hasMotto = $motto !== '';
        $size = $hasMotto ? 31 : 36;
        $gap = 0;
        do {
            $gap = (int) round($size * 0.35);
            $w1 = self::textWidth($size, $font, $first);
            $w2 = $rest !== '' ? self::textWidth($size, $font, $rest) : 0;
            $total = $w1 + ($rest !== '' ? $gap + $w2 : 0);
            if ($total <= $areaWidth) {
                break;
            }
            $size -= 0.5;
        } while ($size > 10);

        $baseline = $hasMotto ? 50 : 60;
        $x = $left + (int) round(($areaWidth - $total) / 2);
        imagettftext($img, $size, 0, $x, $baseline, $green, $font, $first);
        if ($rest !== '') {
            imagettftext($img, $size, 0, $x + $w1 + $gap, $baseline, $red, $font, $rest);
        }

        // Motto: letter-spaced, centred under the name, with rules either side.
        if ($hasMotto) {
            $motto = mb_strtoupper($motto);
            $mSize = 10.5;
            $spacing = 3;
            do {
                $chars = mb_str_split($motto);
                $mWidth = 0;
                foreach ($chars as $ch) {
                    $mWidth += self::textWidth($mSize, $font, $ch) + $spacing;
                }
                $mWidth -= $spacing;
                if ($mWidth <= $areaWidth - 40) {
                    break;
                }
                $spacing > 1 ? $spacing-- : $mSize -= 0.5;
            } while ($mSize > 6);

            $mx = $left + (int) round(($areaWidth - $mWidth) / 2);
            $my = 78;
            foreach ($chars as $ch) {
                imagettftext($img, $mSize, 0, $mx, $my, $green, $font, $ch);
                $mx += self::textWidth($mSize, $font, $ch) + $spacing;
            }

            $ruleY = 73;
            $start = $left + (int) round(($areaWidth - $mWidth) / 2);
            $end = $start + $mWidth;
            imagesetthickness($img, 2);
            if ($start - 12 > $left + 8) {
                imageline($img, $left + 4, $ruleY, $start - 12, $ruleY, $red);
                imageline($img, $end + 12, $ruleY, self::WIDTH - 10, $ruleY, $red);
            }
        }

        ob_start();
        imagepng($img, null, 9);
        imagedestroy($img);
        return ob_get_clean();
    }

    private static function textWidth(float $size, string $font, string $text): int
    {
        $box = imagettfbbox($size, 0, $font, $text);
        return (int) (max($box[2], $box[4]) - min($box[0], $box[6]));
    }

    /**
     * Replaces the theme's stock logo (public/assets is not in git) with the
     * Ecom Foundation one, used whenever the drawn logo is missing.
     */
    public static function installStaticLogo(): void
    {
        $dir = public_path('assets/img');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        copy(resource_path('brand/img/logo.png'), $dir . '/logo.png');
        copy(resource_path('brand/img/logo.svg'), $dir . '/logo.svg');
    }

    /**
     * Registers the bag favicon as the Site Icon when none is set, so it can
     * be replaced from System Setup like any other upload.
     */
    public static function installFavicon(): ?int
    {
        if (get_setting('site_icon') && Upload::find(get_setting('site_icon'))) {
            return null;
        }
        $target = 'uploads/all/brand-favicon.png';
        $file = public_path($target);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        copy(resource_path('brand/img/favicon.png'), $file);

        $upload = new Upload();
        $upload->file_original_name = 'favicon';
        $upload->file_name = $target;
        $upload->user_id = optional(get_admin())->id;
        $upload->file_size = filesize($file);
        $upload->extension = 'png';
        $upload->type = 'image';
        $upload->save();

        MinimalCheckout::saveSetting('site_icon', $upload->id);
        Cache::forget('business_settings');
        return $upload->id;
    }
}

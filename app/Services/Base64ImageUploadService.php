<?php

namespace App\Services;

use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stores base64 images sent by the mobile API.
 *
 * Security (SEC-08): the previous code wrote the decoded bytes to
 * public/uploads/all/{client filename} BEFORE checking anything, so "../"
 * in the filename could overwrite or delete any writable file, a .php name
 * was briefly executable, and SVG (script-capable) was accepted. This
 * service validates the bytes in memory, accepts raster images only and
 * writes exactly once under a random server-chosen name.
 */
class Base64ImageUploadService
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * @throws InvalidArgumentException with a user-safe message
     */
    public function store(User $user, $base64, $clientFilename = null): Upload
    {
        $bytes = $this->decode($base64);
        $extension = $this->detectExtension($bytes);

        $fileName = Str::random(40) . '.' . $extension;
        $relativePath = 'uploads/all/' . $fileName;

        if (env('FILESYSTEM_DRIVER') == 's3') {
            Storage::disk('s3')->put($relativePath, $bytes, ['visibility' => 'public']);
        } else {
            $directory = public_path('uploads/all');
            if (!is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
            if (file_put_contents($directory . DIRECTORY_SEPARATOR . $fileName, $bytes) === false) {
                throw new InvalidArgumentException('Uploading error');
            }
        }

        $upload = new Upload;
        $upload->file_original_name = $this->displayName($clientFilename);
        $upload->extension = $extension;
        $upload->file_name = $relativePath;
        $upload->user_id = $user->id;
        $upload->type = 'image';
        $upload->file_size = strlen($bytes);
        $upload->save();

        return $upload;
    }

    private function decode($base64): string
    {
        if (!is_string($base64) || $base64 === '') {
            throw new InvalidArgumentException('Only image can be uploaded');
        }

        // Accept an optional data URI prefix.
        if (str_starts_with($base64, 'data:') && str_contains($base64, ',')) {
            $base64 = substr($base64, strpos($base64, ',') + 1);
        }

        if (strlen($base64) > (int) ceil(self::MAX_BYTES / 3) * 4 + 4) {
            throw new InvalidArgumentException('File is too large');
        }

        $bytes = base64_decode(preg_replace('/\s+/', '', $base64), true);
        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('Only image can be uploaded');
        }

        return $bytes;
    }

    private function detectExtension(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;

        if (!isset(self::MIME_EXTENSIONS[$mime])) {
            throw new InvalidArgumentException('Only image can be uploaded');
        }

        return self::MIME_EXTENSIONS[$mime];
    }

    /** Client filename is kept for display only, never used as a path. */
    private function displayName($clientFilename): ?string
    {
        $name = pathinfo(basename(str_replace('\\', '/', (string) $clientFilename)), PATHINFO_FILENAME);
        $name = preg_replace('/[^\pL\pN ._-]/u', '', $name);

        return $name === '' ? null : Str::limit($name, 180, '');
    }
}

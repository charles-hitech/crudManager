<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Profile pictures. Whatever the user uploads (JPG, JPEG, PNG or WebP) is re-encoded to a square
 * 512px WebP and saved on Laravel's "public" disk (storage/app/public/avatars), served through the
 * storage link (public/storage -> storage/app/public; create it once with `php artisan storage:link`).
 * Transparency is preserved: the user picks "Transparent" or "White" in the crop dialog, and the server
 * keeps whatever the cropped image contains.
 */
class Avatar
{
    /** Folder on the public disk. The value kept in users.avatar is e.g. "avatars/<uuid>.webp". */
    public const DIR = 'avatars';

    private const DISK = 'public';

    public const SIZE = 512;

    public const QUALITY = 85;

    /** Rule set shared by every avatar upload field. */
    public static function rules(): array
    {
        return ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64'];
    }

    /** Re-encode the upload as a centred square WebP, store it on the public disk and return its path (avatars/<uuid>.webp). */
    public static function store(UploadedFile $file): string
    {
        if (! function_exists('imagewebp')) {
            throw new RuntimeException('WebP support (GD) is not available on this server.');
        }

        $raw = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($raw);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Unsupported image. Use JPG, PNG or WebP.');
        }
        if ($info[0] * $info[1] > 40_000_000) {
            throw new RuntimeException('Image is too large.');
        }

        $src = @imagecreatefromstring($raw);
        if (! $src) {
            throw new RuntimeException('Could not read the image.');
        }

        // Honour EXIF rotation for photos taken on phones (only present on raw JPEGs).
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file->getRealPath());
            $angle = match ((int) ($exif['Orientation'] ?? 1)) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };
            if ($angle !== 0 && ($rot = imagerotate($src, $angle, 0))) {
                $src = $rot;
            }
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $sx = intdiv($w - $side, 2);
        $sy = intdiv($h - $side, 2);

        $dst = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, self::SIZE, self::SIZE, $side, $side);

        ob_start();
        $ok = imagewebp($dst, null, self::QUALITY);
        $webp = (string) ob_get_clean();
        if (! $ok || $webp === '') {
            throw new RuntimeException('Could not encode the image.');
        }

        $name = Str::uuid()->toString().'.webp';
        if (! Storage::disk(self::DISK)->put(self::DIR.'/'.$name, $webp)) {
            throw new RuntimeException('Could not save the image.');
        }

        return self::DIR.'/'.$name;
    }

    /** Delete a stored avatar (only ever touches files inside the avatars folder). */
    public static function delete(?string $path): void
    {
        if (! $path) {
            return;
        }
        if (str_starts_with($path, self::DIR.'/')) {
            Storage::disk(self::DISK)->delete(self::DIR.'/'.basename($path));

            return;
        }
        // Legacy location (public/uploads/avatars) from before the storage link was used.
        if (str_starts_with($path, 'uploads/avatars/')) {
            $file = public_path('uploads/avatars/'.basename($path));
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** Public URL through the storage link. Uses the current host, so it works on any domain / port. */
    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'uploads/') ? asset($path) : asset('storage/'.$path);
    }
}

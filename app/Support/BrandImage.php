<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Application logo / favicon. Keeps the aspect ratio (unlike Avatar), downsizes to at most
 * 512px on the longest side and stores PNG (transparency kept) on the public disk under "branding/".
 */
class BrandImage
{
    public const DIR = 'branding';

    private const DISK = 'public';

    private const MAX_SIDE = 512;

    public static function rules(): array
    {
        return ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=16,min_height=16'];
    }

    public static function store(UploadedFile $file): string
    {
        $src = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $src) {
            throw new RuntimeException('Could not read the image. Use JPG, PNG or WebP.');
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        $ok = imagepng($dst);
        $png = (string) ob_get_clean();
        if (! $ok || $png === '') {
            throw new RuntimeException('Could not encode the image.');
        }

        $path = self::DIR.'/'.Str::uuid()->toString().'.png';
        if (! Storage::disk(self::DISK)->put($path, $png)) {
            throw new RuntimeException('Could not save the image.');
        }

        return $path;
    }

    public static function delete(?string $path): void
    {
        if ($path && str_starts_with($path, self::DIR.'/')) {
            Storage::disk(self::DISK)->delete(self::DIR.'/'.basename($path));
        }
    }

    public static function url(?string $path): ?string
    {
        return $path ? asset('storage/'.$path) : null;
    }
}

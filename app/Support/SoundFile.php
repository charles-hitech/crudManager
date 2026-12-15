<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Uploaded alert sounds (Settings > Notifications): short audio clips on the public disk under "sounds/". */
class SoundFile
{
    public const DIR = 'sounds';

    private const DISK = 'public';

    public static function rules(): array
    {
        return ['required', 'file', 'mimes:mp3,wav,ogg,m4a,mpga', 'max:300'];
    }

    public static function store(UploadedFile $file): string
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        $ext = in_array($ext, ['wav', 'ogg', 'm4a'], true) ? $ext : 'mp3'; // mp3 / mpga
        $path = self::DIR.'/'.Str::uuid()->toString().'.'.$ext;
        if (! Storage::disk(self::DISK)->put($path, (string) file_get_contents($file->getRealPath()))) {
            throw new RuntimeException('Could not save the sound.');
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

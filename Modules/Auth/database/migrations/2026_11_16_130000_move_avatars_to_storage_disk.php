<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Moves avatars saved under public/uploads/avatars to the public disk (storage link). */
return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk('public');

        foreach (DB::table('users')->where('avatar', 'like', 'uploads/avatars/%')->get(['id', 'avatar']) as $u) {
            $old = public_path($u->avatar);
            $new = 'avatars/'.basename($u->avatar);
            if (is_file($old)) {
                $disk->put($new, (string) file_get_contents($old));
                @unlink($old);
            }
            DB::table('users')->where('id', $u->id)->update(['avatar' => $disk->exists($new) ? $new : null]);
        }

        // The old folder is no longer used.
        @unlink(public_path('uploads/avatars/.gitignore'));
        @rmdir(public_path('uploads/avatars'));
        @rmdir(public_path('uploads'));
    }

    public function down(): void
    {
        // Intentionally a no-op.
    }
};

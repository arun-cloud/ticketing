<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The signed-in user's own profile photo. Uploads are re-encoded to a 256×256 JPEG: that removes
 * location data and anything else embedded in the file, and keeps every avatar small.
 */
class ProfilePhotoController extends Controller
{
    private const SIZE = 256;

    public function store(Request $request)
    {
        $request->validate([
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $image = @imagecreatefromstring((string) file_get_contents($request->file('photo')->getRealPath()));
        if ($image === false) {
            $message = 'This image could not be read. Try a different file.';

            return response()->json(['message' => $message, 'errors' => ['photo' => [$message]]], 422);
        }

        $user = $request->user();
        $disk = (string) config('filesystems.attachments_disk', 's3');
        $path = 'avatars/' . $user->id . '-' . Str::random(12) . '.jpg';

        Storage::disk($disk)->put($path, $this->squareJpeg($image));

        $previous = $user->avatar_path;
        $user->forceFill(['avatar_path' => $path])->save();
        if ($previous) {
            Storage::disk($disk)->delete($previous);
        }

        return response()->json(['avatarUrl' => $user->avatar_url]);
    }

    public function destroy(Request $request)
    {
        $user = $request->user();
        if ($user->avatar_path) {
            Storage::disk((string) config('filesystems.attachments_disk', 's3'))->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return response()->json(['avatarUrl' => null]);
    }

    /** Centre-crop to a square, resize, and encode as JPEG. */
    private function squareJpeg(\GdImage $source): string
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);

        $output = imagecreatetruecolor(self::SIZE, self::SIZE);
        // Transparent PNG/WebP areas become white rather than black.
        imagefill($output, 0, 0, imagecolorallocate($output, 255, 255, 255));
        imagecopyresampled($output, $source, 0, 0, (int) (($width - $side) / 2), (int) (($height - $side) / 2), self::SIZE, self::SIZE, $side, $side);

        ob_start();
        imagejpeg($output, null, 85);

        return (string) ob_get_clean();
    }
}

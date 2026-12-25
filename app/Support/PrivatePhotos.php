<?php

namespace App\Support;

use App\Models\ProjectImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Photos of workers and customers. They are kept outside the public folder and open only through PhotoController. */
class PrivatePhotos
{
    public const DISK = 'local';

    public const FOLDERS = ['attendance', 'staff', 'employees', 'quotations', 'work-orders', 'work-order-signatures'];

    /** Copies a job photo into the public portfolio. Returns null when the file is gone. */
    public static function publish(string $path, string $from = self::DISK): ?string
    {
        if (! Storage::disk($from)->exists($path)) {
            return null;
        }
        $copy = 'projects/'.Str::random(40).'.'.pathinfo($path, PATHINFO_EXTENSION);
        Storage::disk('public')->writeStream($copy, Storage::disk($from)->readStream($path));

        return $copy;
    }

    /** Moves photos saved by earlier versions. Safe to run again. */
    public static function moveFromPublic(): int
    {
        $public = Storage::disk('public');
        foreach (self::FOLDERS as $folder) {
            foreach (ProjectImage::where('image_path', 'like', $folder.'/%')->get() as $image) {
                if ($copy = self::publish($image->image_path, 'public') ?? self::publish($image->image_path)) {
                    $image->update(['image_path' => $copy]);
                }
            }
        }
        $moved = 0;
        foreach (self::FOLDERS as $folder) {
            foreach ($public->allFiles($folder) as $path) {
                $private = Storage::disk(self::DISK);
                $private->writeStream($path, $public->readStream($path));
                if ($private->size($path) !== $public->size($path)) {
                    throw new \RuntimeException("Not copied completely: $path");
                }
                $public->delete($path);
                $moved++;
            }
        }

        return $moved;
    }
}

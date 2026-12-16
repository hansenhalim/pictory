<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Links to files on the app's disk (filament.default_filesystem_disk).
 *
 * When that disk has a public URL (R2 with R2_URL, e.g. https://r2.pictory.id), images shown on
 * a page load from it: the links never change, so browsers and Cloudflare can cache them. R2
 * can't check signatures on a custom domain, so downloads that need a file name (soft copies),
 * sensitive files (payment proofs) and images read through CORS (the frame editor) keep signed
 * links on the S3 endpoint instead.
 */
final class FileUrls
{
    public static function hasPublicUrl(): bool
    {
        return filled(config('filesystems.disks.'.config('filament.default_filesystem_disk').'.url'));
    }

    /**
     * Get a link for showing the file on a page: its public URL if the disk has one, otherwise a
     * signed link valid until the given time (an hour by default).
     */
    public static function preview(string $path, ?DateTimeInterface $expiresAt = null): string
    {
        $disk = Storage::disk(config('filament.default_filesystem_disk'));

        return self::hasPublicUrl()
            ? $disk->url($path)
            : $disk->temporaryUrl($path, $expiresAt ?? now()->addHour());
    }
}

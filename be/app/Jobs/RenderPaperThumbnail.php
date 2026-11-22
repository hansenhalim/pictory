<?php

namespace App\Jobs;

use App\Models\Paper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Render a paper's thumbnail: the paper scaled down to a small WebP, so admin tables listing many
 * papers load quickly instead of fetching every full-size PNG. Papers are opaque, so the
 * thumbnail keeps no alpha channel.
 */
class RenderPaperThumbnail implements ShouldQueue
{
    use Queueable;

    /** Sharp at the 6rem the moment's tables show papers at, on a 2× screen. */
    public const int HEIGHT = 480;

    private const int QUALITY = 80;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Paper $paper) {}

    public function handle(): void
    {
        $paper = $this->paper;
        $disk = Storage::disk(config('filament.default_filesystem_disk'));
        $path = "paper-thumbnails/{$paper->ref}.webp";

        $contents = $disk->get($paper->file_path)
            ?? throw new RuntimeException("Paper {$paper->id} has no file at {$paper->file_path}.");
        $source = imagecreatefromstring($contents)
            ?: throw new RuntimeException("Paper {$paper->id} is not an image GD can read.");

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $height = min(self::HEIGHT, $sourceHeight);
        $width = max(1, (int) round($sourceWidth * $height / $sourceHeight));

        $thumbnail = imagecreatetruecolor($width, $height);
        imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        ob_start();
        imagewebp($thumbnail, null, self::QUALITY);
        $disk->put($path, ob_get_clean());

        $paper->forceFill(['thumbnail_path' => $path])->saveQuietly();
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\RenderPaperThumbnail;
use App\Models\Paper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('papers:thumbnails')]
#[Description('Queue a thumbnail render for every paper that has none yet')]
class RenderPaperThumbnails extends Command
{
    public function handle(): void
    {
        $count = 0;

        Paper::query()
            ->whereNull('thumbnail_path')
            ->lazyById()
            ->each(function (Paper $paper) use (&$count): void {
                RenderPaperThumbnail::dispatch($paper);
                $count++;
            });

        $this->components->info("Queued {$count} paper thumbnails.");
    }
}

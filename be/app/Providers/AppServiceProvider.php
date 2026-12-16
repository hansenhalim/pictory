<?php

namespace App\Providers;

use App\Support\FileUrls;
use Filament\Infolists\Components\ImageEntry;
use Filament\Tables\Columns\ImageColumn;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Show images from the disk's public URL when it has one (see FileUrls). Otherwise
        // Filament signs a link for each, since the disk is private.
        ImageColumn::configureUsing(fn (ImageColumn $column) => $column
            ->visibility(fn (): ?string => FileUrls::hasPublicUrl() ? 'public' : null));
        ImageEntry::configureUsing(fn (ImageEntry $entry) => $entry
            ->visibility(fn (): ?string => FileUrls::hasPublicUrl() ? 'public' : null));
    }
}

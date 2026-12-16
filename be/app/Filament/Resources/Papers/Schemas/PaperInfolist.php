<?php

namespace App\Filament\Resources\Papers\Schemas;

use App\Models\Paper;
use App\Support\FileUrls;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;

class PaperInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(['lg' => 5])
            ->components([
                Group::make([
                    TextEntry::make('ref')
                        ->copyable(),
                    TextEntry::make('created_at')
                        ->dateTime(),
                    TextEntry::make('qrCard.label')
                        ->label('Card')
                        ->url(fn (Paper $record): ?string => $record->qrCard ? route('qr-cards.shared', $record->qrCard->uuid) : null, shouldOpenInNewTab: true)
                        ->placeholder('Not assigned to a card.'),
                    TextEntry::make('feedback')
                        ->extraAttributes(['style' => 'white-space: pre-line'])
                        ->placeholder('No feedback.'),
                    TextEntry::make('note')
                        ->extraAttributes(['style' => 'white-space: pre-line'])
                        ->placeholder('No note.'),
                    ImageEntry::make('photos')
                        ->label('Photos')
                        ->state(fn (Paper $record): array => array_column($record->photos, 'file_path'))
                        ->url(fn (ImageEntry $component, string $state): ?string => $component->getImageUrl($state), shouldOpenInNewTab: true)
                        ->placeholder('No photos from this session.'),
                    ViewEntry::make('clips')
                        ->label('Clips')
                        ->view('filament.papers.videos')
                        ->state(fn (Paper $record): array => collect($record->photos)
                            ->pluck('clip_path')
                            ->filter()
                            ->map(fn (string $path): string => FileUrls::preview($path))
                            ->values()
                            ->all())
                        ->placeholder('No clips from this session.'),
                ])->columnSpan(['lg' => 3]),
                Group::make([
                    ImageEntry::make('file_path')
                        ->label('Paper')
                        ->imageWidth('100%')
                        ->imageHeight('auto'),
                    ViewEntry::make('clip_path')
                        ->label('Clip paper')
                        ->view('filament.papers.videos')
                        ->state(fn (Paper $record): array => $record->clip_path
                            ? [FileUrls::preview($record->clip_path)]
                            : [])
                        ->placeholder('No clip paper for this session.'),
                ])->columnSpan(['lg' => 2]),
            ]);
    }
}

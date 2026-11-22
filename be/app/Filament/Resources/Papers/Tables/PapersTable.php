<?php

namespace App\Filament\Resources\Papers\Tables;

use App\Filament\Resources\QrCards\Tables\QrCardsTable;
use App\Models\Frame;
use App\Models\Paper;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PapersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('thumbnail_path')
                    ->label('Paper')
                    ->state(fn (Paper $record): string => $record->thumbnailOrFilePath()),
                TextColumn::make('ref')
                    ->searchable(),
                TextColumn::make('qrCard.label')
                    ->label('Card')
                    ->placeholder('—'),
                TextColumn::make('moment.name')
                    ->label('Moment')
                    ->placeholder('—'),
                TextColumn::make('photos')
                    ->label('Photos')
                    ->state(fn (Paper $record): int => count($record->photos)),
                TextColumn::make('feedback')
                    ->limit(60)
                    ->tooltip(fn (Paper $record): ?string => $record->feedback)
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('note')
                    ->limit(60)
                    ->tooltip(fn (Paper $record): ?string => $record->note)
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('moment')
                    ->relationship('moment', 'name')
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('moment_id')
                    ->label('In a moment')
                    ->nullable(),
                SelectFilter::make('frame_id')
                    ->label('Frame')
                    ->options(fn (): array => Frame::query()
                        ->latest()
                        ->pluck('id')
                        ->mapWithKeys(fn (int $id): array => [$id => "Frame {$id}"])
                        ->all()),
                TernaryFilter::make('feedback')
                    ->label('Has feedback')
                    ->nullable(),
                TernaryFilter::make('note')
                    ->label('Has note')
                    ->nullable(),
                SelectFilter::make('deck')
                    ->options(fn (): array => QrCardsTable::deckOptions())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'],
                        fn (Builder $query, int|string $deck): Builder => $query->whereRelation('qrCard', 'deck', $deck),
                    )),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}

<?php

namespace App\Filament\Resources\Moments\RelationManagers;

use App\Filament\Resources\Moments\MomentResource;
use App\Filament\Resources\Moments\Schemas\MomentForm;
use App\Filament\Resources\Moments\Tables\AddablePapersTable;
use App\Filament\Resources\Papers\PaperResource;
use App\Models\Moment;
use App\Models\Paper;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TableSelect;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * Curate a moment: its papers in the order the client sees them, oldest first.
 *
 * @property Moment $ownerRecord
 */
class PapersRelationManager extends RelationManager
{
    protected static string $relationship = 'papers';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('qrCard'))
            ->columns([
                ImageColumn::make('thumbnail_path')
                    ->label('Paper')
                    ->state(fn (Paper $record): string => $record->thumbnailOrFilePath())
                    ->imageHeight('6rem'),
                TextColumn::make('number')
                    ->label('#')
                    ->rowIndex(),
                TextColumn::make('cover')
                    ->state(fn (Paper $record): ?string => $record->id === $this->coverPaperId ? 'Cover' : null)
                    ->badge()
                    ->tooltip('Shown when the link is shared, e.g. on WhatsApp.'),
                TextColumn::make('frame_id')
                    ->label('Frame')
                    ->formatStateUsing(fn (int $state): string => "Frame {$state}")
                    ->placeholder('—'),
                TextColumn::make('qrCard.label')
                    ->label('Card')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->dateTime(),
            ])
            ->defaultSort('created_at')
            ->headerActions([
                Action::make('addPapers')
                    ->label('Add papers')
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalWidth('5xl')
                    ->schema([
                        TableSelect::make('papers')
                            ->hiddenLabel()
                            ->tableConfiguration(AddablePapersTable::class)
                            ->multiple()
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->notifyAdded(
                        $this->ownerRecord->addPapers(Paper::query()->whereKey($data['papers'])),
                    )),
                Action::make('addPapersFromFrames')
                    ->label('Add papers from frames')
                    ->icon(Heroicon::OutlinedRectangleStack)
                    ->color('gray')
                    ->schema([
                        MomentForm::framesSelect('frames')
                            ->helperText('Papers removed earlier are added back. Papers in other moments are skipped.')
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->notifyAdded(
                        $this->ownerRecord->addPapersFromFrames(array_values($data['frames'])),
                    )),
            ])
            ->recordActions([
                Action::make('setCover')
                    ->label('Set as cover')
                    ->icon(Heroicon::OutlinedPhoto)
                    ->color('gray')
                    ->hidden(fn (Paper $record): bool => $record->id === $this->coverPaperId)
                    ->action(function (Paper $record): void {
                        $this->ownerRecord->update(['cover_paper_id' => $record->id]);
                        unset($this->coverPaperId);

                        Notification::make()
                            ->title('Cover set')
                            ->body('Shown when the link is shared, e.g. on WhatsApp.')
                            ->success()
                            ->send();
                    }),
                Action::make('view')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->url(fn (Paper $record): string => PaperResource::getUrl('view', ['record' => $record]), shouldOpenInNewTab: true),
                Action::make('remove')
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('danger')
                    ->action(fn (Paper $record) => $this->removePapers([$record->id])),
            ])
            ->toolbarActions([
                BulkAction::make('remove')
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The papers stay in Papers, and can be added back.')
                    ->action(fn (Collection $records) => $this->removePapers($records->modelKeys()))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * The paper the link preview shows: the one the admin chose, or else the first one.
     */
    #[Computed]
    public function coverPaperId(): ?int
    {
        return $this->ownerRecord->resolveCoverPaper()?->id;
    }

    /**
     * @param  list<int|string>  $paperIds
     */
    private function removePapers(array $paperIds): void
    {
        $this->ownerRecord->removePapers($paperIds);
        unset($this->coverPaperId);
    }

    /**
     * @param  array{added: int, skipped: int}  $result
     */
    private function notifyAdded(array $result): void
    {
        unset($this->coverPaperId);
        MomentResource::papersAddedNotification($result)->send();
    }
}

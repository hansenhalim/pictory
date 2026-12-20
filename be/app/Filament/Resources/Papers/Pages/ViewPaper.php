<?php

namespace App\Filament\Resources\Papers\Pages;

use App\Filament\Resources\Papers\PaperResource;
use App\Jobs\RenderClipPaper;
use App\Models\Paper;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

class ViewPaper extends ViewRecord
{
    protected static string $resource = PaperResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('qrCode')
                ->label('QR code')
                ->icon(Heroicon::OutlinedQrCode)
                ->color('gray')
                ->visible(fn (Paper $record): bool => $record->shortCode !== null)
                ->modalHeading('QR code')
                ->modalDescription('The QR code printed on this paper.')
                ->modalWidth(Width::Small)
                ->modalContent(fn (Paper $record): View => view('filament.papers.short-qr-code', [
                    'shortCode' => $record->shortCode,
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->extraModalFooterActions(fn (Paper $record): array => [
                    Action::make('openGuestPage')
                        ->label('Open guest page')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->color('gray')
                        ->url(route('papers.shared', $record->shortCode->code), shouldOpenInNewTab: true),
                ]),
            Action::make('renderClipPaper')
                ->label('Render clip paper')
                ->color('gray')
                ->visible(fn (Paper $record): bool => $record->canRenderClipPaper())
                ->action(function (Paper $record): void {
                    RenderClipPaper::dispatch($record);

                    Notification::make()
                        ->title('Rendering the clip paper')
                        ->body('Reload this page in a minute to see it.')
                        ->success()
                        ->send();
                }),
            DeleteAction::make(),
        ];
    }
}

<?php

namespace App\Filament\Resources\Invoices;

use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Models\Invoice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Livewire\Component;

/**
 * A booking is quoted, converted into an invoice once the client agrees, then paid before the
 * event. Each is sent to the client as a PDF.
 */
class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $recordTitleAttribute = 'number';

    public static function form(Schema $schema): Schema
    {
        return InvoiceForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InvoicesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
        ];
    }

    public static function downloadPdfAction(): Action
    {
        return Action::make('downloadPdf')
            ->label('PDF')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->url(fn (Invoice $record): string => route('invoices.pdf', $record), shouldOpenInNewTab: true);
    }

    /**
     * Turn an agreed quotation into an invoice, numbered from today.
     */
    public static function convertAction(): Action
    {
        return Action::make('convert')
            ->label('Convert to invoice')
            ->icon(Heroicon::OutlinedDocumentCheck)
            ->visible(fn (Invoice $record): bool => $record->isQuotation() && ! $record->isCancelled())
            ->requiresConfirmation()
            ->modalDescription(fn (Invoice $record): string => 'It gets the invoice number '.Invoice::nextNumber(Invoice::INVOICE_PREFIX, today())
                .", and {$record->quotation_number} stays on it for reference.")
            ->action(function (Invoice $record, Component $livewire): void {
                $record->convertToInvoice();

                Notification::make()->title("Converted to {$record->invoice_number}")->success()->send();
                $livewire->redirect(self::getUrl('edit', ['record' => $record]));
            });
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancelInvoice')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Invoice $record): bool => ! $record->isCancelled() && $record->status !== 'paid')
            ->requiresConfirmation()
            ->modalHeading(fn (Invoice $record): string => "Cancel {$record->number}?")
            ->modalDescription('It is kept with its number, which is not given out again, and can no longer be edited.')
            ->action(function (Invoice $record, Component $livewire): void {
                $record->cancel();

                Notification::make()->title("Cancelled {$record->number}")->success()->send();
                $livewire->redirect(self::getUrl('edit', ['record' => $record]));
            });
    }

    /**
     * Delete a quotation that was never sent. An invoice is cancelled instead, so its number stays accounted for.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (Invoice $record): bool => $record->isQuotation());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'create' => CreateInvoice::route('/create'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }
}

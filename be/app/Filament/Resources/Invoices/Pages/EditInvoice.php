<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Invoice;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Override;

/**
 * @property Invoice $record
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            InvoiceResource::convertAction(),
            InvoiceResource::downloadPdfAction(),
            InvoiceResource::cancelAction(),
            InvoiceResource::deleteAction(),
        ];
    }

    /**
     * A paid or cancelled invoice is final, so there is nothing to save.
     */
    #[Override]
    protected function getFormActions(): array
    {
        return $this->record->isLocked() ? [] : parent::getFormActions();
    }

    /**
     * Keep the total from dropping below what the client has already paid.
     */
    protected function beforeSave(): void
    {
        abort_if($this->record->isLocked(), 403);

        $subtotal = collect($this->data['lines'] ?? [])->sum(fn (array $line): int => InvoiceForm::parseRupiah($line['amount'] ?? null));
        $total = $subtotal - Invoice::discountFor($subtotal, (float) ($this->data['discount_percent'] ?? 0));
        $paid = $this->record->paid;

        if ($total < $paid) {
            Notification::make()
                ->title('The total is less than what was paid')
                ->body('The client has paid '.Invoice::formatRupiah($paid).', but the new total is '.Invoice::formatRupiah($total).'.')
                ->danger()
                ->send();

            $this->halt();
        }
    }
}

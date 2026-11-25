<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Override;

/**
 * @property Invoice $record
 */
class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    #[Override]
    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()->title("Created {$this->record->quotation_number}")->success();
    }

    /**
     * Download the PDF or convert it next, on the edit page.
     */
    #[Override]
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record]);
    }
}

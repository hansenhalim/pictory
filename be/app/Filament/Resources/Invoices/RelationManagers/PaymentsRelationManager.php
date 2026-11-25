<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;

/**
 * The transfers received for an invoice: a down payment and the rest, or all of it at once.
 *
 * @property Invoice $ownerRecord
 */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Payments';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('paid_on')
                    ->default(now())
                    ->required(),
                InvoiceForm::rupiahInput('amount')
                    ->default(fn (): int => $this->balance())
                    ->helperText(fn (): string => 'Still to pay: '.Invoice::formatRupiah($this->balance()))
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (InvoiceForm::parseRupiah($value) > $this->balance()) {
                            $fail('This is more than the '.Invoice::formatRupiah($this->balance()).' still to pay.');
                        }
                    }),
                FileUpload::make('proof_path')
                    ->label('Transfer proof')
                    ->image()
                    ->directory('invoice-payments')
                    ->visibility('private')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitle(fn (InvoicePayment $record): string => Invoice::formatRupiah($record->amount).' on '.$record->paid_on->format('j M Y'))
            ->columns([
                TextColumn::make('paid_on')
                    ->date(),
                TextColumn::make('amount')
                    ->formatStateUsing(fn (int $state): string => Invoice::formatRupiah($state)),
                TextColumn::make('proof_path')
                    ->label('Proof')
                    ->formatStateUsing(fn (): string => 'View')
                    ->icon(Heroicon::OutlinedPhoto)
                    ->url(fn (InvoicePayment $record): ?string => $record->proof_path
                        ? Storage::disk(config('filament.default_filesystem_disk'))->temporaryUrl($record->proof_path, now()->addHour())
                        : null, shouldOpenInNewTab: true)
                    ->placeholder('—'),
            ])
            ->defaultSort('paid_on')
            ->paginated(false)
            ->headerActions([
                CreateAction::make()
                    ->label('Record payment')
                    ->modalHeading('Record payment')
                    ->createAnother(false)
                    ->visible(fn (): bool => ! $this->ownerRecord->isQuotation()
                        && ! $this->ownerRecord->isCancelled()
                        && $this->balance() > 0)
                    ->after(fn () => $this->reloadInvoice()),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->visible(fn (): bool => ! $this->ownerRecord->isCancelled())
                    ->after(fn () => $this->reloadInvoice()),
            ]);
    }

    /**
     * What is still to pay, counting payments recorded since the page loaded.
     */
    private function balance(): int
    {
        return $this->ownerRecord->load(['lines', 'payments'])->balance;
    }

    /**
     * Reload the invoice page, whose status, totals and lock follow the payments.
     */
    private function reloadInvoice(): void
    {
        $this->redirect(InvoiceResource::getUrl('edit', ['record' => $this->ownerRecord]));
    }
}

<?php

namespace App\Filament\Resources\Invoices\Tables;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InvoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['lines', 'payments']))
            ->columns([
                TextColumn::make('number')
                    ->weight('bold')
                    ->description(fn (Invoice $record): ?string => $record->invoice_number ? $record->quotation_number : null)
                    ->searchable(['quotation_number', 'invoice_number'])
                    ->copyable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Invoice::STATUSES[$state])
                    ->color(fn (string $state): string => Invoice::STATUS_COLORS[$state]),
                TextColumn::make('client_name')
                    ->label('Client')
                    ->description(fn (Invoice $record): ?string => $record->client_code)
                    ->searchable(['client_name', 'client_code']),
                TextColumn::make('event_name')
                    ->label('Event')
                    ->searchable()
                    ->limit(32),
                TextColumn::make('event_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('total')
                    ->state(fn (Invoice $record): string => Invoice::formatRupiah($record->total))
                    ->alignEnd(),
                TextColumn::make('balance')
                    ->state(fn (Invoice $record): ?string => $record->isQuotation() || $record->isCancelled() || $record->balance === 0
                        ? null
                        : Invoice::formatRupiah($record->balance))
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(Invoice::STATUSES)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->inStatus($data['value'])
                        : $query),
            ])
            ->recordActions([
                InvoiceResource::downloadPdfAction(),
                EditAction::make(),
            ]);
    }
}

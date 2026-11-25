<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\RawJs;
use Illuminate\Support\HtmlString;

class InvoiceForm
{
    public static function configure(Schema $schema): Schema
    {
        $isLocked = fn (?Invoice $record): bool => (bool) $record?->isLocked();

        return $schema
            ->columns(3)
            ->components([
                Grid::make(1)
                    ->columnSpan(2)
                    ->schema([
                        self::clientSection()->disabled($isLocked),
                        self::eventSection()->disabled($isLocked),
                        self::billingSection()->disabled($isLocked),
                    ]),
                Grid::make(1)
                    ->columnSpan(1)
                    ->schema([
                        self::documentSection()->disabled($isLocked),
                        self::totalsSection(),
                    ]),
            ]);
    }

    private static function clientSection(): Section
    {
        return Section::make('Client')
            ->columns(2)
            ->schema([
                TextInput::make('client_code')
                    ->label('Client code')
                    ->placeholder('NDC::YTH')
                    ->helperText('For clients who book again, e.g. NDC or NDC::YTH. Leave blank for a one-off client.')
                    ->datalist(fn (): array => self::pastClientCodes())
                    ->regex(Invoice::CLIENT_CODE_PATTERN)
                    ->validationMessages(['regex' => 'Use letters and digits, optionally followed by :: and a sub-code, e.g. NDC::YTH.'])
                    ->dehydrateStateUsing(fn (?string $state): ?string => Invoice::normalizeClientCode($state))
                    ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => self::fillClientFromCode($get, $set, $state))
                    ->columnSpanFull(),
                TextInput::make('client_name')
                    ->label('Name')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('Cynthia'),
                TextInput::make('client_whatsapp')
                    ->label('WhatsApp')
                    ->tel()
                    ->maxLength(255)
                    ->placeholder('+62 812 3456 7890'),
                TextInput::make('client_subtitle')
                    ->label('Subtitle')
                    ->helperText('Printed under the name, e.g. their role or organisation.')
                    ->maxLength(255)
                    ->placeholder('Panitia Acara NDC Padel Competition')
                    ->columnSpanFull(),
            ]);
    }

    private static function eventSection(): Section
    {
        return Section::make('Event')
            ->columns(3)
            ->schema([
                TextInput::make('event_name')
                    ->label('Name')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('NDC Padel Competition')
                    ->columnSpanFull(),
                DatePicker::make('event_date')
                    ->label('Date')
                    ->required(),
                TimePicker::make('event_starts_at')
                    ->label('From')
                    ->seconds(false),
                TimePicker::make('event_ends_at')
                    ->label('Until')
                    ->seconds(false)
                    ->after('event_starts_at'),
                TextInput::make('venue')
                    ->maxLength(255)
                    ->placeholder('Northplay Padel Alam Sutera')
                    ->columnSpanFull(),
                Select::make('moment_id')
                    ->label('Moment')
                    ->helperText('Link the moment once the event has one.')
                    ->relationship('moment', 'name')
                    ->searchable()
                    ->preload()
                    ->columnSpanFull(),
            ]);
    }

    private static function billingSection(): Section
    {
        return Section::make('Billing')
            ->schema([
                Repeater::make('lines')
                    ->relationship()
                    ->orderColumn('position')
                    ->table([
                        TableColumn::make('Description'),
                        TableColumn::make('Amount')->width('14rem'),
                    ])
                    ->compact()
                    ->schema([
                        TextInput::make('description')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('3 Hours Unlimited Photobooth')
                            ->datalist(fn (): array => array_keys(self::pastLinePrices()))
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                $price = self::pastLinePrices()[$state] ?? null;

                                if ($price !== null && blank($get('amount'))) {
                                    $set('amount', $price);
                                }
                            }),
                        self::rupiahInput('amount')
                            ->required(),
                    ])
                    ->defaultItems(1)
                    ->minItems(1)
                    ->addActionLabel('Add line')
                    ->live(),
                TextInput::make('discount_percent')
                    ->label('Discount')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->suffix('%')
                    ->default(0)
                    ->required()
                    ->live(onBlur: true),
                Textarea::make('notes')
                    ->helperText('One bullet point per line, e.g. "Backdrop: Event Backdrop".')
                    ->rows(4),
            ]);
    }

    private static function documentSection(): Section
    {
        return Section::make('Document')
            ->schema([
                TextEntry::make('quotation_number')
                    ->label('Quotation')
                    ->state(fn (?Invoice $record): string => $record?->quotation_number ?? 'Numbered on create')
                    ->copyable(fn (?Invoice $record): bool => $record !== null),
                TextEntry::make('invoice_number')
                    ->label('Invoice')
                    ->placeholder('Numbered on convert')
                    ->copyable()
                    ->hiddenOn('create'),
                DatePicker::make('quoted_on')
                    ->label('Quotation date')
                    ->helperText('The quotation number is taken from this date on create, and stays the same if it changes later.')
                    ->default(now())
                    ->required()
                    ->disabled(fn (?Invoice $record): bool => $record !== null && ! $record->isQuotation()),
                TextEntry::make('invoiced_on')
                    ->label('Invoice date')
                    ->date()
                    ->hidden(fn (?Invoice $record): bool => $record?->invoiced_on === null),
            ]);
    }

    /**
     * The money block as it will be printed, updated as lines and the discount change.
     */
    private static function totalsSection(): Section
    {
        return Section::make('Total')
            ->schema([
                TextEntry::make('totals')
                    ->hiddenLabel()
                    ->state(function (Get $get, ?Invoice $record): HtmlString {
                        $subtotal = collect($get('lines') ?? [])
                            ->sum(fn (array $line): int => self::parseRupiah($line['amount'] ?? null));
                        $percent = (float) ($get('discount_percent') ?: 0);
                        $discount = Invoice::discountFor($subtotal, $percent);
                        $total = $subtotal - $discount;
                        $paid = $record?->paid ?? 0;

                        $rows = [['Sub Total', Invoice::formatRupiah($subtotal)]];

                        if ($discount > 0) {
                            $rows[] = ['Disc. '.rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',').'%', '-'.Invoice::formatRupiah($discount)];
                        }

                        $rows[] = ['<strong>Total</strong>', '<strong>'.e(Invoice::formatRupiah($total)).'</strong>'];

                        if ($paid > 0) {
                            $rows[] = ['Paid', '-'.Invoice::formatRupiah($paid)];
                            $rows[] = ['<strong>Balance</strong>', '<strong>'.e(Invoice::formatRupiah(max(0, $total - $paid))).'</strong>'];
                        }

                        return new HtmlString('<table style="width:100%">'.collect($rows)->map(fn (array $row): string => '<tr>'
                            .'<td style="padding:.15rem 0">'.(str_starts_with($row[0], '<') ? $row[0] : e($row[0])).'</td>'
                            .'<td style="padding:.15rem 0;text-align:right;font-variant-numeric:tabular-nums">'.(str_starts_with($row[1], '<') ? $row[1] : e($row[1])).'</td>'
                            .'</tr>')->implode('').'</table>');
                    }),
            ]);
    }

    /**
     * A rupiah amount typed with thousands dots, e.g. "3.000.000", and saved as a whole number.
     */
    public static function rupiahInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->prefix('Rp')
            ->mask(RawJs::make("\$money(\$input, ',', '.', 0)"))
            ->stripCharacters('.')
            ->numeric()
            ->minValue(0)
            ->live(onBlur: true);
    }

    public static function parseRupiah(mixed $amount): int
    {
        return (int) preg_replace('/\D/', '', (string) $amount);
    }

    /**
     * The client codes used before, so a returning client is picked rather than typed anew.
     *
     * @return list<string>
     */
    private static function pastClientCodes(): array
    {
        return Invoice::query()->whereNotNull('client_code')->distinct()->orderBy('client_code')->pluck('client_code')->all();
    }

    /**
     * Fill in the client's details from their latest booking under this code, leaving any already typed.
     */
    private static function fillClientFromCode(Get $get, Set $set, ?string $code): void
    {
        $code = Invoice::normalizeClientCode($code);
        $set('client_code', $code);

        if ($code === null) {
            return;
        }

        $latest = Invoice::query()->where('client_code', $code)->latest('id')->first();

        if (! $latest) {
            return;
        }

        foreach (['client_name', 'client_subtitle', 'client_whatsapp'] as $field) {
            if (blank($get($field))) {
                $set($field, $latest->{$field});
            }
        }
    }

    /**
     * Each line description used before, with the amount it was last billed for.
     *
     * @return array<string, int>
     */
    private static function pastLinePrices(): array
    {
        return InvoiceLine::query()
            ->whereIn('id', InvoiceLine::query()->selectRaw('max(id)')->groupBy('description'))
            ->orderBy('description')
            ->pluck('amount', 'description')
            ->all();
    }
}

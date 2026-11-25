<?php

namespace App\Models;

use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A client's booking, billed before the event: it starts as a quotation and, once the client
 * agrees, is converted into an invoice, which the client pays in one transfer or a down payment
 * and the rest. It is sent to the client as a PDF.
 *
 * A number is given once and never changes, so one sent to a client stays valid: the quotation's
 * on create, from the quotation date, and the invoice's on convert, from that day. Each is its
 * prefix, the date and the day's counter for that prefix, e.g. "INV2026112401". Cancelled ones
 * keep theirs, so a counter can skip.
 *
 * The client is typed in on each booking. A client who books again is recognised by their client
 * code, e.g. "NDC" or "NDC::YTH" for NDC's youth events, whose group is the part before "::"; one
 * without a code, like a wedding couple, is a one-off.
 *
 * @property Carbon $quoted_on
 * @property Carbon|null $invoiced_on
 * @property Carbon|null $cancelled_at
 * @property Carbon $event_date
 * @property string|null $event_starts_at As "HH:MM:SS".
 * @property string|null $event_ends_at As "HH:MM:SS".
 * @property string $discount_percent
 * @property-read string $number The invoice number once converted, else the quotation's.
 * @property-read string $status One of the keys of `STATUSES`.
 * @property-read int $subtotal
 * @property-read int $discount
 * @property-read int $total
 * @property-read int $paid
 * @property-read int $balance
 */
#[Fillable([
    'quoted_on', 'client_name', 'client_subtitle', 'client_whatsapp', 'client_code', 'event_name', 'event_date',
    'event_starts_at', 'event_ends_at', 'venue', 'discount_percent', 'notes', 'moment_id',
])]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    public const string QUOTATION_PREFIX = 'QUO';

    public const string INVOICE_PREFIX = 'INV';

    public const array STATUSES = [
        'quotation' => 'Quotation',
        'unpaid' => 'Unpaid',
        'down_paid' => 'DP',
        'paid' => 'Paid',
        'cancelled' => 'Cancelled',
    ];

    public const array STATUS_COLORS = [
        'quotation' => 'gray',
        'unpaid' => 'danger',
        'down_paid' => 'warning',
        'paid' => 'success',
        'cancelled' => 'gray',
    ];

    /**
     * A client code: letters and digits, optionally followed by "::" and a sub-code.
     */
    public const string CLIENT_CODE_PATTERN = '/^[A-Z0-9]+(::[A-Z0-9]+)?$/';

    /**
     * The next number for a prefix on a day, e.g. "QUO2026112403" after "QUO2026112402".
     */
    public static function nextNumber(string $prefix, Carbon $date): string
    {
        $stem = $prefix.$date->format('Ymd');
        $column = $prefix === self::INVOICE_PREFIX ? 'invoice_number' : 'quotation_number';

        $last = self::query()->where($column, 'like', $stem.'%')->pluck($column)
            ->map(fn (string $number): int => (int) Str::after($number, $stem))
            ->max() ?? 0;

        return $stem.str_pad((string) ($last + 1), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Uppercase a client code as typed, with spaces dropped; blank means no code.
     */
    public static function normalizeClientCode(?string $code): ?string
    {
        $code = Str::of((string) $code)->upper()->replaceMatches('/\s+/', '')->toString();

        return $code === '' ? null : $code;
    }

    /**
     * Narrow to invoices in a status, worked out in SQL the way `status` works it out.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inStatus(Builder $query, string $status): void
    {
        $subtotal = '(select coalesce(sum(amount), 0) from invoice_lines where invoice_lines.invoice_id = invoices.id)';
        $total = "({$subtotal} - round({$subtotal} * discount_percent / 100))";
        $paid = '(select coalesce(sum(amount), 0) from invoice_payments where invoice_payments.invoice_id = invoices.id)';

        match ($status) {
            'cancelled' => $query->whereNotNull('cancelled_at'),
            'quotation' => $query->whereNull('cancelled_at')->whereNull('invoice_number'),
            'unpaid' => $query->whereNull('cancelled_at')->whereNotNull('invoice_number')->whereRaw("{$paid} = 0"),
            'down_paid' => $query->whereNull('cancelled_at')->whereNotNull('invoice_number')->whereRaw("{$paid} > 0 and {$paid} < {$total}"),
            'paid' => $query->whereNull('cancelled_at')->whereNotNull('invoice_number')->whereRaw("{$paid} > 0 and {$paid} >= {$total}"),
            default => null,
        };
    }

    protected static function booted(): void
    {
        static::creating(function (self $invoice): void {
            $invoice->quoted_on ??= today();
            $invoice->quotation_number ??= self::nextNumber(self::QUOTATION_PREFIX, $invoice->quoted_on);
        });

        static::saving(function (self $invoice): void {
            $invoice->client_code = self::normalizeClientCode($invoice->client_code);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quoted_on' => 'date',
            'invoiced_on' => 'date',
            'cancelled_at' => 'datetime',
            'event_date' => 'date',
            'discount_percent' => 'decimal:2',
        ];
    }

    /**
     * Get the services billed, in the order they are listed.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Get the transfers received for this invoice.
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('paid_on')->orderBy('id');
    }

    /**
     * Get the moment of the event, once it is linked.
     *
     * @return BelongsTo<Moment, $this>
     */
    public function moment(): BelongsTo
    {
        return $this->belongsTo(Moment::class);
    }

    public function isQuotation(): bool
    {
        return $this->invoice_number === null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Whether it can no longer be edited: once fully paid or cancelled.
     */
    public function isLocked(): bool
    {
        return in_array($this->status, ['paid', 'cancelled'], true);
    }

    /**
     * Turn the quotation into an invoice, numbered from today.
     */
    public function convertToInvoice(): void
    {
        DB::transaction(function (): void {
            $this->invoiced_on = today();
            $this->invoice_number = self::nextNumber(self::INVOICE_PREFIX, $this->invoiced_on);
            $this->save();
        });
    }

    public function cancel(): void
    {
        $this->cancelled_at = now();
        $this->save();
    }

    /**
     * @return Attribute<string, never>
     */
    protected function number(): Attribute
    {
        return Attribute::get(fn (): string => $this->invoice_number ?? $this->quotation_number);
    }

    /**
     * @return Attribute<string, never>
     */
    protected function status(): Attribute
    {
        return Attribute::get(fn (): string => match (true) {
            $this->isCancelled() => 'cancelled',
            $this->isQuotation() => 'quotation',
            $this->paid === 0 => 'unpaid',
            $this->paid < $this->total => 'down_paid',
            default => 'paid',
        });
    }

    /**
     * @return Attribute<int, never>
     */
    protected function subtotal(): Attribute
    {
        return Attribute::get(fn (): int => (int) $this->lines->sum('amount'));
    }

    /**
     * The discount in rupiah, rounded to the nearest one.
     *
     * @return Attribute<int, never>
     */
    protected function discount(): Attribute
    {
        return Attribute::get(fn (): int => self::discountFor($this->subtotal, (float) $this->discount_percent));
    }

    /**
     * @return Attribute<int, never>
     */
    protected function total(): Attribute
    {
        return Attribute::get(fn (): int => $this->subtotal - $this->discount);
    }

    /**
     * @return Attribute<int, never>
     */
    protected function paid(): Attribute
    {
        return Attribute::get(fn (): int => (int) $this->payments->sum('amount'));
    }

    /**
     * @return Attribute<int, never>
     */
    protected function balance(): Attribute
    {
        return Attribute::get(fn (): int => max(0, $this->total - $this->paid));
    }

    public static function discountFor(int $subtotal, float $percent): int
    {
        return (int) round($subtotal * $percent / 100);
    }

    /**
     * Rupiah as printed, e.g. "Rp. 2.700.000".
     */
    public static function formatRupiah(int $amount): string
    {
        return 'Rp. '.number_format($amount, 0, ',', '.');
    }

    /**
     * The discount's label as printed, e.g. "Disc. 10%" or "Disc. 12,5%".
     */
    public function discountLabel(): string
    {
        return 'Disc. '.rtrim(rtrim(number_format((float) $this->discount_percent, 2, ',', '.'), '0'), ',').'%';
    }

    /**
     * The date the document was issued: the invoice's once converted, else the quotation's.
     */
    public function issuedOn(): Carbon
    {
        return $this->invoiced_on ?? $this->quoted_on;
    }

    /**
     * The event's hours as printed, e.g. "11.00–14.00", or null when not set.
     */
    public function eventHours(): ?string
    {
        $format = fn (?string $time): ?string => $time ? Str::of($time)->substr(0, 5)->replace(':', '.')->toString() : null;

        return match (true) {
            $this->event_starts_at && $this->event_ends_at => $format($this->event_starts_at).'–'.$format($this->event_ends_at),
            (bool) $this->event_starts_at => $format($this->event_starts_at),
            default => null,
        };
    }

    /**
     * The notes as bullet points, one per non-blank line.
     *
     * @return list<string>
     */
    public function noteLines(): array
    {
        return Str::of((string) $this->notes)->explode("\n")
            ->map(fn (string $line): string => trim(ltrim(trim($line), '-•*')))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The PDF's file name, e.g. "INV2026112401 NDC Padel Competition.pdf".
     */
    public function pdfFileName(): string
    {
        return Str::of($this->number.' '.$this->event_name)->replaceMatches('/[^\pL\pN &().-]+/u', '')->squish()->append('.pdf')->toString();
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A transfer received for an invoice: the down payment, the rest, or all of it at once.
 *
 * @property Carbon $paid_on
 * @property string|null $proof_path A screenshot of the transfer, kept private.
 */
#[Fillable(['paid_on', 'amount', 'proof_path'])]
class InvoicePayment extends Model
{
    protected static function booted(): void
    {
        static::deleted(function (self $payment): void {
            if ($payment->proof_path) {
                Storage::disk(config('filament.default_filesystem_disk'))->delete($payment->proof_path);
            }
        });
    }

    /**
     * Get the invoice this payment was made for.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'amount' => 'integer',
        ];
    }
}

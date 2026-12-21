<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCurrentFacility;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['facility_id', 'patient_id', 'invoice_id', 'payment_id', 'refund_number', 'amount', 'refund_method_id', 'reason', 'transaction_reference', 'status', 'requested_by', 'approved_by', 'approved_at', 'processed_by', 'processed_at', 'cashier_session_id', 'notes'])]
class PaymentRefund extends Model
{
    use BelongsToCurrentFacility, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'approved_at' => 'datetime', 'processed_at' => 'datetime'];
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'refund_method_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    /** The refunded item's name and quantity, kept in notes when the refund was made. */
    public function itemSummary(): array
    {
        preg_match('/quantity=([\d.]+); item=(.*)$/', (string) $this->notes, $match);

        return ['quantity' => isset($match[1]) ? (float) $match[1] : null, 'item' => $match[2] ?? null];
    }
}

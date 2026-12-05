<?php
namespace App\Models\Sales;

use Illuminate\Database\Eloquent\Model;
use App\Models\Customer\Customer;
use App\Models\User;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;

class Sale extends Model
{
    use LogsActivity;

    public $timestamps = false;
    // created_at needs an explicit cast because $timestamps=false stops
    // Eloquent's default date-casting too — without this, ->created_at is
    // a raw string and every ->format() call on it (SalesHistory,
    // InvoiceView, the portal dashboard) fatal-errors.
    protected $casts = ['additional_charges' => 'array', 'created_at' => 'datetime'];
    protected $fillable = [
        'customer_id', 'referral_customer_id', 'invoice_number', 'type',
        'additional_charges', 'discount', 'gst_jewellery_percent', 'gst_hallmark_percent', 'gst_amount', 'gst_hallmark_amount', 'round_off', 'final_discount', 'adjustment_type', 'adjustment_value', 'accountant_note',
        'order_override_note', 'total', 'confirmed_by_accountant', 'verified_without_tally', 'created_by',
    ];

    protected static function booted()
    {
        static::creating(fn ($sale) => $sale->created_at ??= now());
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->belongsToMany(\App\Models\Stock\Item::class, 'sale_items')
            ->withPivot('price_at_sale', 'weight_listed', 'weight_at_sale', 'weight_note', 'making_kind', 'making_default_rate', 'making_rate', 'making_amount');
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class);
    }

    public function cancellation()
    {
        return $this->hasOne(SaleCancellation::class);
    }

    public function returns()
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function getReturnedAmountAttribute(): float
    {
        return (float) ($this->returns_sum_amount ?? ($this->relationLoaded('returns') ? $this->returns->sum('amount') : $this->returns()->sum('amount')));
    }

    public function scopeWithOutstandingBalance($query)
    {
        return $query->whereRaw('sales.total
            - COALESCE((select sum(amount) from sale_returns where sale_returns.sale_id = sales.id), 0)
            - COALESCE((select sum(amount) from sale_payments where sale_payments.sale_id = sales.id), 0)
            + COALESCE((select sum(settlement_amount) from sale_returns where sale_returns.sale_id = sales.id), 0) > 0.005');
    }

    public function isCancelled(): bool
    {
        return $this->relationLoaded('cancellation') ? $this->cancellation !== null : $this->cancellation()->exists();
    }

    /** Sales that still stand: everything but the cancelled ones. */
    public function scopeNotCancelled($query)
    {
        return $query->whereDoesntHave('cancellation');
    }

    public function referrer()
    {
        return $this->belongsTo(Customer::class, 'referral_customer_id');
    }

    /** What has been paid so far, across every part. */
    public function getPaidAttribute(): float
    {
        return round((float) ($this->payments_sum_amount ?? $this->payments()->sum('amount')), 2);
    }

    /** Worked out, never stored: the bill less everything paid. */
    public function getBalanceAttribute(): float
    {
        $settled = $this->returns_sum_settlement_amount ?? ($this->relationLoaded('returns') ? $this->returns->sum('settlement_amount') : $this->returns()->sum('settlement_amount'));

        return max(0, round((float) $this->total - $this->returned_amount - $this->paid + (float) $settled, 2));
    }

    public function getTallyNumberAttribute(): ?string
    {
        return $this->confirmed_by_accountant && ! $this->verified_without_tally ? $this->invoice_number : null;
    }

    /** The bill number staff read: the Tally bill number once verified, else the holding reference. */
    public function getBillNumberAttribute(): string
    {
        return $this->tally_number ?? ($this->confirmed_by_accountant ? 'Sale #' : 'Reserved #') . $this->id;
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Feeds the Audit Log Viewer (Section 17). Sales rows are insert-only
    // (rule 1), so only "created" fires — a clean audit trail per sale.
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['customer_id', 'invoice_number', 'type', 'total', 'discount', 'confirmed_by_accountant', 'verified_without_tally', 'created_by'])
            ->useLogName('sale');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Deal extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'deal_number',
        'lead_id',
        'quotation_id',
        'customer_name',
        'customer_email',
        'customer_phone',
        'customer_city',
        'customer_state',
        'customer_address',
        'vehicle_segment',
        'brand_id',
        'brand_name',
        'model_variant',
        'color',
        'vin_chassis_number',
        'engine_number',
        'registration_number',
        'total_amount',
        'price_breakdown',
        'pending_price_breakdown',
        'price_revision_status',
        'price_revision_requested_by',
        'price_revision_manager_id',
        'price_revision_reason',
        'price_revision_action_at',
        'discount_amount',
        'cash_discount',
        'accessories_discount',
        'other_discount',
        'discount_approval_status',
        'net_amount',
        'total_paid',
        'balance_due',
        'payment_status',
        'deal_status',
        'booking_date',
        'expected_delivery_date',
        'actual_delivery_date',
        'sales_executive_id',
        'sales_executive_name',
        'created_by',
        'payment_terms',
        'delivery_terms',
        'notes',
        'cancellation_reason',
    ];

    protected $casts = [
        'booking_date' => 'date:Y-m-d',
        'expected_delivery_date' => 'date:Y-m-d',
        'actual_delivery_date' => 'date:Y-m-d',
        'total_amount' => 'float',
        'price_breakdown' => 'array',
        'pending_price_breakdown' => 'array',
        'price_revision_action_at' => 'datetime',
        'discount_amount' => 'float',
        'cash_discount' => 'float',
        'accessories_discount' => 'string',
        'other_discount' => 'float',
        'net_amount' => 'float',
        'total_paid' => 'float',
        'balance_due' => 'float',
    ];

    /**
     * Normalize structured vehicle price breakdown fields.
     */
    public static function normalizePriceBreakdown($input): ?array
    {
        if (!is_array($input)) {
            return null;
        }
        $keys = [
            'csd_price',
            'rto',
            'insurance',
            'accessories',
            'amc',
            'ms_rewards',
            'service_charge',
            'model_difference',
            'transportation',
        ];
        $normalized = [];
        foreach ($keys as $k) {
            $normalized[$k] = max(0.0, (float) ($input[$k] ?? 0));
        }
        return $normalized;
    }

    /**
     * Normalize accessories_discount value (accepts digits, text, or combined)
     */
    public static function normalizeAccessoriesDiscount($value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || preg_match('/^0+(\.0+)?$/', $raw)) {
            return '0';
        }
        if (preg_match('/^(\d+)\.00$/', $raw, $m)) {
            return $m[1];
        }
        return mb_substr($raw, 0, 255);
    }

    /**
     * Numeric value for Net Payable math when accessories_discount is purely numeric
     */
    public static function accessoriesNumericValue($value): float
    {
        $norm = self::normalizeAccessoriesDiscount($value);
        return is_numeric($norm) ? max(0.0, (float) $norm) : 0.0;
    }

    /**
     * Whether any non-zero/non-empty accessories discount or part name was entered
     */
    public static function hasAccessoriesDiscount($value): bool
    {
        $norm = self::normalizeAccessoriesDiscount($value);
        if ($norm === '' || $norm === '0') {
            return false;
        }
        return !is_numeric($norm) || (float) $norm > 0;
    }

    /**
     * Display-friendly string for logs/reasons/dashboard
     */
    public static function formatAccessoriesDisplay($value): string
    {
        $norm = self::normalizeAccessoriesDiscount($value);
        if (!self::hasAccessoriesDiscount($norm)) {
            return '₹0';
        }
        return is_numeric($norm) ? '₹' . number_format((float) $norm, 0) : $norm;
    }

    protected $appends = [
        'payment_percentage',
        'balance_amount',
    ];

    /**
     * Accessor: Return balance amount alias for balance_due
     */
    public function getBalanceAmountAttribute(): float
    {
        return (float) ($this->attributes['balance_due'] ?? 0);
    }

    /**
     * Accessor: Calculate payment completion percentage
     */
    public function getPaymentPercentageAttribute(): float
    {
        $net = (float) $this->net_amount;
        if ($net <= 0) {
            return 0.0;
        }

        $percentage = ((float) $this->total_paid / $net) * 100;
        return round(min(100.0, max(0.0, $percentage)), 2);
    }

    /**
     * Relationship: Deal belongs to a Lead
     */
    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    /**
     * Relationship: Deal belongs to an optional Quotation
     */
    public function quotation()
    {
        return $this->belongsTo(Quotation::class, 'quotation_id');
    }

    /**
     * Relationship: Deal belongs to a Brand
     */
    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    /**
     * Relationship: Deal assigned to Sales Executive
     */
    public function salesExecutive()
    {
        return $this->belongsTo(User::class, 'sales_executive_id');
    }

    /**
     * Relationship: Deal created by a User
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Relationship: Deal has many payment records
     */
    public function payments()
    {
        return $this->hasMany(DealPayment::class, 'deal_id')->orderBy('payment_date', 'asc')->orderBy('id', 'asc');
    }

    /**
     * Relationship: Cleared payments only
     */
    public function clearedPayments()
    {
        return $this->hasMany(DealPayment::class, 'deal_id')->where('status', 'cleared');
    }

    /**
     * Relationship: Insurance records for this Deal
     */
    public function insurances()
    {
        return $this->hasMany(Insurance::class, 'deal_id')->latest('id');
    }

    /**
     * Relationship: Discount approval requests linked to this Deal
     */
    public function discountApprovals()
    {
        return $this->hasMany(DiscountApproval::class, 'deal_id')->latest('id');
    }

    public function latestDiscountApproval()
    {
        return $this->hasOne(DiscountApproval::class, 'deal_id')->latestOfMany();
    }

    /**
     * Recalculate financial totals and payment status based on payments
     */
    public function recalculateFinancials(): void
    {
        // Calculate Net Payable Amount
        $totalAmount = (float) ($this->total_amount ?? 0);
        $discountAmount = (float) ($this->discount_amount ?? 0);
        $netAmount = max(0.0, $totalAmount - $discountAmount);

        // Sum payment receipts (all non-rejected, non-bounced, approved payments count towards total paid)
        $totalPaid = (float) $this->payments()
            ->whereNotIn('status', ['rejected', 'bounced'])
            ->where(function ($q) {
                $q->whereNull('approval_stage')
                  ->orWhere('approval_stage', 'approved');
            })
            ->sum('amount');

        if ($this->deal_status === 'cancelled') {
            $balanceDue = 0.0;
            $paymentStatus = ($totalPaid <= 0) ? 'refunded' : 'partially_refunded';
        } else {
            $balanceDue = max(0.0, $netAmount - $totalPaid);

            // Determine Payment Status
            if ($totalPaid <= 0) {
                $paymentStatus = 'unpaid';
            } elseif ($totalPaid >= $netAmount && $netAmount > 0) {
                $paymentStatus = $totalPaid > $netAmount ? 'overpaid' : 'paid';
            } else {
                $paymentStatus = 'partially_paid';
            }
        }

        $this->net_amount = $netAmount;
        $this->total_paid = $totalPaid;
        $this->balance_due = $balanceDue;
        $this->payment_status = $paymentStatus;

        $this->saveQuietly();
    }

    /**
     * Generate unique sequential deal number (format: DEAL-YYYY-XXXX)
     */
    public static function generateDealNumber(): string
    {
        $year = Carbon::now()->format('Y');
        $prefix = "DEAL-{$year}-";

        $maxSeq = 0;
        $existingNumbers = self::withTrashed()
            ->where('deal_number', 'like', "{$prefix}%")
            ->pluck('deal_number');

        foreach ($existingNumbers as $num) {
            $seq = (int) substr($num, strlen($prefix));
            if ($seq > $maxSeq) {
                $maxSeq = $seq;
            }
        }

        $nextSeq = $maxSeq + 1;
        $candidate = $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);

        while (self::withTrashed()->where('deal_number', $candidate)->exists()) {
            $nextSeq++;
            $candidate = $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}

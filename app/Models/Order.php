<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'user_id',
        'customer_name',
        'customer_phone',
        'extra_phones',
        'customer_email',
        'house_building',
        'street',
        'area',
        'city',
        'district',
        'state',
        'pin_code',
        'subtotal',
        'discount',
        'master_coupon_id',
        'coupon_code',
        'coupon_discount',
        'coupon_usage_recorded',
        'district_offer_id',
        'district_offer_snapshot',
        'district_offer_discount',
        'district_offer_accepted',
        'shipping',
        'rounding_adjustment',
        'grand_total',
        'payment_method',
        'payment_status',
        'order_status',
        'is_cancellation_disabled',
        'is_dispatched_to_courier',
        'courier_partner',
        'tracking_number',
        'dispatched_at',
        'order_source',
        'sale_date',
        'notes',
        'wa_thank_you_count',
        'wa_pending_count',
        'wa_couriered_count',
        'razorpay_fee_percent',
        'razorpay_gst_percent',
        'razorpay_base_fee',
        'razorpay_gst_fee',
        'razorpay_total_charge',
        'razorpay_net_amount',
        'reserved_until',
        'is_legacy_pending',
        'is_combo_offer',
        'combo_category_id',
    ];

    protected $appends = ['all_phones'];

    /** Turns submitted extra phone inputs into the stored comma list (blanks and duplicates of the main number dropped). */
    public static function normalizeExtraPhones($phones, ?string $primary = null): ?string
    {
        $list = collect(is_array($phones) ? $phones : explode(',', (string) $phones))
            ->map(fn ($p) => trim((string) $p))
            ->filter(fn ($p) => $p !== '' && $p !== trim((string) $primary))
            ->unique()->values();

        return $list->isEmpty() ? null : $list->implode(',');
    }

    /** Main and extra numbers for display and print, e.g. "7356044958,9877665544". */
    public function getAllPhonesAttribute(): string
    {
        return collect([$this->customer_phone])
            ->merge(explode(',', (string) $this->extra_phones))
            ->map(fn ($p) => trim((string) $p))->filter()->unique()->implode(',');
    }

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'coupon_discount' => 'decimal:2',
        'coupon_usage_recorded' => 'boolean',
        'district_offer_snapshot' => 'array',
        'district_offer_discount' => 'decimal:2',
        'district_offer_accepted' => 'boolean',
        'shipping' => 'decimal:2',
        'rounding_adjustment' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'razorpay_fee_percent' => 'decimal:2',
        'razorpay_gst_percent' => 'decimal:2',
        'razorpay_base_fee' => 'decimal:2',
        'razorpay_gst_fee' => 'decimal:2',
        'razorpay_total_charge' => 'decimal:2',
        'razorpay_net_amount' => 'decimal:2',
        'is_cancellation_disabled' => 'boolean',
        'is_dispatched_to_courier' => 'boolean',
        'is_legacy_pending' => 'boolean',
        'is_combo_offer' => 'boolean',
        'dispatched_at' => 'datetime',
        'sale_date' => 'datetime',
        'reserved_until' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (Order $order) {
            foreach (['district_offer_id', 'district_offer_snapshot', 'district_offer_discount', 'district_offer_accepted'] as $field) {
                if ($order->isDirty($field)) {
                    throw new \LogicException('The district offer saved with an order cannot be changed.');
                }
            }
        });
    }

    public function comboCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'combo_category_id');
    }

    public function scopeExcludeLegacyPending($query)
    {
        return $query->where('is_legacy_pending', false);
    }

    public function scopeLegacyPending($query)
    {
        return $query->where('is_legacy_pending', true);
    }

    /**
     * Calculate and apply Razorpay payment gateway charges.
     */
    public function calculateRazorpayCharge(?float $paymentAmount = null, ?float $feePercent = null, ?float $gstPercent = null): array
    {
        $amount = $paymentAmount ?? (float) $this->grand_total;
        $feePct = $feePercent ?? (float) \App\Models\Setting::get('razorpay_fee_percent', 2.00);
        $gstPct = $gstPercent ?? (float) \App\Models\Setting::get('razorpay_gst_percent', 18.00);

        // Razorpay Base Fee = Amount * (Fee % / 100)
        $baseFee = round($amount * ($feePct / 100), 2);
        
        // GST on Razorpay Fee = Base Fee * (GST % / 100)
        $gstFee = round($baseFee * ($gstPct / 100), 2);

        // Total Razorpay Charge = Base Fee + GST Fee
        $totalCharge = round($baseFee + $gstFee, 2);

        // Net Amount Received = Amount - Total Charge
        $netAmount = round($amount - $totalCharge, 2);

        $data = [
            'razorpay_fee_percent' => $feePct,
            'razorpay_gst_percent' => $gstPct,
            'razorpay_base_fee' => $baseFee,
            'razorpay_gst_fee' => $gstFee,
            'razorpay_total_charge' => $totalCharge,
            'razorpay_net_amount' => $netAmount,
        ];

        $this->update($data);

        if ($this->payment) {
            $this->payment->update($data);
        }

        return $data;
    }

    /**
     * Standardized recalculation of order totals and gateway charges when shipping, subtotal, or discounts change.
     */
    public function recalculateTotals(?float $newShipping = null): void
    {
        if ($newShipping !== null) {
            $this->shipping = max(0, round($newShipping, 2));
        }

        $subtotal = (float) $this->subtotal;
        $discount = (float) ($this->discount_amount ?? $this->discount ?? 0);
        $shipping = (float) $this->shipping;

        $rawGrandTotal = max(0, round($subtotal + $shipping - $discount, 2));
        $this->grand_total = (float) ceil($rawGrandTotal);
        $this->rounding_adjustment = round($this->grand_total - $rawGrandTotal, 2);
        $this->save();

        if ($this->payment_method === 'online' || $this->payment_status === 'paid' || (float) $this->razorpay_total_charge > 0) {
            $this->calculateRazorpayCharge();
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(OrderShipment::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    public function getFullAddressAttribute(): string
    {
        return "{$this->house_building}, {$this->street}, {$this->area}, {$this->city}, {$this->district}, {$this->state} - {$this->pin_code}";
    }

    public function getEffectiveDateAttribute()
    {
        $date = $this->sale_date ?? $this->created_at;
        if (!$date) {
            return \Carbon\Carbon::now('Asia/Kolkata');
        }

        $carbonDate = \Carbon\Carbon::parse($date)->setTimezone('Asia/Kolkata');

        // If sale_date has 00:00:00 time (legacy date-only entry), combine with created_at time if available
        if ($this->sale_date && $carbonDate->format('H:i:s') === '00:00:00' && $this->created_at) {
            $createdTime = \Carbon\Carbon::parse($this->created_at)->setTimezone('Asia/Kolkata');
            if ($createdTime->format('H:i:s') !== '00:00:00') {
                return $carbonDate->setTime($createdTime->hour, $createdTime->minute, $createdTime->second);
            }
        }

        return $carbonDate;
    }

    public static function generateOrderNumber(): string
    {
        $dateStr = \Carbon\Carbon::now('Asia/Kolkata')->format('Ymd');
        $prefix = "QW-{$dateStr}-";
        $lastOrder = self::where('order_number', 'LIKE', "{$prefix}%")
            ->orderBy('id', 'desc')
            ->first();

        if ($lastOrder) {
            $lastNum = (int) substr($lastOrder->order_number, -5);
            $nextNum = str_pad($lastNum + 1, 5, '0', STR_PAD_LEFT);
        } else {
            $nextNum = '00001';
        }

        return $prefix . $nextNum;
    }

    public function operations(): HasMany
    {
        return $this->hasMany(OrderOperation::class, 'order_id')->orderBy('id', 'desc');
    }
}

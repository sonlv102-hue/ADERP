<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockExitItem extends Model
{
    protected $fillable = [
        'stock_exit_id', 'project_id',
        'product_id', 'order_item_id',
        'quantity', 'unit_price', 'source_cost', 'total_cost', 'cost_source',
        'avco_qty', 'avco_amount', 'counter_account_code',
        'partner_type', 'partner_id', 'posted_debit_account', 'posted_credit_account',
    ];

    protected function casts(): array
    {
        return [
            'unit_price'  => 'decimal:2',
            'source_cost' => 'decimal:2',
            'total_cost'  => 'decimal:2',
            'quantity'    => 'decimal:3',
        ];
    }

    /**
     * Thành tiền hiển thị/in: đã tính giá vốn (cost_source) → đúng giá trị hạch toán (total_cost, làm tròn như bút toán);
     * chưa xác nhận → giá vốn dự kiến (SL × unit_price).
     */
    public function bookedAmount(): float
    {
        return $this->cost_source !== null
            ? (float) round((float) $this->total_cost)
            : (float) $this->quantity * (float) $this->unit_price;
    }

    /** Đơn giá tương ứng bookedAmount(). */
    public function bookedUnitCost(): float
    {
        $qty = (float) $this->quantity;

        return $this->cost_source !== null ? ($qty > 0 ? (float) $this->total_cost / $qty : 0.0) : (float) $this->unit_price;
    }

    public function stockExit(): BelongsTo
    {
        return $this->belongsTo(StockExit::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(\App\Models\OrderItem::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lotAllocations(): HasMany
    {
        return $this->hasMany(StockExitItemLotAllocation::class);
    }

    public function serials(): HasMany
    {
        return $this->hasMany(ProductSerial::class);
    }
}

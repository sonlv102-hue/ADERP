<?php

namespace App\Models;

use App\Enums\ItemUsageType;
use App\Enums\StockExitStatus;
use App\Models\Concerns\GeneratesCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class StockExit extends Model
{
    use GeneratesCode, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['code', 'status', 'warehouse_id', 'exit_date', 'reason'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected static string $codePrefix = 'XK-';
    protected static int    $codePad    = 4;

    protected $fillable = [
        'code', 'warehouse_id', 'to_warehouse_id', 'customer_id', 'order_id', 'purchase_order_id', 'created_by',
        'exit_date', 'posting_date', 'reason', 'status', 'notes',
        'item_usage_type', 'project_id',
        'issue_purpose', 'cost_account', 'inventory_account',
    ];

    protected function casts(): array
    {
        return [
            'status'          => StockExitStatus::class,
            'item_usage_type' => ItemUsageType::class,
            'exit_date'       => 'date',
            'posting_date'    => 'date',
        ];
    }

    /** Mục đích do kế toán tự chọn TK Nợ (chung cho phiếu, tùy chỉnh theo dòng). */
    public const MANUAL_ACCOUNT_PURPOSES = ['other', 'internal_use'];

    /** Mục đích được thu hồi về nháp để sửa (không gắn đơn bán / dự án / điều chuyển). */
    public const RECALLABLE_PURPOSES = ['other', 'internal_use', 'selling_expense', 'admin_expense'];

    /** Ngày hạch toán (bút toán + khóa kỳ kế toán); dữ liệu cũ chưa có → ngày chứng từ. */
    public function postingDate(): \Illuminate\Support\Carbon
    {
        return $this->posting_date ?? $this->exit_date;
    }

    public function usesManualAccount(): bool
    {
        return in_array($this->issue_purpose, self::MANUAL_ACCOUNT_PURPOSES, true);
    }

    public function isRecallable(): bool
    {
        return in_array($this->issue_purpose, self::RECALLABLE_PURPOSES, true) && $this->order_id === null;
    }

    /** @deprecated Dùng nextCode() thay thế — an toàn hơn với concurrent requests */
    /**
     * V7-A: phiếu đã từng xác nhận (có biến động kho — biến động chỉ bị void, không bao giờ xóa —
     * hoặc có bút toán) → không được xóa vật lý; chỉ giữ ở trạng thái Hủy để bảo toàn lịch sử.
     */
    public function wasEverConfirmed(): bool
    {
        return StockMovement::where('source_type', static::class)->where('source_id', $this->id)->exists()
            || JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $this->id)->exists();
    }

    public static function generateCode(): string
    {
        return static::nextCode();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(\App\Models\PurchaseOrder::class);
    }

    /** Tất cả đơn mua liên kết (multi-PO cho project_cost) */
    public function purchaseOrders(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Models\PurchaseOrder::class,
            'stock_exit_purchase_orders',
            'stock_exit_id',
            'purchase_order_id'
        )->withTimestamps();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockExitItem::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'source_id')
            ->where('source_type', self::class);
    }

    public function lotAllocations(): HasMany
    {
        return $this->hasMany(StockExitItemLotAllocation::class);
    }
}

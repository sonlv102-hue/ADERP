<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class JournalEntry extends Model
{
    use LogsActivity;

    /**
     * Trạng thái được tính vào sổ/báo cáo: bút toán gốc đã đảo ('reversed') VẪN tính, cùng với bút toán đảo ('posted'),
     * mỗi bút toán theo ngày hạch toán của chính nó → cặp gốc/đảo triệt tiêu. Chỉ loại 'draft' và 'voided'.
     */
    public const LEDGER_STATUSES = ['posted', 'reversed'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['code', 'entry_date', 'description', 'status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
    protected $fillable = [
        'code', 'entry_date', 'description', 'reference_type', 'reference_id',
        'status', 'is_auto', 'reversed_by_id', 'created_by', 'posted_at', 'notes',
        'source_type', 'fiscal_period', 'exclude_from_period_movement',
        'voided_at', 'voided_by', 'void_reason', 'period_close_batch_id',
        'edited_by_user', 'edit_reason', 'original_lines',
        'supplier_id', 'purchase_contract_id', 'purchase_order_id', 'supplier_prepayment_id',
        'first_posted_at',
    ];

    protected static function booted(): void
    {
        // V7-A: dấu "đã từng ghi sổ" không bị xóa khi unpost → chặn xóa vật lý bút toán đã từng posted
        static::saving(function (JournalEntry $je) {
            if ($je->status === 'posted' && $je->first_posted_at === null) {
                $je->first_posted_at = $je->posted_at ?? now();
            }
        });

        // V7-A: mã BT- đã phát hành không bao giờ cấp lại (mã cố định như SDDK không quản lý ở đây)
        static::created(function (JournalEntry $je) {
            if (str_starts_with((string) $je->code, 'BT-')) {
                \App\Services\DocumentCodeRegistry::register('BT-', $je->code, $je->id);
            }
        });
    }

    /** Bút toán đã từng được ghi sổ (kể cả đã thu hồi về nháp sau đó). */
    public function wasEverPosted(): bool
    {
        return $this->first_posted_at !== null || $this->status === 'posted';
    }

    protected $casts = [
        'entry_date'                   => 'date',
        'posted_at'                    => 'datetime',
        'first_posted_at'              => 'datetime',
        'voided_at'                    => 'datetime',
        'is_auto'                      => 'boolean',
        'exclude_from_period_movement' => 'boolean',
        'edited_by_user'               => 'boolean',
        'original_lines'               => 'array',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class)->orderBy('sort_order');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseContract(): BelongsTo
    {
        return $this->belongsTo(PurchaseContract::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function supplierPrepayment(): BelongsTo
    {
        return $this->belongsTo(SupplierOpeningAdvance::class, 'supplier_prepayment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversed_by_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function periodCloseBatch(): BelongsTo
    {
        return $this->belongsTo(PeriodCloseBatch::class);
    }

    public function totalDebit(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function totalCredit(): float
    {
        return (float) $this->lines->sum('credit');
    }

    public function isBalanced(): bool
    {
        return abs($this->totalDebit() - $this->totalCredit()) < 1;
    }

    public function statusLabel(): string
    {
        return match($this->status) {
            'draft'    => 'Nháp',
            'posted'   => 'Đã hạch toán',
            'reversed' => 'Đã đảo',
            'voided'   => 'Đã hủy',
            default    => $this->status,
        };
    }

    public function statusColor(): string
    {
        return match($this->status) {
            'draft'    => 'gray',
            'posted'   => 'green',
            'reversed' => 'red',
            'voided'   => 'slate',
            default    => 'gray',
        };
    }

    /** Cấp mã BT- mới (tiêu số, an toàn đồng thời, không bao giờ cấp lại mã đã phát hành). */
    public static function generateCode(): string
    {
        return \App\Services\DocumentCodeRegistry::next('BT-' . now()->year);
    }

    /** Mã BT- gợi ý để hiển thị trên form (không tiêu số). */
    public static function previewCode(): string
    {
        return \App\Services\DocumentCodeRegistry::preview('BT-' . now()->year);
    }
}

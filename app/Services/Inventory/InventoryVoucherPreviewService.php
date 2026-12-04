<?php

namespace App\Services\Inventory;

use App\Models\AccountCode;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Project;
use App\Models\StockEntry;
use App\Models\StockEntryItem;
use App\Models\StockExit;
use App\Models\StockExitItem;
use App\Models\Supplier;
use App\Services\AccountingService;
use App\Services\AccountingSettings;
use App\Services\AvcoService;
use Illuminate\Support\Carbon;

/**
 * Xem trước bút toán + biến động tồn kho của phiếu nhập thủ công / phiếu xuất TRƯỚC khi lưu/xác nhận.
 * Chỉ đọc — không ghi DB. Dòng bút toán dựng bằng InventoryJournalLines (cùng logic ghi sổ).
 * Giá vốn xuất là ƯỚC TÍNH theo AVCO hiện hành; giá vốn thực tế chốt tại thời điểm xác nhận.
 */
class InventoryVoucherPreviewService
{
    private array $warnings = [];

    public function __construct(private InventoryJournalLines $builder, private AccountingService $accounting) {}

    public function entry(array $d): array
    {
        $kind = $d['kind'] ?? 'other';
        $credit = match ($kind) {
            'purchase'       => $this->supplierPayable($d['supplier_id'] ?? null),
            'project_return' => AccountingSettings::get('project_wip_account', '154'),
            default          => $d['credit_account_code'] ?? null,
        };
        $entry = new StockEntry([
            'code' => $d['code'] ?? 'NK-(mới)', 'warehouse_id' => $d['warehouse_id'] ?? null, 'credit_account_code' => $credit ?: '?',
            'supplier_id' => $kind === 'purchase' ? ($d['supplier_id'] ?? null) : null,
            'project_id' => $kind === 'project_return' ? ($d['project_id'] ?? null) : null,
            'entry_date' => $d['entry_date'] ?? now()->toDateString(), 'posting_date' => $d['posting_date'] ?? null,
        ]);
        if ($kind === 'other') {
            $this->accountWarning($credit, 'TK Có chung', ['direction' => 'entry']);
        }

        $items = collect($d['items'] ?? [])->filter(fn ($i) => ! empty($i['product_id']))->values()->map(function ($i, $n) use ($kind) {
            $item = new StockEntryItem([
                'product_id' => $i['product_id'], 'quantity' => (int) ($i['quantity'] ?? 0), 'unit_price' => (float) ($i['unit_price'] ?? 0),
                'tax_rate' => $kind === 'project_return' ? 0 : (float) ($i['tax_rate'] ?? 0),
                'tax_amount' => $kind !== 'project_return' && isset($i['tax_amount']) && $i['tax_amount'] !== '' ? (float) $i['tax_amount'] : null,
                'counter_account_code' => $kind === 'other' ? ($i['counter_account_code'] ?? null) : null,
                'partner_type' => $kind === 'other' ? ($i['partner_type'] ?? null) : null,
                'partner_id' => $kind === 'other' ? ($i['partner_id'] ?? null) : null,
            ]);
            $item->setRelation('product', Product::find($i['product_id']));
            if ($item->counter_account_code) {
                $this->accountWarning($item->counter_account_code, 'TK dòng ' . ($n + 1), ['direction' => 'entry']);
            }
            return $item;
        });
        $entry->setRelation('items', $items);

        $this->periodWarnings($entry->entry_date, $entry->postingDate());
        $journal = $this->journal(fn () => $this->builder->entry($entry), 'Nhập kho hàng hóa ' . $entry->code, $entry->postingDate());

        $movements = [];
        $running = [];
        foreach ($items as $item) {
            $qty = (float) $item->quantity;
            $value = round($qty * (float) $item->unit_price);
            $movements[] = $this->movementRow($item->product, (int) $entry->warehouse_id, $qty, (float) $item->unit_price, $value, $running);
        }

        return $this->result($journal, $movements);
    }

    public function exit(array $d): array
    {
        $purpose = $d['issue_purpose'] ?? null;
        $manual = in_array($purpose, StockExit::MANUAL_ACCOUNT_PURPOSES, true);
        $exit = new StockExit([
            'code' => $d['code'] ?? 'XK-(mới)', 'warehouse_id' => $d['warehouse_id'] ?? null, 'issue_purpose' => $purpose,
            'item_usage_type' => $d['item_usage_type'] ?? 'commercial', 'customer_id' => $d['customer_id'] ?? null,
            'project_id' => $d['project_id'] ?? null, 'cost_account' => $manual ? ($d['cost_account'] ?? null) : null,
            'exit_date' => $d['exit_date'] ?? now()->toDateString(), 'posting_date' => $d['posting_date'] ?? null,
        ]);
        $ctx = ['direction' => 'exit', 'customer_id' => $exit->customer_id, 'project_id' => $manual ? $exit->project_id : null];
        if ($manual) {
            // Cùng quy tắc với StockExitManualFields (lúc lưu): TK chung 131 đủ khi mọi dòng dùng TK chung đã chọn khách hàng
            $headerLines = array_filter($d['items'] ?? [], fn ($i) => ! empty($i['product_id']) && empty($i['counter_account_code']));
            $headerHasCustomer = $headerLines && ! array_filter($headerLines, fn ($i) => ($i['partner_type'] ?? null) !== 'customer' || empty($i['partner_id']));
            $this->accountWarning($exit->cost_account, 'TK Nợ chung', $ctx + ['has_customer' => $headerHasCustomer]);
        }
        if ($purpose === 'project_cost') {
            $this->warnings[] = 'Xuất dự án: giá vốn thực tế lấy theo lô FIFO của dự án trước, phần thiếu mới theo AVCO — số xem trước ước tính theo AVCO.';
        }

        $items = collect($d['items'] ?? [])->filter(fn ($i) => ! empty($i['product_id']))->values()->map(function ($i, $n) use ($manual, $ctx) {
            $item = new StockExitItem(['product_id' => $i['product_id'], 'quantity' => (int) ($i['quantity'] ?? 0),
                'counter_account_code' => $manual ? ($i['counter_account_code'] ?? null) : null,
                'partner_type' => $manual ? ($i['partner_type'] ?? null) : null, 'partner_id' => $manual ? ($i['partner_id'] ?? null) : null]);
            $item->setRelation('product', Product::find($i['product_id']));
            if ($item->counter_account_code) {
                $this->accountWarning($item->counter_account_code, 'TK dòng ' . ($n + 1),
                    $ctx + ['has_customer' => $item->partner_type === 'customer' && $item->partner_id]);
            }
            return $item;
        });
        $exit->setRelation('items', $items);
        $this->periodWarnings($exit->exit_date, $exit->postingDate());

        // Giá vốn ước tính theo AVCO hiện hành (cộng dồn khi nhiều dòng cùng sản phẩm)
        $costs = [];
        $movements = [];
        $running = [];
        foreach ($items as $k => $item) {
            $qty = (float) $item->quantity;
            $bal = $running[$item->product_id] ?? $this->balance((int) $item->product_id, (int) $exit->warehouse_id);
            $avg = $bal['avg']; // AvcoService::recordExit dùng avg_cost đã lưu, giá trị xuất = avg × SL
            $value = round($avg * $qty);
            $this->exitStockWarnings($item->product, $bal, $qty, $avg * $qty);
            $costs[$k] = $value;
            $movements[] = $this->movementRow($item->product, (int) $exit->warehouse_id, -$qty, $avg, -$value, $running);
        }

        $journal = $purpose === 'project_transfer'
            ? ['lines' => [], 'note' => 'Điều chuyển sang kho dự án không tạo bút toán.']
            : $this->journal(function () use ($exit, $items, $costs) {
                return $this->builder->exit($exit, fn ($item) => $costs[$items->search($item, true)] ?? 0);
            }, $this->builder->exitDescription($exit, $this->builder->isProjectScopedExit($exit)), $exit->postingDate());

        return $this->result($journal, $movements);
    }

    /** TK Nợ/Có theo từng dòng của phiếu xuất CHƯA LƯU (form) — cùng logic dựng bút toán. */
    public function exitLineAccounts(array $d): array
    {
        $purpose = $d['issue_purpose'] ?? null;
        $manual = in_array($purpose, StockExit::MANUAL_ACCOUNT_PURPOSES, true);
        $exit = new StockExit(['issue_purpose' => $purpose, 'item_usage_type' => $d['item_usage_type'] ?? 'commercial',
            'cost_account' => $manual ? ($d['cost_account'] ?? null) : null, 'warehouse_id' => $d['warehouse_id'] ?? null]);
        $exit->setRelation('items', collect($d['items'] ?? [])->map(fn ($i) => new StockExitItem([
            'product_id' => $i['product_id'] ?? null, 'counter_account_code' => $manual ? ($i['counter_account_code'] ?? null) : null,
        ])));

        return app(StockExitLineAccounts::class)->forExit($exit);
    }

    private function journal(callable $build, string $description, $date): array
    {
        try {
            $lines = $build()['lines'];
        } catch (\RuntimeException $e) {
            $this->warnings[] = $e->getMessage();
            $lines = [];
        }
        $names = AccountCode::whereIn('code', array_column($lines, 'account'))->pluck('name', 'code');
        $projects = Project::whereIn('id', array_filter(array_column($lines, 'project_id')))->pluck('code', 'id');
        $rows = array_map(fn ($l) => [
            'account' => $l['account'], 'account_name' => $names[$l['account']] ?? null,
            'debit' => (int) $l['debit'], 'credit' => (int) $l['credit'], 'description' => $l['description'] ?? '',
            'project' => isset($l['project_id']) ? ($projects[$l['project_id']] ?? null) : null,
            'partner' => isset($l['partner_type']) ? $l['partner_type'] . ' #' . $l['partner_id'] : null,
        ], $lines);
        $dr = array_sum(array_column($rows, 'debit'));
        $cr = array_sum(array_column($rows, 'credit'));

        return ['date' => Carbon::parse($date)->format('d/m/Y'), 'description' => $description, 'lines' => $rows,
            'total_debit' => $dr, 'total_credit' => $cr, 'balanced' => $dr === $cr];
    }

    private function balance(int $productId, int $warehouseId): array
    {
        $b = InventoryBalance::where('product_id', $productId)->where('warehouse_id', $warehouseId)->first();

        return ['qty' => (float) ($b->qty_on_hand ?? 0), 'value' => (float) ($b->value_on_hand ?? 0),
            'avg' => (float) ($b->avg_cost ?? 0), 'exists' => $b !== null];
    }

    private function movementRow(?Product $product, int $warehouseId, float $qty, float $unitCost, float $value, array &$running): array
    {
        $pid = $product?->id;
        $before = $running[$pid] ?? $this->balance((int) $pid, $warehouseId);
        $after = ['qty' => $before['qty'] + $qty, 'value' => max(0, $before['value'] + $value), 'avg' => $before['avg'], 'exists' => true];
        if ($after['qty'] <= 0) {
            $after['value'] = 0;
        }
        $running[$pid] = $after;

        return ['product' => $product ? "{$product->code} - {$product->name}" : '?', 'quantity' => $qty, 'unit_cost' => round($unitCost, 2),
            'value' => $value, 'qty_before' => $before['qty'], 'value_before' => round($before['value']),
            'qty_after' => $after['qty'], 'value_after' => round($after['value'])];
    }

    private function exitStockWarnings(?Product $product, array $bal, float $qty, float $exitValue): void
    {
        $code = $product?->code ?? '?';
        if (! $bal['exists']) {
            $this->warnings[] = "[{$code}] chưa có số dư tồn kho AVCO tại kho này.";
        } elseif ($qty - $bal['qty'] > 0.0005) {
            $this->warnings[] = "[{$code}] không đủ tồn: hiện có {$bal['qty']}, cần {$qty}.";
        } elseif ($bal['avg'] <= 0 && ! $product?->allow_zero_cost) {
            $this->warnings[] = "[{$code}] đơn giá bình quân = 0 — xác nhận sẽ bị chặn.";
        } elseif ($qty >= $bal['qty'] && abs($bal['value'] - $exitValue) > AvcoService::ROUNDING_TOLERANCE) {
            $this->warnings[] = "[{$code}] xuất hết tồn sẽ để lại chênh lệch giá trị " . number_format($bal['value'] - $exitValue, 0, ',', '.')
                . 'đ — xác nhận sẽ bị chặn, cần kế toán đối chiếu tồn kho.';
        }
    }

    private function accountWarning(?string $code, string $label, array $ctx): void
    {
        if ($msg = CounterAccountRules::error($code, $ctx)) {
            $this->warnings[] = "{$label}: {$msg}";
        }
    }

    private function periodWarnings($docDate, $postingDate): void
    {
        foreach (array_unique([Carbon::parse($docDate)->toDateString(), Carbon::parse($postingDate)->toDateString()]) as $date) {
            try {
                $this->accounting->assertPeriodOpen(Carbon::parse($date));
            } catch (\RuntimeException $e) {
                $this->warnings[] = 'Ngày ' . Carbon::parse($date)->format('d/m/Y') . ': ' . $e->getMessage();
            }
        }
        if (Carbon::parse($docDate)->format('Y-m') !== Carbon::parse($postingDate)->format('Y-m')) {
            $this->warnings[] = 'Ngày hạch toán khác tháng với ngày chứng từ — sổ kho và sổ cái sẽ ghi nhận ở hai kỳ khác nhau.';
        }
    }

    private function supplierPayable($supplierId): ?string
    {
        try {
            return $supplierId ? Supplier::findOrFail($supplierId)->getPayableAccount() : null;
        } catch (\RuntimeException $e) {
            $this->warnings[] = $e->getMessage();
            return null;
        }
    }

    private function result(array $journal, array $movements): array
    {
        return ['journal' => $journal, 'movements' => $movements, 'warnings' => array_values(array_unique($this->warnings))];
    }
}

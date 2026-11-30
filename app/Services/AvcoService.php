<?php

namespace App\Services;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockEntryItem;
use App\Models\StockMovement;
use RuntimeException;

class AvcoService
{
    /** Chênh lệch giá trị tồn (đ) được coi là sai số làm tròn khi tồn kho về 0. */
    public const ROUNDING_TOLERANCE = 1.0;

    public function getBalance(int $productId, int $warehouseId): ?InventoryBalance
    {
        return InventoryBalance::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->first();
    }

    /**
     * Record a non-project stock entry and update AVCO balance.
     * Must be called inside an existing DB transaction (uses lockForUpdate).
     *
     * AVCO formula: new_avg = (old_value + qty * unitCost) / (old_qty + qty)
     */
    public function recordEntry(
        int $productId,
        int $warehouseId,
        float $qty,
        float $unitCostExclVat,
        ?int $movementId = null,
    ): void {
        $inValue = $qty * $unitCostExclVat;
        $balance = InventoryBalance::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        if ($balance) {
            $newQty   = (float) $balance->qty_on_hand + $qty;
            $newValue = (float) $balance->value_on_hand + $inValue;
            $newAvg   = $newQty > 0 ? $newValue / $newQty : $unitCostExclVat;

            $balance->update([
                'qty_on_hand'      => $newQty,
                'value_on_hand'    => $newValue,
                'avg_cost'         => $newAvg,
                'last_movement_id' => $movementId,
            ]);
        } else {
            InventoryBalance::create([
                'product_id'       => $productId,
                'warehouse_id'     => $warehouseId,
                'qty_on_hand'      => $qty,
                'value_on_hand'    => $inValue,
                'avg_cost'         => $unitCostExclVat,
                'last_movement_id' => $movementId,
                'initialized_from' => 'entry',
                'initialized_at'   => now(),
            ]);
        }
    }

    /**
     * Record a non-project stock exit and update AVCO balance.
     * Throws if no balance exists or avg_cost is 0.
     * Must be called inside an existing DB transaction (uses lockForUpdate).
     *
     * @return float Current avg_cost snapshot for COGS calculation
     */
    public function recordExit(int $productId, int $warehouseId, float $qty): float
    {
        $balance = InventoryBalance::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        if ($balance === null) {
            // Thử auto-seed từ lịch sử nhập kho (an toàn khi chưa có exits nào)
            $balance = $this->seedBalanceFromEntries($productId, $warehouseId);
            if ($balance === null) {
                throw new RuntimeException(
                    "Chưa có số dư tồn kho AVCO cho sản phẩm ID {$productId} / kho ID {$warehouseId}. " .
                    "Vui lòng vào Kho → Tồn kho đầu kỳ để nhập số dư ban đầu."
                );
            }
        }

        if ((float) $balance->avg_cost <= 0 && ! Product::where('id', $productId)->value('allow_zero_cost')) {
            throw new RuntimeException(
                "Đơn giá bình quân = 0 cho sản phẩm ID {$productId}. Kiểm tra lại dữ liệu nhập kho, " .
                "hoặc nếu đây là hàng tặng/không tính giá vốn, bật \"Cho phép giá vốn = 0\" ở Sản phẩm."
            );
        }

        // Không cho phép trừ quá tồn AVCO: trước đây max(0, …) âm thầm nuốt phần thiếu,
        // khiến recall/cancel phiếu nhập sau khi hàng đã xuất làm phình tồn ảo (A2).
        $onHand = (float) $balance->qty_on_hand;
        if ($qty - $onHand > 0.0005) {
            $code = Product::where('id', $productId)->value('code') ?? "ID {$productId}";
            throw new RuntimeException(
                "Không đủ tồn kho AVCO cho sản phẩm [{$code}] tại kho ID {$warehouseId}. Hiện có: {$onHand}, cần: {$qty}."
            );
        }

        $avgCost   = (float) $balance->avg_cost;
        $exitValue = $avgCost * $qty;
        $newQty    = round($onHand - $qty, 3);

        // V7-A: xuất hết hàng mà còn giá trị dư vượt sai số làm tròn → chặn, không âm thầm xóa giá trị.
        $residual = (float) $balance->value_on_hand - $exitValue;
        if ($newQty <= 0 && abs($residual) > self::ROUNDING_TOLERANCE) {
            $code = Product::where('id', $productId)->value('code') ?? "ID {$productId}";
            throw new RuntimeException(
                "Xuất hết tồn sản phẩm [{$code}] tại kho ID {$warehouseId} sẽ để lại chênh lệch giá trị " .
                number_format($residual, 0, ',', '.') . 'đ (giá trị tồn ' . number_format((float) $balance->value_on_hand, 0, ',', '.') .
                'đ, giá trị xuất ' . number_format($exitValue, 0, ',', '.') . 'đ). Cần kế toán đối chiếu và điều chỉnh tồn kho trước khi xuất.'
            );
        }

        $balance->update([
            'qty_on_hand'   => $newQty,
            // Hết hàng → giá trị về 0 (tránh dư số lẻ do làm tròn); còn hàng → chặn âm do làm tròn
            'value_on_hand' => $newQty <= 0 ? 0 : max(0, (float) $balance->value_on_hand - $exitValue),
            // avg_cost giữ nguyên khi xuất; chỉ thay đổi khi có nhập mới
        ]);

        return $avgCost;
    }

    /**
     * Đảo một giao dịch nhập (hủy/thu hồi phiếu nhập, trả NCC theo giá nhập gốc) đúng giá trị gốc
     * thay vì giá bình quân hiện tại (A3) — đối xứng với JE đảo (Có 156 theo giá nhập).
     * Gọi sau khi đã chắc chắn không có giao dịch xuất phụ thuộc. Phải gọi trong transaction.
     */
    public function reverseEntry(int $productId, int $warehouseId, float $qty, float $unitCost): void
    {
        $balance = InventoryBalance::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();
        $code = fn () => Product::where('id', $productId)->value('code') ?? "ID {$productId}";

        $onHand = (float) ($balance?->qty_on_hand ?? 0);
        if ($balance === null || $qty - $onHand > 0.0005) {
            throw new RuntimeException(
                "Không đủ tồn kho AVCO để đảo phiếu nhập cho sản phẩm [{$code()}] tại kho ID {$warehouseId}. Hiện có: {$onHand}, cần: {$qty}."
            );
        }

        $newQty   = round($onHand - $qty, 3);
        $newValue = round((float) $balance->value_on_hand - $qty * $unitCost, 2);

        // V7-A (L2): hết hàng nhưng còn chênh lệch giá trị (hàng đã xuất theo giá bình quân khác giá nhập gốc)
        // → trước đây phần chênh lệch bị xóa âm thầm. Nay chặn để kế toán xử lý, chỉ bỏ qua sai số làm tròn.
        if ($newQty <= 0 && abs($newValue) > self::ROUNDING_TOLERANCE) {
            throw new RuntimeException(
                "Không thể đảo phiếu nhập cho sản phẩm [{$code()}] tại kho ID {$warehouseId}: sau khi đảo, tồn kho về 0 " .
                'nhưng còn chênh lệch giá trị ' . number_format($newValue, 0, ',', '.') . 'đ ' .
                '(hàng của phiếu đã được xuất theo giá bình quân khác giá nhập gốc). ' .
                'Hệ thống không tự xóa khoản chênh lệch này — vui lòng liên hệ kế toán để điều chỉnh giá vốn trước.'
            );
        }

        if ($newQty > 0 && $newValue < -0.5) {
            throw new RuntimeException(
                "Đảo phiếu nhập theo giá gốc làm giá trị tồn AVCO của [{$code()}] âm ({$newValue}). " .
                'Dữ liệu giá trị tồn cần được rà soát (inventory:audit --scope=full) trước khi đảo.'
            );
        }

        $balance->update([
            'qty_on_hand'   => $newQty,
            'value_on_hand' => $newQty <= 0 ? 0 : max(0, $newValue),
            'avg_cost'      => $newQty > 0 ? max(0, $newValue) / $newQty : $balance->avg_cost,
        ]);
    }

    /**
     * Rebuild (upsert) inventory_balance from confirmed stock_entry_items.
     * Used by reconcile command to fix AVCO rows that are missing or have wrong qty.
     * avg_cost = weighted average of unit_price across all confirmed entries.
     * qty_on_hand = SUM(active movements, non-project).
     * Returns null if no entry data with positive cost found.
     */
    public function rebuildFromEntries(int $productId, int $warehouseId): ?InventoryBalance
    {
        $entryData = StockEntryItem::join('stock_entries', 'stock_entries.id', '=', 'stock_entry_items.stock_entry_id')
            ->where('stock_entries.warehouse_id', $warehouseId)
            ->where('stock_entry_items.product_id', $productId)
            ->where('stock_entries.status', 'confirmed')
            ->selectRaw(
                'SUM(stock_entry_items.quantity * stock_entry_items.unit_price) / NULLIF(SUM(stock_entry_items.quantity), 0) AS avg_cost'
            )
            ->first();

        if (! $entryData || ! $entryData->avg_cost || (float) $entryData->avg_cost <= 0) {
            return null;
        }

        $currentQty = (float) StockMovement::active()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->whereNull('project_id')
            ->sum('quantity');

        $avgCost   = round((float) $entryData->avg_cost, 2);
        $qtyOnHand = max(0.0, $currentQty);
        $lastMov   = StockMovement::active()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->latest('id')
            ->value('id');

        return InventoryBalance::updateOrCreate(
            ['product_id' => $productId, 'warehouse_id' => $warehouseId],
            [
                'qty_on_hand'      => $qtyOnHand,
                'value_on_hand'    => round($qtyOnHand * $avgCost, 2),
                'avg_cost'         => $avgCost,
                'last_movement_id' => $lastMov,
                'initialized_from' => 'reconcile_rebuild',
                'initialized_at'   => now(),
            ]
        );
    }

    /**
     * Auto-seed inventory_balances from confirmed stock_entry_items.
     * Called when recordExit finds no existing balance (e.g., AVCO module was added after entries).
     * Safe only when no prior exits exist for this product+warehouse (caller must ensure this).
     */
    private function seedBalanceFromEntries(int $productId, int $warehouseId): ?InventoryBalance
    {
        $entryData = StockEntryItem::join('stock_entries', 'stock_entries.id', '=', 'stock_entry_items.stock_entry_id')
            ->where('stock_entries.warehouse_id', $warehouseId)
            ->where('stock_entry_items.product_id', $productId)
            ->where('stock_entries.status', 'confirmed')
            ->selectRaw(
                'SUM(stock_entry_items.quantity * stock_entry_items.unit_price) / NULLIF(SUM(stock_entry_items.quantity), 0) AS avg_cost'
            )
            ->first();

        if (! $entryData || ! $entryData->avg_cost || (float) $entryData->avg_cost <= 0) {
            return null;
        }

        $currentQty = (float) StockMovement::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->whereNull('project_id')
            ->sum('quantity');

        $avgCost   = round((float) $entryData->avg_cost, 2);
        $qtyOnHand = max(0.0, $currentQty);

        return InventoryBalance::create([
            'product_id'       => $productId,
            'warehouse_id'     => $warehouseId,
            'qty_on_hand'      => $qtyOnHand,
            'value_on_hand'    => round($qtyOnHand * $avgCost, 2),
            'avg_cost'         => $avgCost,
            'initialized_from' => 'auto_from_entries',
            'initialized_at'   => now(),
        ]);
    }

    /**
     * Initialize or reset AVCO balance from an opening balance entry.
     * Used by InventoryOpeningBalanceController when submitting opening stock.
     */
    public function initializeFromOpeningBalance(
        int $productId,
        int $warehouseId,
        float $qty,
        float $unitCost,
    ): void {
        InventoryBalance::updateOrCreate(
            [
                'product_id'   => $productId,
                'warehouse_id' => $warehouseId,
            ],
            [
                'qty_on_hand'      => $qty,
                'value_on_hand'    => round($qty * $unitCost, 2),
                'avg_cost'         => $unitCost,
                'initialized_from' => 'opening_balance',
                'initialized_at'   => now(),
            ]
        );
    }
}

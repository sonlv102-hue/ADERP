<?php

namespace App\Services\Inventory;

use App\Models\InventoryBalance;
use App\Models\ProjectInventoryLot;
use App\Models\StockEntryItem;

/**
 * Giá vốn DỰ KIẾN của dòng phiếu xuất (lưu vào stock_exit_items.unit_price khi lưu nháp).
 * Backend tự tính — KHÔNG tin đơn giá client gửi lên. Giá trị hạch toán thật vẫn chốt khi xác nhận
 * (StockService::confirmExit → total_cost); hàm này chỉ ước tính theo cùng thứ tự nguồn:
 *  - Xuất dự án (project_cost + project_id): lô FIFO của dự án trước, phần thiếu theo AVCO kho.
 *  - Còn lại: AVCO kho (inventory_balances.avg_cost); chưa có AVCO → bình quân phiếu nhập đã xác nhận.
 */
class StockExitExpectedCost
{
    /** @var array<string, float> */
    private array $avg = [];

    public function unitCost(int $productId, int $warehouseId, float $qty, ?string $purpose, ?int $projectId): float
    {
        if ($purpose === 'project_cost' && $projectId && $qty > 0) {
            $lots = ProjectInventoryLot::where('project_id', $projectId)->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)->where('status', 'active')
                ->whereRaw('issued_qty < received_qty')->orderBy('received_at')->get();
            if ($lots->isNotEmpty()) {
                $remaining = $qty;
                $total = 0.0;
                foreach ($lots as $lot) {
                    $take = min($remaining, (float) $lot->received_qty - (float) $lot->issued_qty);
                    $total += $take * (float) $lot->unit_cost;
                    $remaining -= $take;
                    if ($remaining <= 0) {
                        break;
                    }
                }
                $total += max(0, $remaining) * $this->avco($productId, $warehouseId);

                return round($total / $qty, 2);
            }
        }

        return round($this->avco($productId, $warehouseId), 2);
    }

    private function avco(int $productId, int $warehouseId): float
    {
        return $this->avg["{$productId}-{$warehouseId}"] ??= (function () use ($productId, $warehouseId) {
            $b = InventoryBalance::where('product_id', $productId)->where('warehouse_id', $warehouseId)->value('avg_cost');
            if ($b !== null) {
                return (float) $b;
            }

            return (float) (StockEntryItem::join('stock_entries', 'stock_entries.id', '=', 'stock_entry_items.stock_entry_id')
                ->where('stock_entries.warehouse_id', $warehouseId)->where('stock_entries.status', 'confirmed')
                ->where('stock_entry_items.product_id', $productId)
                ->selectRaw('SUM(stock_entry_items.quantity * stock_entry_items.unit_price) / NULLIF(SUM(stock_entry_items.quantity), 0) AS a')
                ->value('a') ?? 0);
        })();
    }
}

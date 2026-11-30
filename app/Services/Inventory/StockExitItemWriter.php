<?php

namespace App\Services\Inventory;

use App\Models\StockExit;
use App\Models\StockExitItem;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * Ghi dòng hàng khi SỬA phiếu xuất ĐÃ TỪNG XÁC NHẬN (thu hồi về nháp) mà không mất truy vết:
 * dòng cùng sản phẩm giữ nguyên ID → movement gốc / đảo / xác nhận lại cùng trỏ một source_item_id.
 * Dòng bị bỏ: lưu snapshot vào activity log trước khi xóa. (Cùng cách làm với StockEntryItemWriter.)
 */
class StockExitItemWriter
{
    private Collection $pool;

    public function __construct(private StockExit $exit)
    {
        $this->pool = $exit->items()->orderBy('id')->get();
    }

    public function put(array $attrs): StockExitItem
    {
        $idx = $this->pool->search(fn (StockExitItem $i) => (int) $i->product_id === (int) $attrs['product_id']);
        if ($idx === false) {
            return $this->exit->items()->create($attrs);
        }
        $item = $this->pool->pull($idx);
        $item->fill($attrs);
        if ($item->isDirty()) {
            $this->log($item, 'Sửa dòng hàng #' . $item->id, [
                'old' => array_intersect_key($item->getOriginal(), $item->getDirty()), 'new' => $item->getDirty(),
            ]);
        }
        $item->save();

        return $item;
    }

    public function finish(): void
    {
        foreach ($this->pool as $item) {
            $this->log($item, 'Xóa dòng hàng #' . $item->id, ['deleted_item' => $item->getAttributes()]);
            $item->delete();
        }
        $this->pool = collect();
    }

    private function log(StockExitItem $item, string $what, array $props): void
    {
        $movementIds = StockMovement::where('source_type', StockExit::class)->where('source_id', $this->exit->id)
            ->where('source_item_id', $item->id)->orderBy('id')->pluck('id')->all();
        activity('stock_exit_item')->performedOn($this->exit)->causedBy(auth()->user())
            ->withProperties($props + ['stock_exit_item_id' => $item->id, 'movement_ids' => $movementIds])
            ->log("{$what} khi sửa phiếu {$this->exit->code}");
    }
}

<?php

namespace App\Services;

use App\Enums\ItemUsageType;
use App\Services\AccountingSettings;
use App\Enums\SerialStatus;
use App\Enums\StockEntryStatus;
use App\Enums\StockExitStatus;
use App\Jobs\NotifyLowStockJob;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Project;
use App\Models\ProjectInventoryLot;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockEntry;
use App\Models\StockEntryItem;
use App\Models\StockExit;
use App\Models\StockExitItem;
use App\Models\StockExitItemLotAllocation;
use App\Models\InventoryBalance;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Services\AvcoService;
use App\Services\Concerns\LocksDocumentStatus;
use App\Services\ProjectWipService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StockService
{
    use LocksDocumentStatus;

    public function __construct(
        private AccountingService $accounting,
        private ProjectWipService $wip,
        private AvcoService $avco,
        private OrderService $orderService,
    ) {}
    public function confirmEntry(StockEntry $entry): void
    {
        if ($entry->status !== StockEntryStatus::Draft) {
            throw new RuntimeException('Chỉ có thể xác nhận phiếu ở trạng thái nháp.');
        }

        $this->assertStockPeriodOpen($entry->entry_date, "xác nhận phiếu nhập {$entry->code}");

        // Re-validate against PO to prevent over-receipt from multiple drafts
        if ($entry->purchase_order_id) {
            $po = PurchaseOrder::with('items')->find($entry->purchase_order_id);
            if ($po) {
                $confirmedIds = StockEntry::where('purchase_order_id', $po->id)
                    ->where('status', StockEntryStatus::Confirmed)
                    ->pluck('id');
                $confirmedQtys = StockEntryItem::whereIn('stock_entry_id', $confirmedIds)
                    ->selectRaw('product_id, SUM(quantity) as total')
                    ->groupBy('product_id')
                    ->pluck('total', 'product_id');

                $poItemMap = $po->items->keyBy('product_id');
                $entry->load('items.product');

                foreach ($entry->items as $item) {
                    $poItem = $poItemMap[$item->product_id] ?? null;
                    if (!$poItem) continue;
                    $alreadyConfirmed = (int) ($confirmedQtys[$item->product_id] ?? 0);
                    $total = $alreadyConfirmed + $item->quantity;
                    if ($total > $poItem->quantity) {
                        $over = $total - $poItem->quantity;
                        throw new RuntimeException(
                            "Không thể xác nhận: \"{$item->product->name}\" vượt quá số lượng đơn mua. Đã nhận: {$alreadyConfirmed}, phiếu này: {$item->quantity}, vượt quá: {$over}."
                        );
                    }
                }
            }
        }

        DB::transaction(function () use ($entry) {
            $this->lockAndAssertStatus($entry, [StockEntryStatus::Draft], 'Phiếu nhập đã được xử lý bởi thao tác khác, không thể xác nhận lại.');
            $entry->load('items.product');
            $po = $entry->purchase_order_id
                ? PurchaseOrder::find($entry->purchase_order_id)
                : null;

            foreach ($entry->items as $item) {
                // Resolve project_id: item → PO line → PO header
                $projectId = $item->project_id;
                if (!$projectId && $item->purchase_order_item_id) {
                    $poItem = PurchaseOrderItem::lockForUpdate()->find($item->purchase_order_item_id);
                    if ($poItem) {
                        $projectId = $poItem->project_id;
                        // Validate per PO line + update received_quantity
                        if ($poItem->received_quantity + $item->quantity > $poItem->quantity) {
                            throw new RuntimeException(
                                "Vượt số lượng đơn mua tại dòng \"{$item->product?->name}\": đã nhận {$poItem->received_quantity}, phiếu này {$item->quantity}, tối đa {$poItem->quantity}."
                            );
                        }
                        $poItem->increment('received_quantity', $item->quantity);
                    }
                }
                if (!$projectId) {
                    $projectId = $po?->project_id;
                }

                // unit_cost = unit_price excl VAT (business rule: unit_price IS excl VAT)
                $unitCost = (float) ($item->unit_cost ?? $item->unit_price ?? 0);

                // Persist project_id and unit_cost on item
                $item->update([
                    'project_id' => $projectId,
                    'unit_cost'  => $unitCost,
                ]);

                $movement = StockMovement::create([
                    'product_id'     => $item->product_id,
                    'warehouse_id'   => $entry->warehouse_id,
                    'type'           => 'in',
                    'quantity'       => (int) $item->quantity,
                    'source_type'    => StockEntry::class,
                    'source_id'      => $entry->id,
                    'source_item_id' => $item->id,
                    'created_by'     => auth()->id(),
                    'notes'          => "Nhập kho từ phiếu {$entry->code}",
                    'project_id'     => $projectId,
                    'unit_cost'      => $unitCost,
                    'amount'         => $unitCost * (float) $item->quantity,
                ]);

                // Cập nhật AVCO balance cho hàng không thuộc dự án
                if (!$projectId) {
                    $this->avco->recordEntry(
                        $item->product_id,
                        $entry->warehouse_id,
                        (float) $item->quantity,
                        $unitCost,
                        $movement->id,
                    );
                }

                // Tạo project inventory lot nếu hàng thuộc dự án
                if ($projectId) {
                    ProjectInventoryLot::create([
                        'project_id'             => $projectId,
                        'product_id'             => $item->product_id,
                        'warehouse_id'           => $entry->warehouse_id,
                        'stock_entry_id'         => $entry->id,
                        'stock_entry_item_id'    => $item->id,
                        'purchase_order_id'      => $entry->purchase_order_id,
                        'purchase_order_item_id' => $item->purchase_order_item_id,
                        'received_qty'           => $item->quantity,
                        'issued_qty'             => 0,
                        'unit_cost'              => $unitCost,
                        'received_at'            => $entry->entry_date ?? now(),
                        'status'                 => 'active',
                    ]);
                }
            }

            $entry->update(['status' => StockEntryStatus::Confirmed]);

            // Hạch toán nhập kho trong cùng transaction — nếu JE fail, toàn bộ rollback
            $this->postEntryJournal($entry);
        });

        Cache::forget('dashboard.stock_overview');
        Cache::forget('dashboard.stats');
    }

    public function cancelEntry(StockEntry $entry): void
    {
        if ($entry->status === StockEntryStatus::Cancelled) {
            throw new RuntimeException('Phiếu đã bị hủy trước đó.');
        }

        if ($entry->status === StockEntryStatus::Draft) {
            $itemIds = $entry->items()->pluck('id');

            // Guard: fail if any serial is already reserved on a StockExit Draft
            $reserved = ProductSerial::whereIn('stock_entry_item_id', $itemIds)
                ->whereNotNull('stock_exit_item_id')
                ->exists();
            if ($reserved) {
                throw new RuntimeException(
                    'Không thể hủy: một số serial đã được gán vào phiếu xuất kho nháp. Vui lòng hủy phiếu xuất trước.'
                );
            }

            DB::transaction(function () use ($entry, $itemIds) {
                $this->lockAndAssertStatus($entry, [StockEntryStatus::Draft], 'Phiếu nhập đã được xử lý bởi thao tác khác.');
                ProductSerial::whereIn('stock_entry_item_id', $itemIds)->delete();
                $entry->update(['status' => StockEntryStatus::Cancelled]);
            });
            return;
        }

        $this->assertStockPeriodOpen($entry->entry_date, "hủy phiếu nhập {$entry->code}");

        // Confirmed: kiểm tra không có serial nào đã rời kho
        $entry->load('items.serials');
        foreach ($entry->items as $item) {
            foreach ($item->serials as $serial) {
                if ($serial->status !== SerialStatus::InStock) {
                    throw new RuntimeException(
                        "Không thể hủy: serial [{$serial->serial_number}] đang ở trạng thái \"{$serial->status->label()}\". Chỉ hủy được khi tất cả serial còn trong kho."
                    );
                }
            }
        }

        // Guard: project inventory lots không còn allocation active (issued_qty > 0 nghĩa là exit chưa hủy)
        $hasActiveLots = ProjectInventoryLot::where('stock_entry_id', $entry->id)
            ->where('issued_qty', '>', 0)
            ->exists();
        if ($hasActiveLots) {
            throw new RuntimeException(
                'Không thể hủy: hàng hóa từ phiếu nhập này đã được phân bổ cho phiếu xuất dự án. Vui lòng hủy phiếu xuất trước.'
            );
        }

        DB::transaction(function () use ($entry) {
            $this->lockAndAssertStatus($entry, [StockEntryStatus::Confirmed], 'Phiếu nhập đã được xử lý bởi thao tác khác, không thể hủy.');
            $entry->load('items.serials'); // đọc lại dòng hàng sau khi khóa (tránh dùng dữ liệu cũ)
            $this->assertEntryReversible($entry, 'hủy');

            // Tạo movement âm để đảo ngược tồn kho (giữ audit trail)
            foreach ($entry->items as $item) {
                // Hoàn lại số lượng đã nhận trên đơn mua
                if ($item->purchase_order_item_id) {
                    $poItem = PurchaseOrderItem::lockForUpdate()->find($item->purchase_order_item_id);
                    if ($poItem) {
                        $newQty = max(0, (float)$poItem->received_quantity - (float)$item->quantity);
                        $poItem->update(['received_quantity' => $newQty]);
                    }
                }

                $cancelCost = (float) ($item->unit_cost ?? $item->unit_price ?? 0);
                StockMovement::create([
                    'product_id'     => $item->product_id,
                    'warehouse_id'   => $entry->warehouse_id,
                    'type'           => 'out',
                    'quantity'       => -(int) $item->quantity,
                    'source_type'    => StockEntry::class,
                    'source_id'      => $entry->id,
                    'source_item_id' => $item->id,
                    'created_by'     => auth()->id(),
                    'notes'          => "Hủy phiếu nhập kho {$entry->code}",
                    'project_id'     => $item->project_id,
                    'unit_cost'      => $cancelCost,
                    'amount'         => -($cancelCost * (float) $item->quantity),
                ]);

                // Đảo AVCO theo đúng giá trị nhập gốc (A3) — assertEntryReversible đã loại trừ giao dịch phụ thuộc
                if (!$item->project_id && $this->avco->getBalance($item->product_id, $entry->warehouse_id) !== null) {
                    $this->avco->reverseEntry($item->product_id, $entry->warehouse_id, (float) $item->quantity, $cancelCost);
                }
            }

            // Chuyển serial → Cancelled
            foreach ($entry->items as $item) {
                foreach ($item->serials as $serial) {
                    $serial->transition(SerialStatus::Cancelled);
                }
            }

            // Đánh dấu project inventory lots là cancelled
            ProjectInventoryLot::where('stock_entry_id', $entry->id)->update(['status' => 'cancelled']);

            $this->removeProjectReturnWip($entry); // trước reverseOrDelete: WIP tham chiếu FK tới JE
            $this->accounting->reverseOrDelete('stock_entry', $entry->id, "Hủy phiếu nhập kho {$entry->code}");
            $entry->update(['status' => StockEntryStatus::Cancelled]);
        });

        Cache::forget('dashboard.stock_overview');
        Cache::forget('dashboard.stats');
    }

    public function recallEntry(StockEntry $entry): void
    {
        if ($entry->status !== StockEntryStatus::Confirmed) {
            throw new RuntimeException('Chỉ có thể thu hồi phiếu đã xác nhận.');
        }

        $this->assertStockPeriodOpen($entry->entry_date, "thu hồi phiếu nhập {$entry->code}");

        // Kiểm tra không có serial nào đã rời kho
        $entry->load('items.serials');
        foreach ($entry->items as $item) {
            foreach ($item->serials as $serial) {
                if ($serial->status !== SerialStatus::InStock) {
                    throw new RuntimeException(
                        "Không thể thu hồi: serial [{$serial->serial_number}] đang ở trạng thái \"{$serial->status->label()}\". Chỉ thu hồi được khi tất cả serial còn trong kho."
                    );
                }
            }
        }

        DB::transaction(function () use ($entry) {
            $this->lockAndAssertStatus($entry, [StockEntryStatus::Confirmed], 'Phiếu nhập đã được xử lý bởi thao tác khác, không thể thu hồi.');
            $entry->load('items.serials'); // đọc lại dòng hàng sau khi khóa
            $this->assertEntryReversible($entry, 'thu hồi');

            // A6: lot dự án sẽ được tạo lại khi xác nhận lại → lot cũ (đã kiểm tra chưa xuất) phải ra khỏi tồn:
            // - lot chưa từng phân bổ: xóa (không mất lịch sử; không chặn sửa dòng hàng do FK RESTRICT);
            // - lot từng có phân bổ (của phiếu xuất đã hủy): giữ lại, đánh dấu cancelled để bảo toàn lịch sử FIFO.
            $lotIds = ProjectInventoryLot::where('stock_entry_id', $entry->id)->pluck('id');
            if ($lotIds->isNotEmpty()) {
                $withHistory = StockExitItemLotAllocation::whereIn('project_inventory_lot_id', $lotIds)
                    ->distinct()->pluck('project_inventory_lot_id');
                ProjectInventoryLot::whereIn('id', $withHistory)->update(['status' => 'cancelled']);
                ProjectInventoryLot::whereIn('id', $lotIds->diff($withHistory))->delete();
            }

            $this->removeProjectReturnWip($entry); // trước reverseOrDelete: WIP tham chiếu FK tới JE
            $this->accounting->reverseOrDelete('stock_entry', $entry->id, "Thu hồi phiếu nhập kho {$entry->code} để chỉnh sửa");

            // Tạo movement âm để đảo ngược tồn kho tạm thời (sẽ được tạo lại khi confirm)
            foreach ($entry->items as $item) {
                // Hoàn lại số lượng đã nhận trên đơn mua
                if ($item->purchase_order_item_id) {
                    $poItem = PurchaseOrderItem::lockForUpdate()->find($item->purchase_order_item_id);
                    if ($poItem) {
                        $newQty = max(0, (float)$poItem->received_quantity - (float)$item->quantity);
                        $poItem->update(['received_quantity' => $newQty]);
                    }
                }

                $recallCost = (float) ($item->unit_cost ?? $item->unit_price ?? 0);
                StockMovement::create([
                    'product_id'     => $item->product_id,
                    'warehouse_id'   => $entry->warehouse_id,
                    'type'           => 'out',
                    'quantity'       => -(int) $item->quantity,
                    'source_type'    => StockEntry::class,
                    'source_id'      => $entry->id,
                    'source_item_id' => $item->id,
                    'created_by'     => auth()->id(),
                    'notes'          => "Thu hồi phiếu nhập kho {$entry->code} để chỉnh sửa",
                    'project_id'     => $item->project_id,
                    'unit_cost'      => $recallCost,
                    'amount'         => -($recallCost * (float) $item->quantity),
                ]);

                // Đảo AVCO tạm thời theo đúng giá trị nhập gốc (A3); sẽ được cộng lại khi confirm lại
                if (!$item->project_id && $this->avco->getBalance($item->product_id, $entry->warehouse_id) !== null) {
                    $this->avco->reverseEntry($item->product_id, $entry->warehouse_id, (float) $item->quantity, $recallCost);
                }
            }

            // Serial giữ nguyên InStock (hàng vẫn đang trong kho vật lý)
            $entry->update(['status' => StockEntryStatus::Draft]);
        });

        Cache::forget('dashboard.stock_overview');
        Cache::forget('dashboard.stats');
    }

    /**
     * V7-A: chứng từ kho thuộc kỳ kế toán đã đóng/khóa → không cho xác nhận/hủy/thu hồi
     * (trước đây phiếu không gắn dự án vẫn được xác nhận, chỉ bút toán lỗi ngầm).
     */
    private function assertStockPeriodOpen($date, string $action): void
    {
        try {
            $this->accounting->assertPeriodOpen(Carbon::parse($date));
        } catch (\RuntimeException $e) {
            throw new RuntimeException("Không thể {$action}: " . $e->getMessage());
        }
    }

    /**
     * Chặn thu hồi/hủy phiếu nhập khi hàng của phiếu đã được xuất (A2/A6):
     * - lot dự án đã có issued_qty > 0;
     * - tồn AVCO kho chung không đủ để đảo phần không thuộc dự án.
     * Gọi trong transaction (khóa dòng inventory_balances).
     */
    private function assertEntryReversible(StockEntry $entry, string $verb): void
    {
        $issuedLot = ProjectInventoryLot::where('stock_entry_id', $entry->id)
            ->where('issued_qty', '>', 0)
            ->lockForUpdate()
            ->exists();
        if ($issuedLot) {
            throw new RuntimeException(
                "Không thể {$verb}: hàng hóa từ phiếu nhập này đã được phân bổ cho phiếu xuất dự án. Vui lòng hủy phiếu xuất trước."
            );
        }

        $needByProduct = [];
        foreach ($entry->items as $item) {
            if (! $item->project_id) {
                $needByProduct[$item->product_id] = ($needByProduct[$item->product_id] ?? 0) + (float) $item->quantity;
            }
        }

        foreach ($needByProduct as $productId => $need) {
            $balance = InventoryBalance::where('product_id', $productId)
                ->where('warehouse_id', $entry->warehouse_id)
                ->lockForUpdate()
                ->first();
            if ($balance !== null && (float) $balance->qty_on_hand + 0.0005 < $need) {
                $code = Product::where('id', $productId)->value('code');
                throw new RuntimeException(
                    "Không thể {$verb}: sản phẩm [{$code}] của phiếu nhập đã được xuất một phần/toàn bộ. " .
                    "Tồn kho chung hiện có {$balance->qty_on_hand}, cần đảo {$need}. Vui lòng hủy các phiếu xuất liên quan trước."
                );
            }
            $this->assertNoDependentOutflows($entry, (int) $productId, $verb);
        }

        $this->assertNoUnlinkedManualJournal($entry, $verb);
    }

    /**
     * A2/A3: tổng tồn hiện tại đủ chưa chắc là đảo được (nhập 5 → xuất 5 → nhập 10 → thu hồi phiếu đầu).
     * Mọi giao dịch xuất dùng tồn kho chung PHÁT SINH SAU lần nhập của phiếu này đều đã tính giá vốn
     * có bao gồm hàng/giá của phiếu → chặn, yêu cầu hủy giao dịch phụ thuộc trước.
     * Không tính: phần xuất lấy hoàn toàn từ lô dự án (FIFO), movement của chính phiếu, đảo phiếu nhập khác.
     */
    private function assertNoDependentOutflows(StockEntry $entry, int $productId, string $verb): void
    {
        $lastIn = StockMovement::active()->where('source_type', StockEntry::class)->where('source_id', $entry->id)
            ->where('product_id', $productId)->where('warehouse_id', $entry->warehouse_id)
            ->where('quantity', '>', 0)->max('id');
        if (! $lastIn) {
            return;
        }

        // Net theo chứng từ: phiếu xuất đã hủy (out + đảo in) net = 0 → không còn phụ thuộc
        $codes = StockMovement::active()->where('product_id', $productId)->where('warehouse_id', $entry->warehouse_id)
            ->where('id', '>', $lastIn)->where('source_type', '!=', StockEntry::class)
            ->get(['source_type', 'source_id', 'source_item_id', 'quantity'])
            ->groupBy(fn ($m) => $m->source_type . '#' . $m->source_id)
            ->filter(fn ($g) => $g->sum('quantity') < -0.0005)
            ->map(fn ($g) => $g->firstWhere('quantity', '<', 0))
            ->reject(function ($m) {
                if ($m->source_type !== StockExit::class || ! $m->source_item_id) {
                    return false;
                }
                $item = StockExitItem::find($m->source_item_id);
                return $item && ($item->avco_qty !== null ? (float) $item->avco_qty <= 0 : $item->cost_source === 'fifo');
            })
            ->map(fn ($m) => $m->source_type::query()->whereKey($m->source_id)->value('code') ?? class_basename($m->source_type) . "#{$m->source_id}")
            ->unique()->values();

        if ($codes->isNotEmpty()) {
            $code = Product::where('id', $productId)->value('code');
            throw new RuntimeException(
                "Không thể {$verb}: sau phiếu nhập này đã phát sinh giao dịch xuất dùng tồn kho chung của sản phẩm [{$code}] ({$codes->implode(', ')}). " .
                'Đảo phiếu nhập sẽ làm sai số lượng/giá vốn của các giao dịch đó. Vui lòng hủy các giao dịch phụ thuộc trước hoặc xử lý bằng nghiệp vụ điều chỉnh.'
            );
        }
    }

    /**
     * Phiếu không có JE tự động liên kết nhưng có JE thủ công mang mã phiếu (trường hợp NK-0054/NK-0065):
     * đảo/xác nhận lại sẽ sinh JE tự động mới trong khi JE thủ công vẫn còn → hạch toán trùng.
     */
    private function assertNoUnlinkedManualJournal(StockEntry $entry, string $verb): void
    {
        $linked = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $entry->id)
            ->whereIn('status', ['posted', 'draft'])->exists();
        if ($linked) {
            return;
        }
        // Khớp đúng mã phiếu (NK-0054 không khớp NK-00541)
        $pattern = '/(?<![\w-])' . preg_quote($entry->code, '/') . '(?![\w])/u';
        $manual = JournalEntry::where('status', 'posted')->whereNull('reference_type')
            ->where('description', 'like', "%{$entry->code}%")->get(['code', 'description'])
            ->first(fn ($j) => preg_match($pattern, $j->description))?->code;
        if ($manual) {
            throw new RuntimeException(
                "Không thể {$verb}: phiếu {$entry->code} được hạch toán bằng bút toán thủ công {$manual} (không liên kết phiếu). " .
                'Thao tác này sẽ tạo bút toán tự động trùng. Vui lòng liên hệ kế toán xử lý bút toán thủ công trước.'
            );
        }
    }

    public function confirmExit(StockExit $exit): array
    {
        if ($exit->status !== StockExitStatus::Draft) {
            throw new RuntimeException('Chỉ có thể xác nhận phiếu ở trạng thái nháp.');
        }

        $this->assertStockPeriodOpen($exit->exit_date, "xác nhận phiếu xuất {$exit->code}");

        $warnings = [];

        DB::transaction(function () use ($exit, &$warnings) {
            $this->lockAndAssertStatus($exit, [StockExitStatus::Draft], 'Phiếu xuất đã được xử lý bởi thao tác khác, không thể xác nhận lại.');
            $exit->load('items.product', 'items.serials');

            foreach ($exit->items as $item) {
                $qty = (int) $item->quantity;

                if ($this->isProjectTransfer($exit)) {
                    // ── Điều chuyển sang kho dự án: out khỏi kho nguồn, in vào kho đích + tạo project lot ──
                    $toWarehouseId = $exit->to_warehouse_id;
                    if (! $toWarehouseId) {
                        throw new RuntimeException("Phiếu điều chuyển dự án [{$exit->code}] thiếu kho đích.");
                    }

                    // Kiểm tra tồn kho AVCO (kho chung) tại nguồn
                    $avcoQty = $this->getAvcoAvailableQty($item->product_id, $exit->warehouse_id);
                    if ($avcoQty < $qty) {
                        throw new RuntimeException(
                            "Sản phẩm [{$item->product->name}] không đủ tồn AVCO kho chung. Hiện có: {$avcoQty}, cần: {$qty}."
                        );
                    }

                    $avgCost   = $this->avco->recordExit($item->product_id, $exit->warehouse_id, (float) $qty);
                    $totalCost = $avgCost * (float) $qty;

                    $item->update([
                        'project_id'  => $exit->project_id,
                        'source_cost' => $avgCost,
                        'total_cost'  => $totalCost,
                        'cost_source' => 'avco',
                        'avco_qty'    => $qty,
                        'avco_amount' => $totalCost,
                    ]);

                    // OUT từ kho nguồn
                    StockMovement::create([
                        'product_id'     => $item->product_id,
                        'warehouse_id'   => $exit->warehouse_id,
                        'type'           => 'out',
                        'quantity'       => -$qty,
                        'source_type'    => StockExit::class,
                        'source_id'      => $exit->id,
                        'source_item_id' => $item->id,
                        'created_by'     => auth()->id(),
                        'notes'          => "Điều chuyển sang kho dự án {$exit->code}",
                        'project_id'     => $exit->project_id,
                        'unit_cost'      => $avgCost,
                        'amount'         => -$totalCost,
                    ]);

                    // IN vào kho đích
                    StockMovement::create([
                        'product_id'     => $item->product_id,
                        'warehouse_id'   => $toWarehouseId,
                        'type'           => 'in',
                        'quantity'       => $qty,
                        'source_type'    => StockExit::class,
                        'source_id'      => $exit->id,
                        'source_item_id' => $item->id,
                        'created_by'     => auth()->id(),
                        'notes'          => "Nhận điều chuyển từ kho nguồn {$exit->code}",
                        'project_id'     => $exit->project_id,
                        'unit_cost'      => $avgCost,
                        'amount'         => $totalCost,
                    ]);

                    // Kho đích: hàng thuộc dự án → chỉ ghi project lot (FIFO), KHÔNG cộng AVCO kho chung.
                    // Trước đây vừa cộng AVCO vừa tạo lot → cùng một số lượng bị tính 2 lần (A5).
                    ProjectInventoryLot::create([
                        'project_id'          => $exit->project_id,
                        'product_id'          => $item->product_id,
                        'warehouse_id'        => $toWarehouseId,
                        'stock_entry_id'      => null,
                        'stock_entry_item_id' => null,
                        'source_stock_exit_id' => $exit->id,
                        'purchase_order_id'   => null,
                        'received_qty'        => $qty,
                        'issued_qty'          => 0,
                        'unit_cost'           => $avgCost,
                        'status'              => 'active',
                        'received_at'         => $exit->exit_date,
                    ]);
                } elseif ($this->isProjectScopedExit($exit)) {
                    // ── Project-scoped (project_cost): FIFO từ project_inventory_lots, fallback AVCO ──
                    $lots = ProjectInventoryLot::where('project_id', $exit->project_id)
                        ->where('product_id', $item->product_id)
                        ->where('warehouse_id', $exit->warehouse_id)
                        ->where('status', 'active')
                        ->whereRaw('issued_qty < received_qty')
                        ->orderBy('received_at', 'ASC')
                        ->lockForUpdate()
                        ->get();

                    $lotAvailable = $lots->sum(fn($l) => (float)$l->received_qty - (float)$l->issued_qty);

                    if ($lotAvailable === 0.0) {
                        // Không có project lots — dùng hoàn toàn AVCO (hàng kho công ty)
                        $avcoQty = $this->getAvcoAvailableQty($item->product_id, $exit->warehouse_id);
                        if ($avcoQty < $qty) {
                            throw new RuntimeException(
                                "Sản phẩm [{$item->product->name}] không đủ tồn kho. Tồn AVCO: {$avcoQty}, cần: {$qty}."
                            );
                        }

                        $avgCost   = $this->avco->recordExit($item->product_id, $exit->warehouse_id, (float) $qty);
                        $totalCost = $avgCost * (float) $qty;

                        $item->update([
                            'project_id'  => $exit->project_id,
                            'source_cost' => $avgCost,
                            'total_cost'  => $totalCost,
                            'cost_source' => 'avco',
                            'avco_qty'    => $qty,
                            'avco_amount' => $totalCost,
                        ]);

                        StockMovement::create([
                            'product_id'     => $item->product_id,
                            'warehouse_id'   => $exit->warehouse_id,
                            'type'           => 'out',
                            'quantity'       => -$qty,
                            'source_type'    => StockExit::class,
                            'source_id'      => $exit->id,
                            'source_item_id' => $item->id,
                            'created_by'     => auth()->id(),
                            'notes'          => "Xuất vật tư dự án từ kho chung {$exit->code}",
                            'project_id'     => $exit->project_id,
                            'unit_cost'      => $avgCost,
                            'amount'         => -$totalCost,
                        ]);
                    } else {
                        // Có project lots — dùng FIFO trước, AVCO cho phần còn lại nếu thiếu
                        $remaining = $qty;
                        $totalCost = 0.0;

                        foreach ($lots as $lot) {
                            if ($remaining <= 0) break;
                            $lotAvail = (float)$lot->received_qty - (float)$lot->issued_qty;
                            $allocQty = min($lotAvail, $remaining);
                            $allocAmt = $allocQty * (float)$lot->unit_cost;

                            StockExitItemLotAllocation::create([
                                'stock_exit_id'            => $exit->id,
                                'stock_exit_item_id'       => $item->id,
                                'project_inventory_lot_id' => $lot->id,
                                'project_id'               => $exit->project_id,
                                'product_id'               => $item->product_id,
                                'warehouse_id'             => $exit->warehouse_id,
                                'allocated_qty'            => $allocQty,
                                'unit_cost'                => $lot->unit_cost,
                                'amount'                   => $allocAmt,
                            ]);

                            $lot->issued_qty = (float)$lot->issued_qty + $allocQty;
                            if ($lot->issued_qty >= (float)$lot->received_qty) {
                                $lot->status = 'depleted';
                            }
                            $lot->save();

                            $totalCost += $allocAmt;
                            $remaining -= $allocQty;
                        }

                        // Phần còn lại (sau khi hết FIFO lots) dùng AVCO kho chung
                        $avcoPartQty = 0.0;
                        $avcoPartAmt = 0.0;
                        if ($remaining > 0) {
                            $avcoQty = $this->getAvcoAvailableQty($item->product_id, $exit->warehouse_id);
                            if ($avcoQty < $remaining) {
                                throw new RuntimeException(
                                    "Sản phẩm [{$item->product->name}] không đủ tồn AVCO cho phần còn lại. AVCO: {$avcoQty}, cần: {$remaining}."
                                );
                            }
                            $avgCost     = $this->avco->recordExit($item->product_id, $exit->warehouse_id, (float) $remaining);
                            $avcoPartQty = (float) $remaining;
                            $avcoPartAmt = $avgCost * (float) $remaining;
                            $totalCost  += $avcoPartAmt;
                        }

                        $sourceCost = $qty > 0 ? $totalCost / $qty : 0;
                        $item->update([
                            'project_id'  => $exit->project_id,
                            'source_cost' => $sourceCost,
                            'total_cost'  => $totalCost,
                            'cost_source' => 'fifo',
                            'avco_qty'    => $avcoPartQty,
                            'avco_amount' => $avcoPartAmt,
                        ]);

                        StockMovement::create([
                            'product_id'     => $item->product_id,
                            'warehouse_id'   => $exit->warehouse_id,
                            'type'           => 'out',
                            'quantity'       => -$qty,
                            'source_type'    => StockExit::class,
                            'source_id'      => $exit->id,
                            'source_item_id' => $item->id,
                            'created_by'     => auth()->id(),
                            'notes'          => "Xuất vật tư dự án từ phiếu {$exit->code}",
                            'project_id'     => $exit->project_id,
                            'unit_cost'      => $sourceCost,
                            'amount'         => -$totalCost,
                        ]);
                    }
                } else {
                    // ── Non-project: kiểm tra tồn kho chung theo AVCO (A8) ─────────────
                    // Trước đây dùng SUM(movements) thô (gồm cả voided + hàng dự án) → lệch nguồn với
                    // AVCO. recordExit() bên dưới khóa dòng balance và chặn thêm lần nữa.
                    $currentStock = $this->getAvcoAvailableQty($item->product_id, $exit->warehouse_id);

                    if ($currentStock < $qty) {
                        throw new RuntimeException(
                            "Sản phẩm [{$item->product->name}] không đủ tồn kho. Hiện có: {$currentStock}, cần: {$qty}."
                        );
                    }

                    // Lấy giá bình quân gia quyền AVCO (cũng cập nhật inventory_balances)
                    $avgCost   = $this->avco->recordExit(
                        $item->product_id,
                        $exit->warehouse_id,
                        (float) $qty,
                    );
                    $totalCost = $avgCost * (float) $qty;

                    $item->update([
                        'source_cost' => $avgCost,
                        'total_cost'  => $totalCost,
                        'cost_source' => 'avco',
                        'avco_qty'    => $qty,
                        'avco_amount' => $totalCost,
                    ]);

                    StockMovement::create([
                        'product_id'     => $item->product_id,
                        'warehouse_id'   => $exit->warehouse_id,
                        'type'           => 'out',
                        'quantity'       => -$qty,
                        'source_type'    => StockExit::class,
                        'source_id'      => $exit->id,
                        'source_item_id' => $item->id,
                        'created_by'     => auth()->id(),
                        'notes'          => "Xuất kho từ phiếu {$exit->code}",
                        'project_id'     => $exit->project_id,
                        'unit_cost'      => $avgCost,
                        'amount'         => -$totalCost,
                    ]);
                }

                // Chuyển trạng thái serial → sold
                foreach ($item->serials as $serial) {
                    $serial->transition(SerialStatus::Sold);
                }
            }

            $exit->update(['status' => StockExitStatus::Confirmed]);

            // Hạch toán xuất kho trong cùng transaction — nếu JE fail, toàn bộ rollback
            $this->postExitJournal($exit);

            // syncDelivery nằm trong transaction — nếu fail thì rollback toàn bộ (kho + JE + WIP + order)
            $warnings = $this->orderService->syncDelivery($exit);
        });

        Cache::forget('dashboard.stock_overview');
        Cache::forget('dashboard.stats');

        // After transaction: check low stock threshold and dispatch async notification job
        // Dispatch AFTER transaction commit — đảm bảo job chỉ chạy khi dữ liệu đã được lưu
        $threshold = (int) \App\Models\Setting::where('key', 'low_stock_threshold')->value('value') ?: 5;
        $exit->load('items.product');
        foreach ($exit->items as $item) {
            $currentStock = StockMovement::where('product_id', $item->product_id)->sum('quantity');
            if ($currentStock <= $threshold) {
                dispatch(new NotifyLowStockJob($item->product_id, (int) $currentStock));
            }
        }

        return $warnings;
    }

    public function cancelExit(StockExit $exit, bool $adminForce = false): void
    {
        if ($exit->status === StockExitStatus::Cancelled) {
            throw new RuntimeException('Phiếu đã bị hủy trước đó.');
        }

        if ($exit->status === StockExitStatus::Draft) {
            DB::transaction(function () use ($exit) {
                $this->lockAndAssertStatus($exit, [StockExitStatus::Draft], 'Phiếu xuất đã được xử lý bởi thao tác khác.');
                $exit->load('items');
                foreach ($exit->items as $item) {
                    ProductSerial::where('stock_exit_item_id', $item->id)
                        ->update(['stock_exit_item_id' => null]);
                }
                \App\Models\ProjectWipEntry::where('source_type', StockExit::class)
                    ->where('source_id', $exit->id)
                    ->delete();
                $exit->update(['status' => StockExitStatus::Cancelled]);
            });
            return;
        }

        $this->assertStockPeriodOpen($exit->exit_date, "hủy phiếu xuất {$exit->code}");

        // Confirmed: kiểm tra đơn hàng liên kết có hóa đơn chưa hủy không (bỏ qua khi admin force)
        if (!$adminForce && $exit->order_id) {
            $hasActiveInvoice = \App\Models\Invoice::where('order_id', $exit->order_id)
                ->whereIn('status', ['sent', 'paid', 'overdue'])
                ->exists();
            if ($hasActiveInvoice) {
                throw new RuntimeException(
                    "Không thể hủy phiếu xuất: đơn hàng đã có hóa đơn. Hủy hóa đơn trước rồi mới hủy phiếu xuất."
                );
            }
        }

        // Confirmed: kiểm tra serial chưa bị chuyển trạng thái thêm (bỏ qua khi admin force)
        $exit->load('items.serials');
        if (!$adminForce) {
        foreach ($exit->items as $item) {
            foreach ($item->serials as $serial) {
                if ($serial->status !== SerialStatus::Sold) {
                    throw new RuntimeException(
                        "Không thể hủy: serial [{$serial->serial_number}] đang ở trạng thái \"{$serial->status->label()}\", không thể hoàn về kho."
                    );
                }
            }
        }
        } // end !$adminForce guard

        DB::transaction(function () use ($exit) {
            $this->lockAndAssertStatus($exit, [StockExitStatus::Confirmed], 'Phiếu xuất đã được xử lý bởi thao tác khác, không thể hủy lại.');
            $exit->load('items.serials'); // đọc lại dòng hàng sau khi khóa

            // A1: xác định phần AVCO cần hoàn TRƯỚC khi void allocations (dùng cho dữ liệu legacy)
            $avcoRestore = $this->resolveAvcoRestore($exit);

            // A5: điều chuyển kho dự án → đảo phía kho đích (lot + movement)
            if ($this->isProjectTransfer($exit)) {
                $this->reverseProjectTransferDestination($exit);
            }

            // Null out WIP journal_entry_id references before reversing JE (FK constraint)
            \App\Models\ProjectWipEntry::where('source_type', StockExit::class)
                ->where('source_id', $exit->id)
                ->update(['journal_entry_id' => null]);

            $this->accounting->reverseOrDelete('stock_exit', $exit->id, "Hủy phiếu xuất kho {$exit->code}");

            // Void lot allocations và hoàn issued_qty
            $allocations = StockExitItemLotAllocation::where('stock_exit_id', $exit->id)
                ->whereNull('voided_at')
                ->get();

            foreach ($allocations as $alloc) {
                $lot = ProjectInventoryLot::lockForUpdate()->find($alloc->project_inventory_lot_id);
                if ($lot) {
                    $lot->issued_qty = max(0, (float)$lot->issued_qty - (float)$alloc->allocated_qty);
                    if ($lot->status === 'depleted' && $lot->issued_qty < (float)$lot->received_qty) {
                        $lot->status = 'active';
                    }
                    $lot->save();
                }
                $alloc->update(['voided_at' => now()]);
            }

            // Tạo movement dương để đảo ngược tồn kho (giữ audit trail)
            foreach ($exit->items as $item) {
                StockMovement::create([
                    'product_id'     => $item->product_id,
                    'warehouse_id'   => $exit->warehouse_id,
                    'type'           => 'in',
                    'quantity'       => (int) $item->quantity,
                    'source_type'    => StockExit::class,
                    'source_id'      => $exit->id,
                    'source_item_id' => $item->id,
                    'created_by'     => auth()->id(),
                    'notes'          => "Hủy phiếu xuất kho {$exit->code}",
                    'project_id'     => $item->project_id,
                    'unit_cost'      => $item->source_cost,
                    'amount'         => $item->total_cost,
                ]);

                // Hoàn AVCO đúng phần đã trừ khi xác nhận (kể cả phiếu dự án dùng AVCO / FIFO+AVCO).
                // Trước đây chỉ hoàn khi cost_source='avco' && !project_id → phiếu dự án mất tồn (A1).
                [$restoreQty, $restoreAmt] = $avcoRestore[$item->id] ?? [0.0, 0.0];
                if ($restoreQty > 0) {
                    $this->avco->recordEntry(
                        $item->product_id,
                        $exit->warehouse_id,
                        $restoreQty,
                        $restoreAmt / $restoreQty,
                    );
                }
            }

            // Hoàn serial về InStock
            foreach ($exit->items as $item) {
                foreach ($item->serials as $serial) {
                    $serial->transition(SerialStatus::InStock);
                }
            }

            // Xóa WIP entries nếu có
            \App\Models\ProjectWipEntry::where('source_type', StockExit::class)
                ->where('source_id', $exit->id)
                ->delete();

            // Khôi phục delivered_quantity trên order khi hủy phiếu xuất bán
            if ($exit->order_id) {
                $this->orderService->reverseDelivery($exit);
            }

            $exit->update(['status' => StockExitStatus::Cancelled]);
        });

        Cache::forget('dashboard.stock_overview');
        Cache::forget('dashboard.stats');
    }

    /**
     * Phần số lượng/giá trị AVCO kho chung mà phiếu xuất đã trừ khi xác nhận.
     * - Phiếu mới: lưu sẵn trên stock_exit_items.avco_qty/avco_amount.
     * - Phiếu legacy (NULL): = quantity/total_cost − phần FIFO lot allocations còn hiệu lực.
     *
     * @return array<int, array{0: float, 1: float}> [stock_exit_item_id => [qty, amount]]
     */
    private function resolveAvcoRestore(StockExit $exit): array
    {
        $alloc = StockExitItemLotAllocation::where('stock_exit_id', $exit->id)
            ->whereNull('voided_at')
            ->selectRaw('stock_exit_item_id, SUM(allocated_qty) AS q, SUM(amount) AS a')
            ->groupBy('stock_exit_item_id')
            ->get()
            ->keyBy('stock_exit_item_id');

        $result = [];
        foreach ($exit->items as $item) {
            if ($item->avco_qty !== null) {
                $result[$item->id] = [(float) $item->avco_qty, (float) $item->avco_amount];
                continue;
            }
            if (! in_array($item->cost_source, ['avco', 'fifo'], true)) {
                continue; // legacy: không trừ AVCO khi xác nhận → không hoàn
            }

            $allocQty = (float) ($alloc[$item->id]->q ?? 0);
            $allocAmt = (float) ($alloc[$item->id]->a ?? 0);

            if ($item->cost_source === 'fifo' && $allocQty <= 0) {
                // FIFO luôn có ít nhất 1 allocation; thiếu = lịch sử phân bổ không còn → không đủ căn cứ hoàn AVCO
                throw new RuntimeException(
                    "Không thể hủy phiếu {$exit->code}: dòng FIFO sản phẩm ID {$item->product_id} không còn dữ liệu phân bổ lô. " .
                    'Cần kiểm tra số liệu tồn kho trước khi hủy.'
                );
            }

            $qty = max(0.0, (float) $item->quantity - $allocQty);
            $amt = max(0.0, (float) $item->total_cost - $allocAmt);
            $result[$item->id] = [$qty, $amt];
        }

        return $result;
    }

    /** Đảo phía kho đích của phiếu điều chuyển dự án: chặn nếu lot đích đã xuất, hủy lot, ghi movement OUT. */
    private function reverseProjectTransferDestination(StockExit $exit): void
    {
        $lots = ProjectInventoryLot::where('source_stock_exit_id', $exit->id)->lockForUpdate()->get();
        if ($lots->contains(fn ($l) => (float) $l->issued_qty > 0)) {
            throw new RuntimeException(
                "Không thể hủy phiếu {$exit->code}: hàng điều chuyển tại kho dự án đã được xuất dùng. Vui lòng hủy phiếu xuất dự án trước."
            );
        }

        foreach ($exit->items as $item) {
            StockMovement::create([
                'product_id'     => $item->product_id,
                'warehouse_id'   => $exit->to_warehouse_id,
                'type'           => 'out',
                'quantity'       => -(int) $item->quantity,
                'source_type'    => StockExit::class,
                'source_id'      => $exit->id,
                'source_item_id' => $item->id,
                'created_by'     => auth()->id(),
                'notes'          => "Hủy điều chuyển kho dự án {$exit->code}",
                'project_id'     => $item->project_id,
                'unit_cost'      => $item->source_cost,
                'amount'         => -(float) $item->total_cost,
            ]);
        }

        ProjectInventoryLot::whereIn('id', $lots->pluck('id'))->update(['status' => 'cancelled']);
    }

    public function getStockQuantity(int $productId, int $warehouseId): int
    {
        return (int) StockMovement::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->sum('quantity');
    }

    // ─── Auto-posting helpers ────────────────────────────────────────────────

    private function postEntryJournal(StockEntry $entry): void
    {
        $entry->load('items.product');
        // Phiếu từ PO: NCC lấy theo PO. Phiếu thủ công: NCC lưu trên phiếu (có thể null với "nhập khác").
        $supplierId = $entry->purchase_order_id
            ? DB::table('purchase_orders')->where('id', $entry->purchase_order_id)->value('supplier_id')
            : $entry->supplier_id;
        $supplier = $supplierId ? \App\Models\Supplier::find($supplierId) : null;
        $lines = [];

        foreach ($entry->items as $item) {
            $unitExclTax = (float) ($item->unit_price ?? $item->product?->cost_price ?? 0);
            $taxRate     = (float) ($item->tax_rate ?? 10);

            $lineExclTax = $unitExclTax * $item->quantity;
            $lineTax     = $item->tax_amount !== null ? (float) $item->tax_amount : $lineExclTax * $taxRate / 100;
            $lineInclTax = $lineExclTax + $lineTax;

            $exclRounded = (int) round($lineExclTax);
            $taxRounded  = (int) round($lineTax);

            if ($exclRounded > 0) {
                $lines[] = ['account' => $this->postEntryInventoryAccount($item), 'debit' => $exclRounded, 'credit' => 0,
                            'description' => "Nhập kho {$item->product?->name}"];
            }
            if ($taxRounded > 0) {
                $lines[] = ['account' => AccountingSettings::get('vat_input_account', '1331'), 'debit' => $taxRounded, 'credit' => 0,
                            'description' => "Thuế GTGT đầu vào {$item->product?->name}"];
            }
        }

        if (empty($lines)) return;

        // Cr TK phải trả NCC = tổng các dòng Nợ đã round — đảm bảo bút toán luôn cân bằng
        $totalCredit = array_sum(array_column($lines, 'debit'));
        if ($totalCredit <= 0) return;

        if ($entry->isManualProjectReturn()) {
            $this->postProjectReturnJournal($entry, $lines, $totalCredit);
            return;
        }

        // Phiếu nhập thủ công dạng "nhập khác" (Có 711/3381/411...) — không qua công nợ NCC
        if ($entry->isManual() && !$entry->isManualPurchase()) {
            $lines[] = ['account' => $entry->credit_account_code, 'debit' => 0, 'credit' => $totalCredit,
                        'description' => "Nhập kho khác - phiếu {$entry->code}"];
        } else {
            if (!$supplier) {
                throw new \RuntimeException(
                    "Phiếu nhập kho {$entry->code} không xác định được nhà cung cấp. Không thể tạo bút toán."
                );
            }
            $lines[] = ['account' => $entry->isManualPurchase() ? $entry->credit_account_code : $supplier->getPayableAccount(),
                        'debit' => 0, 'credit' => $totalCredit,
                        'description'  => "Phải trả NCC - phiếu {$entry->code}",
                        'partner_type' => 'supplier', 'partner_id' => $supplierId];
        }

        // V7-A (L3): bắt buộc có bút toán — lỗi hạch toán → rollback xác nhận phiếu (không còn nuốt lỗi như tryPost)
        $this->accounting->postRequired(
            "Nhập kho hàng hóa {$entry->code}",
            Carbon::parse($entry->entry_date),
            $lines, 'stock_entry', $entry->id, 'inbound'
        );
    }

    /**
     * Nhập lại vật tư từ dự án: Nợ 156 / Có 154 (project_id) + WIP âm để giảm chi phí dở dang của dự án.
     * Dùng post() fail-fast (giống xuất kho dự án) — không để phiếu confirmed mà thiếu bút toán/WIP.
     */
    private function postProjectReturnJournal(StockEntry $entry, array $lines, int $total): void
    {
        $project = Project::find($entry->project_id)
            ?? throw new RuntimeException("Phiếu nhập {$entry->code} chưa chọn dự án nguồn.");

        $lines[] = ['account' => $entry->credit_account_code, 'debit' => 0, 'credit' => $total,
                    'description' => "Nhập lại vật tư từ dự án {$project->code} - phiếu {$entry->code}",
                    'project_id'  => $project->id];

        $je = $this->accounting->post(
            "Nhập lại vật tư từ dự án {$project->code} - {$entry->code}",
            Carbon::parse($entry->entry_date), $lines, 'stock_entry', $entry->id, true
        );

        ProjectWipEntry::create([
            'project_id'       => $project->id,
            'source_type'      => StockEntry::class,
            'source_id'        => $entry->id,
            'cost_type'        => 'material',
            'amount'           => -$total,
            'description'      => "Nhập lại vật tư về kho - phiếu {$entry->code}",
            'entry_date'       => $entry->entry_date,
            'journal_entry_id' => $je->id,
            'created_by'       => auth()->id(),
            'status'           => 'active',
        ]);
    }

    /** Hủy/thu hồi phiếu nhập lại từ dự án → bỏ WIP âm (bút toán đã được reverseOrDelete riêng). */
    private function removeProjectReturnWip(StockEntry $entry): void
    {
        ProjectWipEntry::where('source_type', StockEntry::class)->where('source_id', $entry->id)->delete();
    }

    private function postEntryInventoryAccount(StockEntryItem $item): string
    {
        // Ưu tiên line_type từ PO item nếu có
        if ($item->purchase_order_item_id) {
            $lineType = \App\Models\PurchaseOrderItem::where('id', $item->purchase_order_item_id)
                ->value('line_type');
            $mapped = match($lineType) {
                'material'    => '1521',
                'tool'        => '1531',
                'fixed_asset' => AccountingSettings::get('fixed_asset_account', '2111'),
                default       => null, // goods → dùng product.inventory_account bên dưới
            };
            if ($mapped !== null) return $mapped;
        }

        $product = $item->product ?? Product::find($item->product_id);
        return $product?->inventory_account
            ?? AccountingSettings::get('default_inventory_account', '1561');
    }

    private function resolveInventoryAccount(int $productId, StockExit $exit): string
    {
        $product = Product::find($productId);
        return $product?->inventory_account
            ?? $exit->inventory_account
            ?? AccountingSettings::get('default_inventory_account', '1561');
    }

    private function resolveDebitAccount(StockExit $exit): string
    {
        if ($exit->cost_account) {
            return $exit->cost_account;
        }

        $purpose = $exit->issue_purpose;

        // Backward compat: nếu chưa set issue_purpose thì dùng item_usage_type
        if (!$purpose) {
            return $exit->item_usage_type === ItemUsageType::Project
                ? AccountingSettings::get('project_wip_account', '154')
                : AccountingSettings::get('default_cogs_account', '632');
        }

        return match($purpose) {
            'project_cost'     => AccountingSettings::get('project_wip_account', '154'),
            'project_transfer' => throw new RuntimeException(
                "project_transfer không tạo bút toán — không gọi resolveDebitAccount."
            ),
            'sale_delivery'    => AccountingSettings::get('default_cogs_account', '632'),
            'selling_expense'  => AccountingSettings::get('selling_expense_account', '6421'),
            'admin_expense'    => AccountingSettings::get('admin_expense_account', '6422'),
            'internal_use'     => throw new RuntimeException(
                "Xuất kho mục đích internal_use phải cấu hình cost_account."
            ),
            default => throw new RuntimeException("issue_purpose '{$purpose}' không hợp lệ."),
        };
    }

    /**
     * Lấy tồn kho AVCO (kho chung, không tính lot dự án).
     * Ưu tiên inventory_balances; fallback về sum(movements) không có project_id.
     */
    private function getAvcoAvailableQty(int $productId, int $warehouseId): float
    {
        $balance = InventoryBalance::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->value('qty_on_hand');

        if ($balance !== null) {
            return (float) $balance;
        }

        // Chưa có AVCO balance → tính từ non-project stock movements còn hiệu lực
        return (float) StockMovement::active()->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->whereNull('project_id')
            ->sum('quantity');
    }

    private function isProjectScopedExit(StockExit $exit): bool
    {
        // project_transfer chỉ tạo stock movements, không tạo N154/WIP — không tính là "project scoped" cho JE
        return $exit->issue_purpose === 'project_cost'
            || ($exit->item_usage_type === ItemUsageType::Project && $exit->issue_purpose !== 'project_transfer');
    }

    private function isProjectTransfer(StockExit $exit): bool
    {
        return $exit->issue_purpose === 'project_transfer';
    }

    private function postExitJournal(StockExit $exit): void
    {
        // Điều chuyển kho dự án không tạo bút toán kế toán
        if ($this->isProjectTransfer($exit)) {
            return;
        }

        $exit->load('items.product');

        $debitAccount = $this->resolveDebitAccount($exit);
        $isProject    = $this->isProjectScopedExit($exit);
        $projectId    = $isProject ? $exit->project_id : null;

        $totalCogs = 0;
        $lines     = [];

        foreach ($exit->items as $item) {
            // Ưu tiên dùng cost đã tính bởi AVCO/FIFO (kể cả 0 — hàng tặng kèm allow_zero_cost),
            // chỉ fallback về product cost_price khi cost_source chưa được tính (null).
            if ($item->cost_source !== null) {
                $cogs = (float) $item->total_cost;
            } else {
                $vatRate     = (float) ($item->product?->vat_percent ?? 10);
                $costInclTax = (float) ($item->product?->cost_price ?? 0);
                $divisor     = $vatRate > 0 ? (1 + $vatRate / 100) : 1;
                $cogs        = ($costInclTax / $divisor) * (float)$item->quantity;
            }
            $totalCogs += $cogs;

            $inventoryAccount = $this->resolveInventoryAccount($item->product_id, $exit);

            if ($cogs > 0) {
                $lines[] = [
                    'account'     => $debitAccount,
                    'debit'       => (int) round($cogs),
                    'credit'      => 0,
                    'description' => $isProject
                        ? "CP vật tư dự án {$item->product?->name}"
                        : "Giá vốn {$item->product?->name}",
                    'project_id'  => $projectId,
                ];
                $lines[] = [
                    'account'     => $inventoryAccount,
                    'debit'       => 0,
                    'credit'      => (int) round($cogs),
                    'description' => "Xuất kho {$item->product?->name}",
                    'project_id'  => $projectId,
                ];
            }
        }

        if ($totalCogs <= 0 || empty($lines)) return;

        $description = match($exit->issue_purpose) {
            'project_cost'    => "Xuất vật tư dự án {$exit->code}",
            'selling_expense' => "Chi phí bán hàng {$exit->code}",
            'admin_expense'   => "Chi phí QLDN {$exit->code}",
            default           => $isProject
                ? "Xuất vật tư dự án {$exit->code}"
                : "Giá vốn hàng bán {$exit->code}",
        };

        // V7-A (L3): mọi phiếu xuất đều fail-fast (thiếu TK / kỳ đóng → exception → rollback toàn bộ),
        // idempotent: phiếu đã có bút toán hiệu lực thì không tạo trùng.
        $journalEntry = $this->accounting->postRequired(
            $description,
            Carbon::parse($exit->exit_date),
            $lines, 'stock_exit', $exit->id, 'outbound'
        );

        // Tạo WIP entry nếu xuất cho dự án — chỉ khi bút toán vừa được tạo (tránh WIP trùng khi chạy lại)
        if ($isProject && $journalEntry->wasRecentlyCreated) {
            $exit->load('items');
            foreach ($exit->items as $item) {
                $this->wip->createFromStockExitItem($exit, $item, $journalEntry->id);
            }
        }
    }
}

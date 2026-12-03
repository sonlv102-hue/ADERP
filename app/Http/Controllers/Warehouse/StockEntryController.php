<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\StockEntry;
use App\Models\StockEntryItem;
use App\Services\Inventory\StockEntryItemWriter;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\AccountingService;
use App\Services\PurchaseOrderService;
use App\Services\StockService;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockEntryStatus;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseContract;
use App\Models\PurchaseOrder;
use App\Models\ProjectInventoryLot;
use App\Models\StockExitItemLotAllocation;
use App\Models\StockMovement;
use App\Services\Inventory\VoucherJournalPostingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StockEntryController extends Controller
{
    public function __construct(
        private StockService $stockService,
        private PurchaseOrderService $purchaseOrderService,
        private AccountingService $accounting,
    ) {}

    public function index(Request $request): Response
    {
        $q      = $request->input('q');
        $status = $request->input('status');

        return Inertia::render('Warehouse/StockEntries/Index', [
            'entries' => StockEntry::with(['warehouse', 'supplier', 'creator', 'purchaseOrder'])
                ->withCount('items')
                ->when($q, fn ($query) => $query->where(function ($sq) use ($q) {
                    $sq->where('code', 'ilike', "%{$q}%")
                       ->orWhereHas('supplier', fn ($s) => $s->where('name', 'ilike', "%{$q}%")
                                                              ->orWhere('code', 'ilike', "%{$q}%"))
                       ->orWhereHas('warehouse', fn ($w) => $w->where('name', 'ilike', "%{$q}%"))
                       ->orWhereHas('creator', fn ($u) => $u->where('name', 'ilike', "%{$q}%"))
                       ->orWhereHas('purchaseOrder', fn ($p) => $p->where('code', 'ilike', "%{$q}%"));
                }))
                ->when($status, fn ($query) => $query->where('status', $status))
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn ($e) => [
                    'id' => $e->id,
                    'code' => $e->code,
                    'entry_date' => $e->entry_date->format('d/m/Y'),
                    'status' => $e->status->value,
                    'status_label' => $e->status->label(),
                    'status_color' => $e->status->color(),
                    'warehouse' => $e->warehouse->name,
                    'supplier' => $e->supplier?->name,
                    'creator' => $e->creator->name,
                    'purchase_order_id' => $e->purchaseOrder?->id,
                    'purchase_order_code' => $e->purchaseOrder?->code,
                    'is_manual' => $e->isManual(),
                    'items_count' => $e->items_count,
                ]),
            'filters'  => ['q' => $q, 'status' => $status],
            'statuses' => collect(StockEntryStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $poId = $request->query('purchase_order_id');

        if (!$poId) {
            return redirect()->route('purchasing.purchase-orders.index')
                ->with('error', 'Vui lòng tạo phiếu nhập kho từ đơn mua hàng.');
        }

        $po = PurchaseOrder::with(['items.product', 'items.project', 'supplier', 'warehouse'])->findOrFail($poId);

        if (!in_array($po->status, [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartialReceived])) {
            return redirect()->route('purchasing.purchase-orders.show', $po)
                ->with('error', 'Đơn mua hàng không thể nhận hàng ở trạng thái hiện tại.');
        }

        $confirmedEntryIds = StockEntry::where('purchase_order_id', $po->id)
            ->where('status', StockEntryStatus::Confirmed)
            ->pluck('id');
        $receivedQtys = StockEntryItem::whereIn('stock_entry_id', $confirmedEntryIds)
            ->selectRaw('product_id, SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id');

        $poItems = $po->items->map(fn ($item) => [
            'product_id'    => $item->product_id,
            'product_code'  => $item->product->code,
            'product_name'  => $item->product->name,
            'unit'          => $item->product->unit,
            'has_serial'    => $item->product->has_serial,
            'vat_percent'   => (float) ($item->product->vat_percent ?? 10),
            'ordered_qty'   => $item->quantity,
            'received_qty'  => (int) ($receivedQtys[$item->product_id] ?? 0),
            'remaining_qty' => $item->quantity - (int) ($receivedQtys[$item->product_id] ?? 0),
            'unit_price'    => (float) $item->unit_price,
            'project_id'    => $item->project_id,
            'project_name'  => $item->project?->name,
        ])->filter(fn ($item) => $item['remaining_qty'] > 0)->values();

        if ($poItems->isEmpty()) {
            return redirect()->route('purchasing.purchase-orders.show', $po)
                ->with('info', 'Đơn mua hàng này đã nhận đủ hàng.');
        }

        $hasPurchaseContract = PurchaseContract::where('purchase_order_id', $po->id)->exists();

        return Inertia::render('Warehouse/StockEntries/Form', [
            'nextCode'            => StockEntry::generateCode(),
            'hasPurchaseContract' => $hasPurchaseContract,
            'purchaseOrder'       => [
                'id'           => $po->id,
                'code'         => $po->code,
                'supplier'     => $po->supplier->name,
                'warehouse_id' => $po->warehouse_id,
                'warehouse'    => $po->warehouse->name,
                'items'        => $poItems,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $poId = $request->input('purchase_order_id');
        $po = PurchaseOrder::with('items.product')->find($poId);

        if (!$po || !in_array($po->status, [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartialReceived])) {
            return back()->with('error', 'Đơn mua hàng không hợp lệ hoặc không ở trạng thái hợp lệ.');
        }

        $data = $request->validate([
            'purchase_order_id'   => ['required', 'exists:purchase_orders,id'],
            'code'                => ['required', 'string', 'unique:stock_entries,code', new \App\Rules\DocumentCodeNotIssued('NK-')],
            'entry_date'          => ['required', 'date'],
            'notes'               => ['nullable', 'string'],
            'items'               => ['required', 'array', 'min:1'],
            'items.*.product_id'  => ['required', 'exists:products,id'],
            'items.*.quantity'    => ['required', 'integer', 'min:1'],
            'items.*.unit_price'  => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate'    => ['nullable', 'numeric', 'in:0,5,8,10'],
            'items.*.serials'     => ['nullable', 'array'],
            'items.*.serials.*'   => ['nullable', 'string', 'max:100'],
        ]);

        // Calculate remaining quantities from already-confirmed entries
        $confirmedEntryIds = StockEntry::where('purchase_order_id', $po->id)
            ->where('status', StockEntryStatus::Confirmed)
            ->pluck('id');
        $receivedQtys = StockEntryItem::whereIn('stock_entry_id', $confirmedEntryIds)
            ->selectRaw('product_id, SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id');

        $poProductMap = $po->items->keyBy('product_id');

        $errors = [];
        $allSerials = [];

        foreach ($data['items'] as $idx => $item) {
            $poItem = $poProductMap[$item['product_id']] ?? null;
            if (!$poItem) {
                $errors["items.{$idx}.product_id"] = 'Sản phẩm không có trong đơn mua hàng.';
                continue;
            }
            $remaining = $poItem->quantity - (int) ($receivedQtys[$item['product_id']] ?? 0);
            if ((int) $item['quantity'] > $remaining) {
                $unit = $poItem->product->unit ?? '';
                $errors["items.{$idx}.quantity"] = "Số lượng vượt quá còn lại ({$remaining} {$unit}).";
            }

            $product = Product::find($item['product_id']);
            if ($product) {
                $serials = array_values(array_filter($item['serials'] ?? [], fn ($s) => $s !== '' && $s !== null));
                foreach ($serials as $serial) {
                    if (in_array($serial, $allSerials)) {
                        $errors["items.{$idx}.serials"] = "Số serial \"{$serial}\" bị trùng trong phiếu này.";
                        break;
                    }
                    if (ProductSerial::where('serial_number', $serial)->exists()) {
                        $errors["items.{$idx}.serials"] = "Số serial \"{$serial}\" đã tồn tại trong hệ thống.";
                        break;
                    }
                    $allSerials[] = $serial;
                }
            }
        }

        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        $entry = DB::transaction(function () use ($data, $po, $poProductMap) {
            $entry = StockEntry::create([
                'code'              => $data['code'],
                'warehouse_id'      => $po->warehouse_id,
                'supplier_id'       => $po->supplier_id,
                'purchase_order_id' => $po->id,
                'created_by'        => auth()->id(),
                'entry_date'        => $data['entry_date'],
                'notes'             => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $poItem    = $poProductMap[$item['product_id']] ?? null;
                $entryItem = $entry->items()->create([
                    'product_id'             => $item['product_id'],
                    'quantity'               => $item['quantity'],
                    'unit_price'             => $item['unit_price'],
                    'tax_rate'               => $item['tax_rate'] ?? 10,
                    'purchase_order_item_id' => $poItem?->id,
                    'project_id'             => $poItem?->project_id ?? $po->project_id,
                    'unit_cost'              => (float) $item['unit_price'],
                ]);

                $serials = array_values(array_filter($item['serials'] ?? [], fn ($s) => $s !== '' && $s !== null));
                foreach ($serials as $serialNumber) {
                    ProductSerial::create([
                        'product_id'          => $item['product_id'],
                        'warehouse_id'        => $po->warehouse_id,
                        'serial_number'       => $serialNumber,
                        'stock_entry_item_id' => $entryItem->id,
                        'status'              => 'in_stock',
                    ]);
                }
            }

            return $entry;
        });

        return redirect()->route('warehouse.stock-entries.show', $entry)
            ->with('success', 'Đã tạo phiếu nhập kho.');
    }

    public function edit(StockEntry $stockEntry): Response|RedirectResponse
    {
        if ($stockEntry->status !== StockEntryStatus::Draft) {
            return redirect()->route('warehouse.stock-entries.show', $stockEntry)
                ->with('error', 'Chỉ có thể sửa phiếu ở trạng thái nháp.');
        }

        if ($stockEntry->isManual()) {
            return redirect()->route('warehouse.stock-entries.manual.edit', $stockEntry);
        }

        $po = PurchaseOrder::with(['items.product', 'items.project', 'supplier', 'warehouse'])
            ->find($stockEntry->purchase_order_id);

        if (! $po) {
            return redirect()->route('warehouse.stock-entries.show', $stockEntry)
                ->with('error', 'Không tìm thấy đơn mua hàng liên kết.');
        }

        $confirmedEntryIds = StockEntry::where('purchase_order_id', $po->id)
            ->where('status', StockEntryStatus::Confirmed)
            ->pluck('id');
        $receivedQtys = StockEntryItem::whereIn('stock_entry_id', $confirmedEntryIds)
            ->selectRaw('product_id, SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id');

        $poItems = $po->items->map(fn ($item) => [
            'product_id'    => $item->product_id,
            'product_code'  => $item->product->code,
            'product_name'  => $item->product->name,
            'unit'          => $item->product->unit,
            'has_serial'    => $item->product->has_serial,
            'vat_percent'   => (float) ($item->product->vat_percent ?? 10),
            'ordered_qty'   => $item->quantity,
            'received_qty'  => (int) ($receivedQtys[$item->product_id] ?? 0),
            'remaining_qty' => $item->quantity - (int) ($receivedQtys[$item->product_id] ?? 0),
            'unit_price'    => (float) $item->unit_price,
            'project_id'    => $item->project_id,
            'project_name'  => $item->project?->name,
        ])->values();

        $hasPurchaseContract = PurchaseContract::where('purchase_order_id', $po->id)->exists();

        $stockEntry->load('items.serials');
        $entryItemMap = $stockEntry->items->keyBy('product_id');

        return Inertia::render('Warehouse/StockEntries/Form', [
            'nextCode'            => $stockEntry->code,
            'hasPurchaseContract' => $hasPurchaseContract,
            'purchaseOrder'       => [
                'id'           => $po->id,
                'code'         => $po->code,
                'supplier'     => $po->supplier->name,
                'warehouse_id' => $po->warehouse_id,
                'warehouse'    => $po->warehouse->name,
                'items'        => $poItems,
            ],
            'entry' => [
                'id'         => $stockEntry->id,
                'code'       => $stockEntry->code,
                'entry_date' => $stockEntry->entry_date->format('Y-m-d'),
                'notes'      => $stockEntry->notes,
                'items'      => $poItems->map(fn ($pi) => [
                    'product_id' => $pi['product_id'],
                    'quantity'   => (int) ($entryItemMap[$pi['product_id']]?->quantity ?? 0),
                    'unit_price' => (float) ($entryItemMap[$pi['product_id']]?->unit_price ?? $pi['unit_price']),
                    'tax_rate'   => (float) ($entryItemMap[$pi['product_id']]?->tax_rate ?? $pi['vat_percent']),
                    'serials'    => $entryItemMap[$pi['product_id']]?->serials->pluck('serial_number')->toArray() ?? [],
                ])->values(),
            ],
        ]);
    }

    public function update(Request $request, StockEntry $stockEntry): RedirectResponse
    {
        if ($stockEntry->status !== StockEntryStatus::Draft) {
            return back()->with('error', 'Chỉ có thể sửa phiếu ở trạng thái nháp.');
        }

        $po = PurchaseOrder::with('items.product')->find($stockEntry->purchase_order_id);
        if (! $po || ! in_array($po->status, [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartialReceived])) {
            return back()->with('error', 'Đơn mua hàng không hợp lệ hoặc không ở trạng thái hợp lệ.');
        }

        $data = $request->validate([
            'code'                => ['required', 'string', Rule::unique('stock_entries', 'code')->ignore($stockEntry->id), new \App\Rules\DocumentCodeNotIssued('NK-', $stockEntry->id)],
            'entry_date'          => ['required', 'date'],
            'notes'               => ['nullable', 'string'],
            'items'               => ['required', 'array', 'min:1'],
            'items.*.product_id'  => ['required', 'exists:products,id'],
            'items.*.quantity'    => ['required', 'integer', 'min:1'],
            'items.*.unit_price'  => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate'    => ['nullable', 'numeric', 'in:0,5,8,10'],
            'items.*.serials'     => ['nullable', 'array'],
            'items.*.serials.*'   => ['nullable', 'string', 'max:100'],
        ]);

        $confirmedEntryIds = StockEntry::where('purchase_order_id', $po->id)
            ->where('status', StockEntryStatus::Confirmed)
            ->pluck('id');
        $receivedQtys = StockEntryItem::whereIn('stock_entry_id', $confirmedEntryIds)
            ->selectRaw('product_id, SUM(quantity) as total')
            ->groupBy('product_id')
            ->pluck('total', 'product_id');

        $poProductMap = $po->items->keyBy('product_id');
        $stockEntry->load('items');
        $oldItemIds = $stockEntry->items->pluck('id');
        $oldSerialNumbers = ProductSerial::whereIn('stock_entry_item_id', $oldItemIds)
            ->pluck('serial_number')
            ->toArray();

        $errors = [];
        $allSerials = [];

        foreach ($data['items'] as $idx => $item) {
            $poItem = $poProductMap[$item['product_id']] ?? null;
            if (! $poItem) {
                $errors["items.{$idx}.product_id"] = 'Sản phẩm không có trong đơn mua hàng.';
                continue;
            }

            $remaining = $poItem->quantity - (int) ($receivedQtys[$item['product_id']] ?? 0);
            if ((int) $item['quantity'] > $remaining) {
                $unit = $poItem->product->unit ?? '';
                $errors["items.{$idx}.quantity"] = "Số lượng vượt quá còn lại ({$remaining} {$unit}).";
            }

            $serials = array_values(array_filter($item['serials'] ?? [], fn ($s) => $s !== '' && $s !== null));
            foreach ($serials as $serial) {
                if (in_array($serial, $allSerials)) {
                    $errors["items.{$idx}.serials"] = "Số serial \"{$serial}\" bị trùng trong phiếu này.";
                }
                $allSerials[] = $serial;

                if (! in_array($serial, $oldSerialNumbers)) {
                    if (ProductSerial::where('serial_number', $serial)->exists()) {
                        $errors["items.{$idx}.serials"] = "Số serial \"{$serial}\" đã tồn tại trong hệ thống.";
                    }
                }
            }
        }

        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        if ($stockEntry->hasLotHistory()) {
            return back()->withErrors(['items' => StockEntry::LOT_HISTORY_EDIT_BLOCKED])->withInput();
        }

        DB::transaction(function () use ($data, $stockEntry, $po, $poProductMap) {
            $writer = new StockEntryItemWriter($stockEntry);

            $stockEntry->update([
                'code'       => $data['code'],
                'entry_date' => $data['entry_date'],
                'notes'      => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $poItem    = $poProductMap[$item['product_id']] ?? null;
                $entryItem = $writer->put([
                    'product_id'             => $item['product_id'],
                    'quantity'               => $item['quantity'],
                    'unit_price'             => $item['unit_price'],
                    'tax_rate'               => $item['tax_rate'] ?? 10,
                    'purchase_order_item_id' => $poItem?->id,
                    'project_id'             => $poItem?->project_id ?? $po->project_id,
                    'unit_cost'              => (float) $item['unit_price'],
                ]);

                $serials = array_values(array_filter($item['serials'] ?? [], fn ($s) => $s !== '' && $s !== null));
                foreach ($serials as $serialNumber) {
                    ProductSerial::create([
                        'product_id'          => $item['product_id'],
                        'warehouse_id'        => $po->warehouse_id,
                        'serial_number'       => $serialNumber,
                        'stock_entry_item_id' => $entryItem->id,
                        'status'              => 'in_stock',
                    ]);
                }
            }
            $writer->finish();
        });

        return redirect()->route('warehouse.stock-entries.show', $stockEntry)
            ->with('success', 'Đã cập nhật phiếu nhập kho.');
    }

    public function show(StockEntry $stockEntry): Response
    {
        $stockEntry->load('purchaseOrder');

        $pj = \App\Models\AccountingPostingJob::where('source_type', 'stock_entry')
            ->where('source_id', $stockEntry->id)
            ->where('posting_type', 'inbound')
            ->first();

        return Inertia::render('Warehouse/StockEntries/Show', [
            'journalEntries' => app(VoucherJournalPostingService::class)->listFor('stock_entry', $stockEntry->id),
            'postedLocked'   => VoucherJournalPostingService::reverseBlockedReason(auth()->user(), 'stock_entry', $stockEntry->id) !== null,
            'entry' => [
                'id' => $stockEntry->id,
                'code' => $stockEntry->code,
                'entry_date' => $stockEntry->entry_date->format('d/m/Y'),
                'posting_date' => $stockEntry->postingDate()->format('d/m/Y'),
                'status' => $stockEntry->status->value,
                'was_ever_confirmed' => $stockEntry->wasEverConfirmed(),
                'status_label' => $stockEntry->status->label(),
                'status_color' => $stockEntry->status->color(),
                'warehouse' => $stockEntry->warehouse->name,
                'supplier' => $stockEntry->supplier?->name,
                'creator' => $stockEntry->creator->name,
                'purchase_order_id' => $stockEntry->purchase_order_id,
                'purchase_order_code' => $stockEntry->purchaseOrder?->code,
                'is_manual' => $stockEntry->isManual(),
                'project_code' => $stockEntry->project_id ? \App\Models\Project::whereKey($stockEntry->project_id)->value('code') : null,
                'credit_account_code' => $stockEntry->credit_account_code,
                'credit_account_name' => $stockEntry->credit_account_code
                    ? \App\Models\AccountCode::where('code', $stockEntry->credit_account_code)->value('name')
                    : null,
                'notes' => $stockEntry->notes,
                'posting_job' => $pj ? [
                    'status'        => $pj->status->value,
                    'status_label'  => $pj->status->label(),
                    'error_message' => $pj->error_message,
                    'job_id'        => $pj->id,
                ] : null,
                'items' => $stockEntry->items->load('serials')->map(fn ($item) => [
                    'id' => $item->id,
                    'product_code' => $item->product->code,
                    'product_name' => $item->product->name,
                    'unit' => $item->product->unit,
                    'has_serial' => $item->product->has_serial,
                    'quantity'   => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'tax_rate'   => (float) $item->tax_rate,
                    'counter_account_code' => $item->counter_account_code,
                    'partner'              => \App\Services\Inventory\LinePartnerRules::label($item->partner_type, $item->partner_id),
                    'subtotal_excl' => (int) round($item->quantity * $item->unit_price),
                    'tax_amount'    => (int) round($item->lineTax()),
                    'total'         => (int) round($item->quantity * $item->unit_price + $item->lineTax()),
                    'serials' => $item->serials->map(fn ($s) => [
                        'serial_number' => $s->serial_number,
                        'status' => $s->status->value,
                        'status_label' => $s->status->label(),
                        'status_color' => $s->status->color(),
                    ]),
                ]),
            ],
        ]);
    }

    public function pdf(StockEntry $stockEntry)
    {
        $stockEntry->load(['warehouse', 'supplier', 'creator', 'purchaseOrder', 'items.product', 'items.serials']);
        $pdf = Pdf::loadView('pdf.stock_entry', compact('stockEntry'))->setPaper('a4', 'portrait');
        return $pdf->stream("PhieuNhapKho-{$stockEntry->code}.pdf");
    }

    public function exportPdf(Request $request)
    {
        $entries = StockEntry::with(['warehouse', 'supplier', 'creator'])
            ->withCount('items')
            ->orderByDesc('id')
            ->get();
        $pdf = Pdf::loadView('pdf.stock_entry_list', compact('entries'))->setPaper('a4', 'landscape');
        return $pdf->stream('DanhSachPhieuNhapKho.pdf');
    }

    public function confirm(StockEntry $stockEntry): RedirectResponse
    {
        try {
            $this->stockService->confirmEntry($stockEntry);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($stockEntry->purchase_order_id) {
            $po = PurchaseOrder::find($stockEntry->purchase_order_id);
            if ($po) $this->purchaseOrderService->syncReceiveStatus($po);
        }

        return back()->with('success', 'Đã xác nhận phiếu nhập kho.');
    }

    public function cancel(StockEntry $stockEntry): RedirectResponse
    {
        try {
            VoucherJournalPostingService::guardReversal(auth()->user(), 'stock_entry', StockEntry::class, $stockEntry->id,
                fn () => $this->stockService->cancelEntry($stockEntry->refresh()));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($stockEntry->purchase_order_id) {
            $po = PurchaseOrder::find($stockEntry->purchase_order_id);
            if ($po) $this->purchaseOrderService->syncReceiveStatus($po);
        }

        return back()->with('success', 'Đã hủy phiếu nhập kho.');
    }

    public function recall(StockEntry $stockEntry): RedirectResponse
    {
        try {
            VoucherJournalPostingService::guardReversal(auth()->user(), 'stock_entry', StockEntry::class, $stockEntry->id,
                fn () => $this->stockService->recallEntry($stockEntry->refresh()));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($stockEntry->purchase_order_id) {
            $po = PurchaseOrder::find($stockEntry->purchase_order_id);
            if ($po) $this->purchaseOrderService->syncReceiveStatus($po);
        }

        return back()->with('success', 'Đã thu hồi phiếu về trạng thái Nháp. Bạn có thể chỉnh sửa rồi xác nhận lại.');
    }

    public function destroy(StockEntry $stockEntry): RedirectResponse
    {
        if (!in_array($stockEntry->status, [StockEntryStatus::Draft, StockEntryStatus::Cancelled])) {
            return back()->with('error', 'Chỉ có thể xóa phiếu ở trạng thái nháp hoặc đã hủy.');
        }

        // V7-A: phiếu đã từng xác nhận không được xóa vật lý — giữ ở trạng thái Hủy để bảo toàn lịch sử
        if ($stockEntry->wasEverConfirmed()) {
            return back()->with('error',
                "Không thể xóa phiếu {$stockEntry->code}: phiếu đã từng được xác nhận (có biến động kho/bút toán). " .
                'Phiếu được giữ lại để lưu lịch sử — nếu không dùng nữa, hãy Hủy phiếu.');
        }

        $purchaseOrderId = $stockEntry->purchase_order_id;

        // Chỉ chặn xóa phiếu Nháp nếu PO còn hóa đơn đầu vào chưa hủy
        // Phiếu đã Hủy thì tồn kho đã được đảo ngược rồi — xóa an toàn
        if ($stockEntry->status === StockEntryStatus::Draft && $purchaseOrderId) {
            $activeInvoices = PurchaseInvoice::where('purchase_order_id', $purchaseOrderId)
                ->where('status', '!=', PurchaseInvoiceStatus::Cancelled->value)
                ->count();
            if ($activeInvoices > 0) {
                return back()->with('error',
                    "Không thể xóa: đơn mua hàng liên kết còn {$activeInvoices} hóa đơn đầu vào chưa hủy. Vui lòng hủy hóa đơn trước."
                );
            }
        }

        // A9: đảo JE + xóa trong MỘT transaction; movement được VOID (không xóa cứng) để giữ audit trail.
        try {
            DB::transaction(function () use ($stockEntry) {
                $locked = StockEntry::whereKey($stockEntry->id)->lockForUpdate()->first();
                if (! $locked || ! in_array($locked->status, [StockEntryStatus::Draft, StockEntryStatus::Cancelled], true)) {
                    throw new \RuntimeException('Phiếu nhập đã thay đổi trạng thái, vui lòng tải lại trang.');
                }

                // Đảo journal chưa reversed (e.g. sau recall nhưng reversal thất bại) — lỗi thì hủy thao tác xóa
                $postedJournal = JournalEntry::where('reference_type', 'stock_entry')
                    ->where('reference_id', $stockEntry->id)
                    ->where('status', 'posted')
                    ->whereRaw("description NOT LIKE 'Đảo:%'")
                    ->first();
                if ($postedJournal) {
                    $this->accounting->reverse($postedJournal, "Dọn dẹp: xóa phiếu nhập kho {$stockEntry->code}");
                }

                $itemIds = $stockEntry->items()->pluck('id');
                ProductSerial::whereIn('stock_entry_item_id', $itemIds)->delete();

                // Phiếu Nháp/Hủy: movements đã net = 0 (nhập + đảo) → void để giữ lịch sử thay vì xóa cứng
                StockMovement::where('source_type', StockEntry::class)
                    ->where('source_id', $stockEntry->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'voided',
                        'notes'  => DB::raw("COALESCE(notes, '') || ' [voided: parent entry deleted]'"),
                    ]);

                // Xóa project inventory lots (và allocations voided đi kèm) — FK RESTRICT trên stock_entries
                $lotIds = ProjectInventoryLot::where('stock_entry_id', $stockEntry->id)->pluck('id');
                if ($lotIds->isNotEmpty()) {
                    StockExitItemLotAllocation::whereIn('project_inventory_lot_id', $lotIds)->delete();
                    ProjectInventoryLot::whereIn('id', $lotIds)->delete();
                }

                // Xóa entry — stock_entry_items cascade tự xóa theo
                $stockEntry->delete();
            });
        } catch (\RuntimeException $e) {
            return back()->with('error', 'Không thể xóa phiếu nhập kho: ' . $e->getMessage());
        } catch (\Throwable $e) {
            \Log::error("Destroy phiếu nhập kho thất bại: " . $e->getMessage(), ['exception' => $e]);
            return back()->with('error', 'Không thể xóa phiếu nhập kho do lỗi hệ thống. Vui lòng liên hệ quản trị.');
        }

        if ($purchaseOrderId) {
            $po = PurchaseOrder::find($purchaseOrderId);
            if ($po) $this->purchaseOrderService->syncReceiveStatus($po);
        }

        return redirect()->route('warehouse.stock-entries.index')->with('success', 'Đã xóa phiếu nhập kho.');
    }
}

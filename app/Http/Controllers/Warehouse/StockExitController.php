<?php

namespace App\Http\Controllers\Warehouse;

use App\Enums\ContractStatus;
use App\Enums\ItemUsageType;
use App\Enums\OrderStatus;
use App\Enums\SerialStatus;
use App\Enums\StockExitStatus;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\InventoryBalance;
use App\Models\JournalEntry;
use App\Models\StockEntryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Project;
use App\Models\ProjectInventoryLot;
use App\Models\ProjectWipEntry;
use App\Models\StockExitItemLotAllocation;
use App\Models\StockExit;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\AccountingService;
use App\Services\StockExitDateService;
use App\Services\StockExitPrefillFromOrderService;
use App\Services\Inventory\StockExitExpectedCost;
use App\Services\Inventory\VoucherJournalPostingService;
use App\Services\StockService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class StockExitController extends Controller
{
    public function __construct(
        private StockService $stockService,
        private AccountingService $accounting,
    ) {}

    public function index(Request $request): Response
    {
        $q      = $request->input('q');
        $status = $request->input('status');

        return Inertia::render('Warehouse/StockExits/Index', [
            'exits' => StockExit::with(['warehouse', 'customer', 'creator'])
                ->withCount('items')
                ->when($q, fn ($query) => $query->where(function ($sq) use ($q) {
                    $sq->where('code', 'ilike', "%{$q}%")
                       ->orWhere('reason', 'ilike', "%{$q}%")
                       ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', "%{$q}%")
                                                              ->orWhere('code', 'ilike', "%{$q}%"))
                       ->orWhereHas('warehouse', fn ($w) => $w->where('name', 'ilike', "%{$q}%"))
                       ->orWhereHas('creator', fn ($u) => $u->where('name', 'ilike', "%{$q}%"));
                }))
                ->when($status, fn ($query) => $query->where('status', $status))
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn ($e) => [
                    'id' => $e->id,
                    'code' => $e->code,
                    'exit_date' => $e->exit_date->format('d/m/Y'),
                    'status' => $e->status->value,
                    'status_label' => $e->status->label(),
                    'status_color' => $e->status->color(),
                    'warehouse' => $e->warehouse->name,
                    'customer' => $e->customer?->name,
                    'reason' => $e->reason,
                    'creator' => $e->creator->name,
                    'items_count' => $e->items_count,
                ]),
            'filters'  => ['q' => $q, 'status' => $status],
            'statuses' => collect(StockExitStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Warehouse/StockExits/Form', [
            'nextCode'        => StockExit::generateCode(),
            'warehouses'      => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'serials'         => ProductSerial::where('status', SerialStatus::InStock)
                ->get(['id', 'product_id', 'warehouse_id', 'serial_number']),
            'orders'          => $this->pendingOrdersForDropdown(),
            'usageTypes'      => collect(ItemUsageType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ])->all(),
            'issuePurposes'   => $this->issuePurposesForDropdown(),
            'canConfirm'      => auth()->user()->can('warehouse.stock_exits.confirm'),
            'canPost'         => auth()->user()->can('warehouse.stock_exits.confirm') && VoucherJournalPostingService::canPost(auth()->user()),
            'prefillOrderId'       => $request->integer('order_id') ?: null,
            'prefillWarehouseId'   => $request->integer('warehouse_id') ?: null,
            'prefillProjectId'     => $request->integer('project_id') ?: null,
            'prefillIssuePurpose'  => $request->input('issue_purpose') ?: null,
        ]);
    }

    /**
     * API: prefill data for creating a stock exit from a sales order at a specific warehouse.
     * Shares the same AVCO + movement-fallback logic as OrderController@show so that
     * Order Show and the Stock Exit Form always agree on which items have available stock.
     * GET /warehouse/stock-exits-prefill-from-order?order_id=X&warehouse_id=Y&project_id=Z&issue_purpose=project_cost
     */
    public function prefillFromOrder(Request $request, StockExitPrefillFromOrderService $service): JsonResponse
    {
        $request->validate([
            'order_id'      => ['required', 'integer', 'exists:orders,id'],
            'warehouse_id'  => ['required', 'integer', 'exists:warehouses,id'],
            'project_id'    => ['nullable', 'integer', 'exists:projects,id'],
            'issue_purpose' => ['nullable', 'string'],
        ]);

        $data = $service->getPrefillData(
            $request->integer('order_id'),
            $request->integer('warehouse_id'),
            $request->integer('project_id') ?: null,
            $request->input('issue_purpose'),
        );

        return response()->json($data);
    }

    /**
     * API: lấy giá vốn AVCO (avg_cost) cho danh sách sản phẩm tại kho.
     * GET /warehouse/stock-exits-avco-costs?warehouse_id=X&product_ids[]=Y
     */
    public function avcoCosts(Request $request): JsonResponse
    {
        $request->validate([
            'warehouse_id'  => ['required', 'exists:warehouses,id'],
            'product_ids'   => ['required', 'array'],
            'product_ids.*' => ['integer'],
        ]);

        $warehouseId = $request->integer('warehouse_id');
        $productIds  = $request->input('product_ids');

        $balances = InventoryBalance::where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'avg_cost', 'qty_on_hand']);

        // has_serial per product
        $hasSerialMap = Product::whereIn('id', $productIds)
            ->pluck('has_serial', 'id')
            ->map(fn ($v) => (bool) $v);

        $result = $balances->mapWithKeys(fn ($b) => [
            $b->product_id => [
                'avg_cost'    => (float) $b->avg_cost,
                'qty_on_hand' => (float) $b->qty_on_hand,
                'has_serial'  => $hasSerialMap->get($b->product_id, false),
            ],
        ]);

        // Với các sản phẩm chưa có AVCO, fallback lấy avg từ lịch sử nhập kho
        $foundIds   = $balances->pluck('product_id')->toArray();
        $missingIds = array_values(array_diff($productIds, $foundIds));

        if (! empty($missingIds)) {
            $entryAvg = StockEntryItem::join('stock_entries', 'stock_entries.id', '=', 'stock_entry_items.stock_entry_id')
                ->where('stock_entries.warehouse_id', $warehouseId)
                ->whereIn('stock_entry_items.product_id', $missingIds)
                ->where('stock_entries.status', 'confirmed')
                ->select('stock_entry_items.product_id')
                ->selectRaw(
                    'SUM(stock_entry_items.quantity * stock_entry_items.unit_price) / NULLIF(SUM(stock_entry_items.quantity), 0) AS avg_cost'
                )
                ->groupBy('stock_entry_items.product_id')
                ->get();

            foreach ($entryAvg as $row) {
                $result[$row->product_id] = [
                    'avg_cost'    => round((float) $row->avg_cost, 2),
                    'qty_on_hand' => null,
                    'has_serial'  => $hasSerialMap->get($row->product_id, false),
                ];
            }
        }

        return response()->json(['data' => $result]);
    }

    /**
     * API: lấy danh sách sản phẩm còn tồn theo project_inventory_lots.
     * GET /warehouse/stock-exits/available-lots?project_id=X&warehouse_id=Y
     */
    public function availableLots(Request $request): JsonResponse
    {
        $request->validate([
            'project_id'  => ['required', 'exists:projects,id'],
            'warehouse_id' => ['required', 'exists:warehouses,id'],
        ]);

        $projectId   = $request->integer('project_id');
        $warehouseId = $request->integer('warehouse_id');

        $lots = ProjectInventoryLot::with(['product', 'purchaseOrder', 'stockEntry'])
            ->where('project_id', $projectId)
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->whereRaw('issued_qty < received_qty')
            ->orderBy('received_at', 'asc')
            ->get();

        // Group by product
        $grouped = $lots->groupBy('product_id')->map(function ($productLots) {
            $first = $productLots->first();
            return [
                'product_id'         => $first->product_id,
                'product_code'       => $first->product?->code,
                'product_name'       => $first->product?->name,
                'unit'               => $first->product?->unit,
                'inventory_account'  => $first->product?->inventory_account,
                'total_received_qty' => $productLots->sum(fn($l) => (float)$l->received_qty),
                'total_issued_qty'   => $productLots->sum(fn($l) => (float)$l->issued_qty),
                'available_qty'      => $productLots->sum(fn($l) => (float)$l->received_qty - (float)$l->issued_qty),
                'lots'               => $productLots->map(fn($l) => [
                    'id'                   => $l->id,
                    'purchase_order_id'    => $l->purchase_order_id,
                    'purchase_order_code'  => $l->purchaseOrder?->code,
                    'stock_entry_id'       => $l->stock_entry_id,
                    'stock_entry_code'     => $l->stockEntry?->code,
                    'received_at'          => $l->received_at?->format('Y-m-d'),
                    'received_qty'         => (float) $l->received_qty,
                    'issued_qty'           => (float) $l->issued_qty,
                    'available_qty'        => (float) $l->received_qty - (float) $l->issued_qty,
                    'unit_cost'            => (float) $l->unit_cost,
                ])->values(),
            ];
        })->values();

        return response()->json(['lots' => $grouped]);
    }

    /**
     * Suy ra order_id từ order_item_id trên các dòng hàng khi form không gửi order_id header.
     * Tránh tạo trạng thái nửa vời (order_item_id có nhưng order_id header rỗng) khiến
     * OrderService::syncDelivery() không xác định được đơn hàng liên quan.
     * Trả về: null nếu không có order_item_id nào, false nếu items trỏ tới nhiều đơn khác nhau (lỗi).
     */
    private function resolveOrderIdFromItems(array $items): int|false|null
    {
        $orderItemIds = array_values(array_filter(array_column($items, 'order_item_id')));
        if (empty($orderItemIds)) {
            return null;
        }

        $orderIds = OrderItem::whereIn('id', $orderItemIds)->pluck('order_id')->unique();

        return $orderIds->count() > 1 ? false : $orderIds->first();
    }

    /**
     * Kiểm tra tồn kho trước khi lưu phiếu xuất (draft).
     * Non-project: dùng inventory_balances (chỉ kiểm tra nếu đã có AVCO).
     * Project: dùng project_inventory_lots.
     * Trả về mảng lỗi hoặc [] nếu không có lỗi.
     */
    private function checkStockAvailability(array $items, int $warehouseId, bool $isProject, ?int $projectId): array
    {
        // Gộp số lượng theo từng product_id
        $productQtyMap = [];
        foreach ($items as $item) {
            $pid = $item['product_id'];
            $productQtyMap[$pid] = ($productQtyMap[$pid] ?? 0) + (int) $item['quantity'];
        }

        $errors = [];
        $warehouse = Warehouse::find($warehouseId);

        if ($isProject && $projectId) {
            foreach ($productQtyMap as $productId => $requestedQty) {
                // Tồn FIFO từ project_inventory_lots của dự án
                $lotAvailable = (float) (ProjectInventoryLot::where('project_id', $projectId)
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->where('status', 'active')
                    ->whereRaw('issued_qty < received_qty')
                    ->selectRaw('SUM(received_qty - issued_qty) as avail')
                    ->value('avail') ?? 0);

                // Nếu lots đủ thì OK
                if ($lotAvailable >= $requestedQty) continue;

                // Fallback: cộng thêm tồn AVCO (hàng kho công ty)
                $avcoAvailable = (float) (InventoryBalance::where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->value('qty_on_hand') ?? 0);

                $totalAvailable = $lotAvailable + $avcoAvailable;
                if ($totalAvailable < $requestedQty) {
                    $product = Product::find($productId);
                    $msg = "Không đủ tồn kho cho {$product->code} - {$product->name} tại kho {$warehouse->name}. "
                        . "Tồn lô dự án: {$lotAvailable}, tồn kho chung: {$avcoAvailable}, số lượng xuất: {$requestedQty}.";

                    // Gợi ý kho nguồn khác đang có AVCO dương
                    $otherWarehouses = InventoryBalance::with('warehouse')
                        ->where('product_id', $productId)
                        ->where('warehouse_id', '!=', $warehouseId)
                        ->where('qty_on_hand', '>', 0)
                        ->orderByDesc('qty_on_hand')
                        ->get();
                    if ($otherWarehouses->isNotEmpty()) {
                        $warehouseList = $otherWarehouses
                            ->map(fn ($b) => "{$b->warehouse->name}: {$b->qty_on_hand}")
                            ->join(', ');
                        $msg .= " Kho khác có tồn: {$warehouseList}.";
                    }

                    $errors[] = $msg;
                }
            }
        } else {
            foreach ($productQtyMap as $productId => $requestedQty) {
                $balance = InventoryBalance::where('product_id', $productId)
                    ->where('warehouse_id', $warehouseId)
                    ->first();

                if ($balance && (float) $balance->qty_on_hand < $requestedQty) {
                    $product = Product::find($productId);

                    // Tìm kho khác đang có tồn để gợi ý đổi kho
                    $otherWarehouses = InventoryBalance::with('warehouse')
                        ->where('product_id', $productId)
                        ->where('warehouse_id', '!=', $warehouseId)
                        ->where('qty_on_hand', '>', 0)
                        ->orderByDesc('qty_on_hand')
                        ->get();

                    $totalAvailable = $otherWarehouses->sum('qty_on_hand') + (float) $balance->qty_on_hand;

                    $msg = "Không đủ tồn kho cho {$product->code} - {$product->name} tại kho {$warehouse->name}. "
                        . "Tồn tại kho đang chọn: {$balance->qty_on_hand}, số lượng xuất: {$requestedQty}.";

                    if ($otherWarehouses->isNotEmpty()) {
                        $warehouseList = $otherWarehouses
                            ->map(fn ($b) => "{$b->warehouse->name}: {$b->qty_on_hand}")
                            ->join(', ');
                        $msg .= " Tồn toàn hệ thống: {$totalAvailable}. Kho khác có hàng: {$warehouseList}.";
                    }

                    $errors[] = $msg;
                }
            }
        }

        return $errors;
    }

    private function issuePurposesForDropdown(): array
    {
        return [
            ['value' => 'project_cost',     'label' => 'Xuất dùng cho dự án (Nợ 154)'],
            ['value' => 'project_transfer', 'label' => 'Điều chuyển sang kho dự án (chuyển kho)'],
            ['value' => 'sale_delivery',    'label' => 'Xuất bán hàng (Nợ 632)'],
            ['value' => 'selling_expense',  'label' => 'Chi phí bán hàng (Nợ 6421)'],
            ['value' => 'admin_expense',    'label' => 'Chi phí QLDN (Nợ 6422)'],
            ['value' => 'internal_use',     'label' => 'Dùng nội bộ (chọn TK Nợ)'],
            ['value' => 'other',            'label' => 'Xuất khác (chọn TK Nợ)'],
        ];
    }

    private function activeProjectsForDropdown(): array
    {
        return Project::whereNotIn('status', ['completed', 'cancelled'])
            ->orderByDesc('id')
            ->get(['id', 'code', 'name', 'customer_id'])
            ->map(fn ($p) => [
                'id'          => $p->id,
                'code'        => $p->code,
                'name'        => $p->name,
                'customer_id' => $p->customer_id,
            ])
            ->all();
    }

    private function pendingOrdersForDropdown(): array
    {
        $contractOrderIds = Contract::whereIn('status', [
            ContractStatus::Active->value,
            ContractStatus::Completed->value,
        ])->whereNotNull('order_id')->pluck('order_id')->flip()->toArray();

        return Order::with(['items', 'project:id,code,name'])
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($o) => [
                'id'           => $o->id,
                'code'         => $o->code,
                'customer_id'  => $o->customer_id,
                'project_id'   => $o->project_id,
                'project_code' => $o->project?->code,
                'project_name' => $o->project?->name,
                'status'       => $o->status->value,
                'status_label' => $o->status->label(),
                'has_contract' => isset($contractOrderIds[$o->id]),
                'items'        => $o->items
                    ->whereNotNull('product_id')
                    ->map(fn ($i) => [
                        'id'                 => $i->id,
                        'product_id'         => $i->product_id,
                        'product_name'       => $i->name,
                        'unit'               => $i->unit,
                        'unit_price'         => (float) $i->unit_price,
                        'quantity'           => (int) $i->quantity,
                        'delivered_quantity' => (int) $i->delivered_quantity,
                        'remaining'          => max(0, (int) $i->quantity - (int) $i->delivered_quantity),
                    ])
                    ->values(),
            ])
            ->all();
    }

    private function orderHasContract(?int $orderId): bool
    {
        if (! $orderId) {
            return true; // no order linked — no warning needed
        }

        return Contract::where('order_id', $orderId)
            ->whereIn('status', [ContractStatus::Active->value, ContractStatus::Completed->value])
            ->exists();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code'                    => ['required', 'string', 'unique:stock_exits,code', new \App\Rules\DocumentCodeNotIssued('XK-')],
            'warehouse_id'            => ['required', 'exists:warehouses,id'],
            'customer_id'             => ['nullable', 'exists:customers,id'],
            'order_id'                => ['nullable', 'exists:orders,id'],
            'purchase_order_ids'      => ['nullable', 'array'],
            'purchase_order_ids.*'    => ['integer', 'exists:purchase_orders,id'],
            'item_usage_type'         => ['required', 'string', 'in:commercial,project'],
            'issue_purpose'           => ['nullable', 'string', 'in:project_cost,project_transfer,sale_delivery,selling_expense,admin_expense,internal_use,other'],
            'to_warehouse_id'         => ['nullable', 'exists:warehouses,id'],
            'cost_account'            => ['nullable', 'string', 'max:20'],
            'inventory_account'       => ['nullable', 'string', 'max:20'],
            'project_id'              => ['nullable', 'exists:projects,id'],
            'exit_date'               => ['required', 'date'],
            'reason'                  => ['nullable', 'string', 'max:255'],
            'notes'                   => ['nullable', 'string'],
            'items'                   => ['required', 'array', 'min:1'],
            'items.*.product_id'      => ['required', 'exists:products,id'],
            'items.*.order_item_id'   => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.quantity'        => ['required', 'integer', 'min:1'],
            'items.*.unit_price'      => ['nullable', 'numeric', 'min:0'],
            'items.*.serial_ids'      => ['sometimes', 'nullable', 'array'],
            'items.*.serial_ids.*'    => ['integer', 'exists:product_serials,id'],
        ] + \App\Services\Inventory\StockExitManualFields::RULES);

        $purpose = $data['issue_purpose'] ?? null;
        $data    = \App\Services\Inventory\StockExitManualFields::normalize($data, $purpose);
        [$confirm, $post] = $this->wantsConfirm($request);
        $warnings = [];

        // Nếu items có order_item_id nhưng thiếu order_id header → tự suy ra để tránh
        // trạng thái nửa vời khiến syncDelivery() không chạy đúng (xem OrderService::resolveOrderIdFromItems)
        if (empty($data['order_id'])) {
            $resolved = $this->resolveOrderIdFromItems($data['items']);
            if ($resolved === false) {
                return back()->withErrors(['order_id' => 'Các dòng hàng đang trỏ tới nhiều đơn hàng bán khác nhau — vui lòng chọn đơn hàng rõ ràng.'])->withInput();
            }
            $data['order_id'] = $resolved;
        }

        // project_id bắt buộc khi issue_purpose=project_cost/project_transfer hoặc item_usage_type=project
        $requiresProject = in_array($purpose, ['project_cost', 'project_transfer']) || $data['item_usage_type'] === 'project';
        if ($requiresProject && empty($data['project_id'])) {
            return back()->withErrors(['project_id' => 'Vui lòng chọn dự án khi xuất hàng cho dự án.'])->withInput();
        }

        // to_warehouse_id bắt buộc khi project_transfer
        if ($purpose === 'project_transfer' && empty($data['to_warehouse_id'])) {
            return back()->withErrors(['to_warehouse_id' => 'Vui lòng chọn kho đích khi điều chuyển sang kho dự án.'])->withInput();
        }
        if ($purpose === 'project_transfer' && !empty($data['to_warehouse_id'])
            && (int) $data['to_warehouse_id'] === (int) $data['warehouse_id']) {
            return back()->withErrors(['to_warehouse_id' => 'Kho đích phải khác kho nguồn.'])->withInput();
        }

        // Validate serial (tùy chọn — không bắt buộc phải chọn đủ số lượng)
        $allSerialIds = [];
        foreach ($data['items'] as $index => $itemData) {
            $serialIds = $itemData['serial_ids'] ?? [];
            if (empty($serialIds)) continue;

            $duplicates = array_intersect($serialIds, $allSerialIds);
            if (! empty($duplicates)) {
                return back()->withErrors([
                    "items.{$index}.serial_ids" => 'Serial đã được chọn ở dòng khác: ' . implode(', ', $duplicates) . '.',
                ])->withInput();
            }
            $allSerialIds = array_merge($allSerialIds, $serialIds);

            $valid = ProductSerial::whereIn('id', $serialIds)
                ->where('product_id', $itemData['product_id'])
                ->where('warehouse_id', $data['warehouse_id'])
                ->where('status', SerialStatus::InStock)
                ->count();

            if ($valid !== count($serialIds)) {
                return back()->withErrors([
                    "items.{$index}.serial_ids" => 'Một số serial không hợp lệ hoặc đã xuất kho.',
                ])->withInput();
            }
        }

        // Kiểm tra tồn kho (cảnh báo sớm trước khi confirm)
        $isProjectExit = in_array($purpose, ['project_cost', 'project_transfer']) || $data['item_usage_type'] === 'project';
        $stockErrors = $this->checkStockAvailability(
            $data['items'],
            (int) $data['warehouse_id'],
            $isProjectExit,
            isset($data['project_id']) ? (int) $data['project_id'] : null
        );
        if (! empty($stockErrors)) {
            return back()->withErrors(['items' => implode(' | ', $stockErrors)])->withInput();
        }

        $poIds = $purpose === 'project_cost' ? array_values(array_unique(array_filter($data['purchase_order_ids'] ?? []))) : [];

        try {
            $exit = DB::transaction(function () use ($data, $purpose, $requiresProject, $poIds, $confirm, $post, &$warnings) {
            $exit = StockExit::create([
                'code'              => $data['code'],
                'warehouse_id'      => $data['warehouse_id'],
                'to_warehouse_id'   => $purpose === 'project_transfer' ? ($data['to_warehouse_id'] ?? null) : null,
                'customer_id'       => $data['customer_id'] ?? null,
                'order_id'          => $data['order_id'] ?? null,
                'purchase_order_id' => $poIds[0] ?? null,
                'item_usage_type'   => $data['item_usage_type'],
                'issue_purpose'     => $data['issue_purpose'] ?? null,
                'cost_account'      => $data['cost_account'] ?? null,
                'posting_date'      => $data['posting_date'],
                'inventory_account' => $data['inventory_account'] ?? null,
                'project_id'        => $requiresProject ? ($data['project_id'] ?? null) : ($data['project_id'] ?? null),
                'created_by'        => auth()->id(),
                'exit_date'         => $data['exit_date'],
                'reason'            => $data['reason'] ?? null,
                'notes'             => $data['notes'] ?? null,
            ]);

            if ($poIds) {
                $exit->purchaseOrders()->attach($poIds);
            }

            $expected = new StockExitExpectedCost();
            foreach ($data['items'] as $itemData) {
                $exitItem = $exit->items()->create([
                    'product_id'    => $itemData['product_id'],
                    'order_item_id' => in_array($purpose, ['sale_delivery', 'project_cost']) ? ($itemData['order_item_id'] ?? null) : null,
                    'quantity'      => $itemData['quantity'],
                    // Giá vốn dự kiến do backend tính — bỏ qua unit_price client gửi lên
                    'unit_price'    => $expected->unitCost((int) $itemData['product_id'], (int) $exit->warehouse_id,
                                           (float) $itemData['quantity'], $exit->issue_purpose, $exit->project_id),
                    'counter_account_code' => $itemData['counter_account_code'] ?? null,
                    'partner_type'  => $itemData['partner_type'] ?? null,
                    'partner_id'    => $itemData['partner_id'] ?? null,
                ]);

                if (! empty($itemData['serial_ids'])) {
                    ProductSerial::whereIn('id', $itemData['serial_ids'])
                        ->update(['stock_exit_item_id' => $exitItem->id]);
                }
            }

                // Lưu & Xác nhận: lỗi xác nhận (tồn kho, kỳ khóa, bút toán...) → rollback cả phiếu
                if ($confirm) $warnings = $this->stockService->confirmExit($exit->fresh()) ?? [];
                if ($post) app(VoucherJournalPostingService::class)->postFor('stock_exit', $exit->id);
                return $exit;
            });
        } catch (QueryException $e) {
            report($e); // lỗi CSDL: không hiện câu SQL cho người dùng
            return back()->withErrors(['confirm' => 'Lỗi ghi dữ liệu, toàn bộ thao tác đã được hủy. Liên hệ quản trị hệ thống.'])->withInput();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()])->withInput();
        }

        return $this->afterSave($exit, $confirm, $post, $warnings, 'tạo');
    }

    public function show(StockExit $stockExit): Response
    {
        $stockExit->load(['warehouse', 'customer', 'order', 'purchaseOrders', 'creator', 'project', 'items.product' => fn ($q) => $q->withTrashed(), 'items.serials']);

        $lineAccounts = app(\App\Services\Inventory\StockExitLineAccounts::class)->forExit($stockExit);

        return Inertia::render('Warehouse/StockExits/Show', [
            'hasOrderContract' => $this->orderHasContract($stockExit->order_id),
            'journalEntries'   => app(VoucherJournalPostingService::class)->listFor('stock_exit', $stockExit->id),
            'postedLocked'     => VoucherJournalPostingService::reverseBlockedReason(auth()->user(), 'stock_exit', $stockExit->id) !== null,
            'exit' => [
                'id'           => $stockExit->id,
                'code'         => $stockExit->code,
                'exit_date'    => $stockExit->exit_date->format('d/m/Y'),
                'exit_date_raw' => $stockExit->exit_date->format('Y-m-d'),
                'posting_date' => $stockExit->postingDate()->format('d/m/Y'),
                'issue_purpose' => $stockExit->issue_purpose,
                'debit_account' => $this->accountLabel($stockExit->cost_account),
                'can_recall'   => $stockExit->isRecallable(),
                'status'       => $stockExit->status->value,
                'status_label' => $stockExit->status->label(),
                'was_ever_confirmed' => $stockExit->wasEverConfirmed(),
                'status_color' => $stockExit->status->color(),
                'warehouse'    => ['name' => $stockExit->warehouse->name],
                'customer'     => $stockExit->customer ? ['name' => $stockExit->customer->name] : null,
                'order'         => $stockExit->order ? [
                    'id'           => $stockExit->order->id,
                    'code'         => $stockExit->order->code,
                    'status_label' => $stockExit->order->status->label(),
                    'status_color' => $stockExit->order->status->color(),
                ] : null,
                'purchase_orders' => $stockExit->purchaseOrders->map(fn ($po) => [
                    'id'   => $po->id,
                    'code' => $po->code,
                ])->values()->all(),
                'item_usage_type'       => $stockExit->item_usage_type?->value ?? 'commercial',
                'item_usage_type_label' => $stockExit->item_usage_type?->label() ?? 'Bán thương mại',
                'project'      => $stockExit->project ? [
                    'id'   => $stockExit->project->id,
                    'code' => $stockExit->project->code,
                    'name' => $stockExit->project->name,
                ] : null,
                'reason'       => $stockExit->reason,
                'creator'      => ['name' => $stockExit->creator->name],
                'notes'        => $stockExit->notes,
                'items'        => $stockExit->items->values()->map(fn ($item, $k) => [
                    'id'           => $item->id,
                    'debit_account'  => $lineAccounts[$k]['debit_name'] ?? null,
                    'credit_account' => $lineAccounts[$k]['credit_name'] ?? null,
                    'accounts_unresolved' => $lineAccounts[$k]['unresolved'] ?? false,
                    'partner'        => $lineAccounts[$k]['partner'] ?? \App\Services\Inventory\LinePartnerRules::label($item->partner_type, $item->partner_id),
                    'product_code' => $item->product->code,
                    'product_name' => $item->product->name,
                    'unit'         => $item->product->unit,
                    'quantity'     => $item->quantity,
                    'unit_price'   => $item->unit_price,
                    'source_cost'  => $item->source_cost !== null ? (float) $item->source_cost : null,
                    'total_cost'   => $item->total_cost !== null ? (float) $item->total_cost : null,
                    'cost_source'  => $item->cost_source,
                    'counter_account' => $this->accountLabel($item->counter_account_code),
                    'total'        => $item->bookedAmount(),
                    'serials'      => $item->serials->map(fn ($s) => [
                        'id'           => $s->id,
                        'serial_number' => $s->serial_number,
                        'status'       => $s->status->value,
                        'status_label' => $s->status->label(),
                        'status_color' => $s->status->color(),
                    ]),
                ]),
            ],
        ]);
    }

    public function edit(StockExit $stockExit): Response|RedirectResponse
    {
        if ($stockExit->status !== StockExitStatus::Draft) {
            return redirect()->route('warehouse.stock-exits.show', $stockExit)
                ->with('error', 'Chỉ có thể sửa phiếu ở trạng thái nháp.');
        }

        $stockExit->load(['customer', 'project', 'purchaseOrders', 'items.product', 'items.serials']);

        return Inertia::render('Warehouse/StockExits/Form', [
            'exit'       => [
                'id'                   => $stockExit->id,
                'code'                 => $stockExit->code,
                'exit_date'            => $stockExit->exit_date->format('Y-m-d'),
                'warehouse_id'         => $stockExit->warehouse_id,
                'to_warehouse_id'      => $stockExit->to_warehouse_id,
                'customer_id'          => $stockExit->customer_id,
                'customer_name'        => $stockExit->customer?->name ?? '',
                'customer_code'        => $stockExit->customer?->code ?? '',
                'order_id'             => $stockExit->order_id,
                'purchase_order_ids'   => $stockExit->purchaseOrders->pluck('id')->toArray(),
                'item_usage_type'      => $stockExit->item_usage_type?->value ?? 'commercial',
                'project_id'           => $stockExit->project_id,
                'project_name'         => $stockExit->project?->name ?? '',
                'project_code'         => $stockExit->project?->code ?? '',
                'issue_purpose'        => $stockExit->issue_purpose,
                'posting_date'         => $stockExit->postingDate()->format('Y-m-d'),
                'cost_account'         => $stockExit->cost_account,
                'cost_account_name'    => $this->accountLabel($stockExit->cost_account),
                'code_locked'          => $stockExit->wasEverConfirmed(),
                'reason'               => $stockExit->reason,
                'notes'                => $stockExit->notes,
                'items'           => $stockExit->items->map(fn ($item) => [
                    'product_id'      => $item->product_id,
                    'order_item_id'   => $item->order_item_id,
                    'product_name'    => $item->product?->name ?? '',
                    'product_code'    => $item->product?->code ?? '',
                    'product_unit'    => $item->product?->unit ?? '',
                    'has_serial'      => (bool) ($item->product?->has_serial ?? false),
                    // PG trả decimal dạng "2.00" → rule integer khi lưu lại sẽ báo lỗi; SL phiếu xuất luôn nguyên
                    'quantity'        => (int) $item->quantity,
                    'unit_price'      => (float) $item->unit_price,
                    'serial_ids'      => $item->serials->pluck('id')->toArray(),
                    'counter_account_code' => $item->counter_account_code,
                    'counter_account_name' => $this->accountLabel($item->counter_account_code),
                    'partner_type'    => $item->partner_type,
                    'partner_id'      => $item->partner_id,
                    'partner_name'    => \App\Services\Inventory\LinePartnerRules::label($item->partner_type, $item->partner_id),
                ])->values(),
            ],
            'warehouses'    => Warehouse::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'serials'       => ProductSerial::where('status', SerialStatus::InStock)
                ->get(['id', 'product_id', 'warehouse_id', 'serial_number']),
            'orders'        => $this->pendingOrdersForDropdown(),
            'usageTypes'    => collect(ItemUsageType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ])->all(),
            'issuePurposes' => $this->issuePurposesForDropdown(),
            'canConfirm'    => auth()->user()->can('warehouse.stock_exits.confirm'),
            'canPost'       => auth()->user()->can('warehouse.stock_exits.confirm') && VoucherJournalPostingService::canPost(auth()->user()),
        ]);
    }

    private function accountLabel(?string $code): ?string
    {
        if (! $code) return null;
        $name = \App\Models\AccountCode::where('code', $code)->value('name');
        return $name ? "{$code} - {$name}" : $code;
    }

    public function update(Request $request, StockExit $stockExit): RedirectResponse
    {
        if ($stockExit->status !== StockExitStatus::Draft) {
            return back()->with('error', 'Chỉ có thể sửa phiếu ở trạng thái nháp.');
        }

        $data = $request->validate([
            'code'                    => ['required', 'string', Rule::unique('stock_exits', 'code')->ignore($stockExit->id), new \App\Rules\DocumentCodeNotIssued('XK-', $stockExit->id)],
            'warehouse_id'            => ['required', 'exists:warehouses,id'],
            'customer_id'             => ['nullable', 'exists:customers,id'],
            'order_id'                => ['nullable', 'exists:orders,id'],
            'purchase_order_ids'      => ['nullable', 'array'],
            'purchase_order_ids.*'    => ['integer', 'exists:purchase_orders,id'],
            'item_usage_type'         => ['required', 'string', 'in:commercial,project'],
            'issue_purpose'           => ['nullable', 'string', 'in:project_cost,project_transfer,sale_delivery,selling_expense,admin_expense,internal_use,other'],
            'to_warehouse_id'         => ['nullable', 'exists:warehouses,id'],
            'project_id'              => ['nullable', 'exists:projects,id'],
            'exit_date'               => ['required', 'date'],
            'reason'                  => ['nullable', 'string', 'max:255'],
            'notes'                   => ['nullable', 'string'],
            'items'                   => ['required', 'array', 'min:1'],
            'items.*.product_id'      => ['required', 'exists:products,id'],
            'items.*.order_item_id'   => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.quantity'        => ['required', 'integer', 'min:1'],
            'items.*.unit_price'      => ['nullable', 'numeric', 'min:0'],
            'items.*.serial_ids'      => ['sometimes', 'nullable', 'array'],
            'items.*.serial_ids.*'    => ['integer', 'exists:product_serials,id'],
        ] + \App\Services\Inventory\StockExitManualFields::RULES);

        $purpose = $data['issue_purpose'] ?? null;
        $data    = \App\Services\Inventory\StockExitManualFields::normalize($data, $purpose);
        [$confirm, $post] = $this->wantsConfirm($request);
        $warnings = [];
        $everConfirmed = $stockExit->wasEverConfirmed();
        if ($everConfirmed) {
            $data['code'] = $stockExit->code; // phiếu đã từng xác nhận (thu hồi để sửa) → giữ nguyên mã
        }

        if (empty($data['order_id'])) {
            $resolved = $this->resolveOrderIdFromItems($data['items']);
            if ($resolved === false) {
                return back()->withErrors(['order_id' => 'Các dòng hàng đang trỏ tới nhiều đơn hàng bán khác nhau — vui lòng chọn đơn hàng rõ ràng.'])->withInput();
            }
            $data['order_id'] = $resolved;
        }

        $requiresProject = in_array($purpose, ['project_cost', 'project_transfer']) || $data['item_usage_type'] === 'project';
        if ($requiresProject && empty($data['project_id'])) {
            return back()->withErrors(['project_id' => 'Vui lòng chọn dự án khi xuất hàng cho dự án.'])->withInput();
        }
        if ($purpose === 'project_transfer' && empty($data['to_warehouse_id'])) {
            return back()->withErrors(['to_warehouse_id' => 'Vui lòng chọn kho đích khi điều chuyển sang kho dự án.'])->withInput();
        }
        if ($purpose === 'project_transfer' && !empty($data['to_warehouse_id'])
            && (int) $data['to_warehouse_id'] === (int) $data['warehouse_id']) {
            return back()->withErrors(['to_warehouse_id' => 'Kho đích phải khác kho nguồn.'])->withInput();
        }

        $allSerialIds = [];
        foreach ($data['items'] as $index => $itemData) {
            $serialIds = $itemData['serial_ids'] ?? [];
            if (empty($serialIds)) continue;

            $duplicates = array_intersect($serialIds, $allSerialIds);
            if (! empty($duplicates)) {
                return back()->withErrors([
                    "items.{$index}.serial_ids" => 'Serial đã được chọn ở dòng khác: ' . implode(', ', $duplicates) . '.',
                ])->withInput();
            }
            $allSerialIds = array_merge($allSerialIds, $serialIds);

            $valid = ProductSerial::whereIn('id', $serialIds)
                ->where('product_id', $itemData['product_id'])
                ->where('warehouse_id', $data['warehouse_id'])
                ->where('status', SerialStatus::InStock)
                ->count();

            if ($valid !== count($serialIds)) {
                return back()->withErrors([
                    "items.{$index}.serial_ids" => 'Một số serial không hợp lệ hoặc đã xuất kho.',
                ])->withInput();
            }
        }

        // Kiểm tra tồn kho
        $isProjectExit = in_array($purpose, ['project_cost', 'project_transfer']) || $data['item_usage_type'] === 'project';
        $stockErrors = $this->checkStockAvailability(
            $data['items'],
            (int) $data['warehouse_id'],
            $isProjectExit,
            isset($data['project_id']) ? (int) $data['project_id'] : null
        );
        if (! empty($stockErrors)) {
            return back()->withErrors(['items' => implode(' | ', $stockErrors)])->withInput();
        }

        try {
        DB::transaction(function () use ($data, $stockExit, $purpose, $confirm, $post, &$warnings, $everConfirmed) {
            $oldItemIds = $stockExit->items->pluck('id');
            ProductSerial::whereIn('stock_exit_item_id', $oldItemIds)
                ->update(['stock_exit_item_id' => null]);
            // Phiếu đã từng xác nhận: giữ ID dòng + lịch sử phân bổ (truy vết movement); phiếu mới: ghi lại toàn bộ như cũ
            $writer = $everConfirmed ? new \App\Services\Inventory\StockExitItemWriter($stockExit) : null;
            if (! $writer) {
                StockExitItemLotAllocation::whereIn('stock_exit_item_id', $oldItemIds)->delete();
                $stockExit->items()->delete();
            }

            $isProject = in_array($purpose, ['project_cost', 'project_transfer']) || $data['item_usage_type'] === 'project';
            $poIds     = $purpose === 'project_cost' ? array_values(array_unique(array_filter($data['purchase_order_ids'] ?? []))) : [];

            $stockExit->update([
                'code'              => $data['code'],
                'warehouse_id'      => $data['warehouse_id'],
                'to_warehouse_id'   => $purpose === 'project_transfer' ? ($data['to_warehouse_id'] ?? null) : null,
                'customer_id'       => $data['customer_id'] ?? null,
                'order_id'          => $data['order_id'] ?? null,
                'purchase_order_id' => $poIds[0] ?? null,
                'item_usage_type'   => $data['item_usage_type'],
                'issue_purpose'     => $purpose,
                // Xuất khác / dùng nội bộ: dự án không bắt buộc (chỉ là chiều theo dõi trên bút toán)
                'project_id'        => $isProject || in_array($purpose, StockExit::MANUAL_ACCOUNT_PURPOSES, true) ? ($data['project_id'] ?? null) : null,
                'exit_date'         => $data['exit_date'],
                'posting_date'      => $data['posting_date'],
                'cost_account'      => $data['cost_account'],
                'reason'            => $data['reason'] ?? null,
                'notes'             => $data['notes'] ?? null,
            ]);

            $stockExit->purchaseOrders()->sync($poIds);

            $expected = new StockExitExpectedCost();
            foreach ($data['items'] as $itemData) {
                $attrs = [
                    'product_id'    => $itemData['product_id'],
                    'order_item_id' => in_array($purpose, ['sale_delivery', 'project_cost']) ? ($itemData['order_item_id'] ?? null) : null,
                    'quantity'      => $itemData['quantity'],
                    // Giá vốn dự kiến do backend tính — bỏ qua unit_price client gửi lên
                    'unit_price'    => $expected->unitCost((int) $itemData['product_id'], (int) $stockExit->warehouse_id,
                                           (float) $itemData['quantity'], $stockExit->issue_purpose, $stockExit->project_id),
                    'counter_account_code' => $itemData['counter_account_code'] ?? null,
                    'partner_type'  => $itemData['partner_type'] ?? null,
                    'partner_id'    => $itemData['partner_id'] ?? null,
                ];
                $exitItem = $writer ? $writer->put($attrs) : $stockExit->items()->create($attrs);

                if (! empty($itemData['serial_ids'])) {
                    ProductSerial::whereIn('id', $itemData['serial_ids'])
                        ->update(['stock_exit_item_id' => $exitItem->id]);
                }
            }
            $writer?->finish();

            if ($confirm) $warnings = $this->stockService->confirmExit($stockExit->fresh()) ?? [];
            if ($post) app(VoucherJournalPostingService::class)->postFor('stock_exit', $stockExit->id);
        });
        } catch (QueryException $e) {
            report($e); // lỗi CSDL: không hiện câu SQL cho người dùng
            return back()->withErrors(['confirm' => 'Lỗi ghi dữ liệu, toàn bộ thao tác đã được hủy. Liên hệ quản trị hệ thống.'])->withInput();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()])->withInput();
        }

        return $this->afterSave($stockExit, $confirm, $post, $warnings, 'cập nhật');
    }

    /** Thông báo sau lưu; giữ cảnh báo đồng bộ đơn hàng (confirmExit trả về) giống nút Xác nhận riêng. */
    private function afterSave(StockExit $exit, bool $confirm, bool $post, array $warnings, string $verb): RedirectResponse
    {
        $msg = $post ? "Đã {$verb}, xác nhận và ghi sổ phiếu xuất kho."
            : ($confirm ? "Đã {$verb} và xác nhận phiếu xuất kho." : ($verb === 'tạo' ? 'Đã lưu nháp phiếu xuất kho.' : 'Đã cập nhật phiếu xuất kho.'));
        $redirect = redirect()->route('warehouse.stock-exits.show', $exit);

        return $warnings
            ? $redirect->with('warning', $msg . ' Cảnh báo: ' . implode(' | ', $warnings))
            : $redirect->with('success', $msg);
    }

    /**
     * [confirm, post]: "Lưu & Xác nhận" cần quyền xác nhận phiếu;
     * "Lưu, xác nhận & ghi sổ" cần thêm quyền ghi sổ bút toán — không tự ghi sổ thay người không có quyền.
     */
    private function wantsConfirm(Request $request): array
    {
        $post = $request->boolean('post');
        if (! $post && ! $request->boolean('confirm')) return [false, false];
        abort_unless($request->user()->can('warehouse.stock_exits.confirm'), 403, 'Bạn không có quyền xác nhận phiếu xuất kho.');
        abort_if($post && ! VoucherJournalPostingService::canPost($request->user()), 403, 'Bạn không có quyền ghi sổ bút toán.');
        return [true, $post];
    }

    /** Thu hồi phiếu xuất đã xác nhận về nháp để sửa (chỉ mục đích không gắn đơn bán / dự án). */
    public function recall(StockExit $stockExit): RedirectResponse
    {
        // Thu hồi đảo bút toán ĐÃ GHI SỔ → cần cùng mức quyền với ghi sổ (kiểm tra trong transaction có khóa)
        try {
            VoucherJournalPostingService::guardReversal(auth()->user(), 'stock_exit', StockExit::class, $stockExit->id,
                fn () => $this->stockService->recallExit($stockExit->refresh()));
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('warehouse.stock-exits.edit', $stockExit)
            ->with('success', 'Đã thu hồi phiếu xuất về nháp — kho, giá vốn và bút toán đã được đảo. Sửa xong bấm Lưu & Xác nhận.');
    }

    public function pdf(StockExit $stockExit)
    {
        $stockExit->load(['warehouse', 'customer', 'order', 'creator', 'project', 'items.product' => fn ($q) => $q->withTrashed(), 'items.serials']);
        $lineAccounts = app(\App\Services\Inventory\StockExitLineAccounts::class)->forExit($stockExit);
        $pdf = Pdf::loadView('pdf.stock_exit', compact('stockExit', 'lineAccounts'))->setPaper('a4', 'portrait');
        return $pdf->stream("PhieuXuatKho-{$stockExit->code}.pdf");
    }

    public function confirm(StockExit $stockExit): RedirectResponse
    {
        try {
            $warnings = $this->stockService->confirmExit($stockExit);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($warnings) {
            $warningMsg = 'Đã xác nhận xuất kho. Cảnh báo: ' . implode(' | ', $warnings);
            return back()->with('warning', $warningMsg);
        }

        return back()->with('success', 'Đã xác nhận phiếu xuất kho.');
    }

    public function cancel(StockExit $stockExit): RedirectResponse
    {
        try {
            VoucherJournalPostingService::guardReversal(auth()->user(), 'stock_exit', StockExit::class, $stockExit->id,
                fn () => $this->stockService->cancelExit($stockExit->refresh()));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã hủy phiếu xuất kho.');
    }

    public function editDate(Request $request, StockExit $stockExit, StockExitDateService $service): RedirectResponse
    {
        $data = $request->validate([
            'new_date' => ['required', 'date'],
            'reason'   => ['required', 'string', 'max:255'],
        ]);

        try {
            VoucherJournalPostingService::guardReversal($request->user(), 'stock_exit', StockExit::class, $stockExit->id,
                fn () => $service->updateExitDate($stockExit->refresh(), $data['new_date'], $data['reason'], $request->user()));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã cập nhật ngày xuất kho.');
    }

    public function destroy(StockExit $stockExit): RedirectResponse
    {
        if (! in_array($stockExit->status, [StockExitStatus::Draft, StockExitStatus::Cancelled])) {
            return back()->with('error', 'Chỉ có thể xóa phiếu ở trạng thái nháp hoặc đã hủy.');
        }

        // V7-A: phiếu đã từng xác nhận không được xóa vật lý (kể cả admin) — giữ ở trạng thái Hủy để bảo toàn lịch sử
        if ($stockExit->wasEverConfirmed()) {
            return back()->with('error',
                "Không thể xóa phiếu {$stockExit->code}: phiếu đã từng được xác nhận (có biến động kho/bút toán). " .
                'Phiếu được giữ lại để lưu lịch sử — nếu không dùng nữa, hãy Hủy phiếu.');
        }

        try {
            DB::transaction(function () use ($stockExit) {
                // Khóa header, chặn xóa song song / xóa phiếu vừa đổi trạng thái
                $locked = StockExit::whereKey($stockExit->id)->lockForUpdate()->first();
                if (! $locked || ! in_array($locked->status, [StockExitStatus::Draft, StockExitStatus::Cancelled], true)) {
                    throw new \RuntimeException('Phiếu xuất đã thay đổi trạng thái, vui lòng tải lại trang.');
                }

                // Đảo journal chưa reversed (e.g. sau cancel nhưng reversal thất bại) — lỗi thì hủy toàn bộ thao tác xóa
                $postedJournal = JournalEntry::where('reference_type', 'stock_exit')
                    ->where('reference_id', $stockExit->id)
                    ->where('status', 'posted')
                    ->whereRaw("description NOT LIKE 'Đảo:%'")
                    ->first();
                if ($postedJournal) {
                    $this->accounting->reverse($postedJournal, "Dọn dẹp: xóa phiếu xuất kho {$stockExit->code}");
                }

                $itemIds = $stockExit->items()->pluck('id');
                ProductSerial::whereIn('stock_exit_item_id', $itemIds)
                    ->update(['stock_exit_item_id' => null]);
                ProjectWipEntry::where('source_type', StockExit::class)
                    ->where('source_id', $stockExit->id)
                    ->delete();
                StockExitItemLotAllocation::whereIn('stock_exit_item_id', $itemIds)->delete();
                $stockExit->items()->delete();

                // Void tất cả movements còn active trước khi xóa exit để tránh orphan movements
                // (cancelExit tạo reversal movements mới chứ không void originals, nên cả hai nhóm phải được void ở đây)
                StockMovement::where('source_type', StockExit::class)
                    ->where('source_id', $stockExit->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'voided',
                        'notes'  => DB::raw("COALESCE(notes, '') || ' [voided: parent exit deleted]'"),
                    ]);

                $stockExit->delete();
            });
        } catch (\RuntimeException $e) {
            return back()->with('error', 'Không thể xóa phiếu xuất kho: ' . $e->getMessage());
        } catch (\Throwable $e) {
            \Log::error("Destroy phiếu xuất kho thất bại: " . $e->getMessage(), ['exception' => $e]);
            return back()->with('error', 'Không thể xóa phiếu xuất kho do lỗi hệ thống. Vui lòng liên hệ quản trị.');
        }

        return redirect()->route('warehouse.stock-exits.index')
            ->with('success', 'Đã xóa phiếu xuất kho.');
    }
}

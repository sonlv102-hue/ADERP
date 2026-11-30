<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventoryVoucherPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Xem trước bút toán + biến động tồn kho (chỉ đọc) cho phiếu nhập thủ công / phiếu xuất kho. */
class InventoryVoucherPreviewController extends Controller
{
    private const ITEM_RULES = [
        'items'              => ['required', 'array', 'min:1', 'max:200'],
        'items.*.product_id' => ['nullable', 'integer'],
        'items.*.quantity'   => ['nullable', 'numeric', 'min:0'],
        'items.*.counter_account_code' => ['nullable', 'string', 'max:20'],
        'warehouse_id'       => ['required', 'integer'],
        'posting_date'       => ['nullable', 'date'],
        'code'               => ['nullable', 'string', 'max:50'],
    ];

    public function entry(Request $request, InventoryVoucherPreviewService $preview): JsonResponse
    {
        $data = $request->validate(self::ITEM_RULES + [
            'kind' => ['required', 'in:purchase,project_return,other'], 'entry_date' => ['required', 'date'],
            'supplier_id' => ['nullable', 'integer'], 'project_id' => ['nullable', 'integer'],
            'credit_account_code' => ['nullable', 'string', 'max:20'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'], 'items.*.tax_rate' => ['nullable', 'numeric'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json($preview->entry($data));
    }

    public function exit(Request $request, InventoryVoucherPreviewService $preview): JsonResponse
    {
        $data = $request->validate(self::ITEM_RULES + [
            'issue_purpose' => ['nullable', 'string', 'max:30'], 'exit_date' => ['required', 'date'],
            'item_usage_type' => ['nullable', 'in:commercial,project'], 'customer_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer'], 'cost_account' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json($preview->exit($data));
    }
}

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
        'items.*.partner_type' => ['nullable', 'in:customer,supplier,employee'],
        'items.*.partner_id' => ['nullable', 'integer'],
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

    /** TK Nợ/Có + cấu hình đối tượng của từng dòng trên form phiếu xuất (chỉ đọc). */
    public function exitLineAccounts(Request $request, InventoryVoucherPreviewService $preview): JsonResponse
    {
        $data = $request->validate([
            'issue_purpose' => ['nullable', 'string', 'max:30'], 'item_usage_type' => ['nullable', 'in:commercial,project'],
            'cost_account' => ['nullable', 'string', 'max:20'], 'warehouse_id' => ['nullable', 'integer'],
            'items' => ['array', 'max:200'], 'items.*.product_id' => ['nullable', 'integer'],
            'items.*.counter_account_code' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json(['lines' => $preview->exitLineAccounts($data)]);
    }

    /** Cấu hình đối tượng kế toán của các TK (form phiếu nhập khác): { code: {type, required} }. */
    public function partnerRules(Request $request): JsonResponse
    {
        $codes = $request->validate(['codes' => ['array', 'max:200'], 'codes.*' => ['string', 'max:20']])['codes'] ?? [];

        return response()->json(\App\Models\AccountCode::whereIn('code', array_unique($codes))->whereNotNull('partner_type')
            ->get(['code', 'partner_type', 'partner_required'])
            ->mapWithKeys(fn ($a) => [$a->code => ['type' => $a->partner_type, 'required' => (bool) $a->partner_required]]));
    }
}

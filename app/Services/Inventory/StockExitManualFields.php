<?php

namespace App\Services\Inventory;

use App\Models\StockExit;

/**
 * Chuẩn hóa phần "kế toán tự chọn" trên phiếu xuất (MANUAL_INVENTORY_TRANSACTION_V1):
 *  - Xuất khác / Dùng nội bộ: bắt buộc TK Nợ chung (cost_account); từng dòng có thể chọn TK riêng.
 *    Không gắn dự án (xuất cho dự án dùng mục đích "Xuất dùng cho dự án").
 *  - Mục đích khác: TK Nợ theo cấu hình hệ thống — bỏ cost_account / TK dòng do client gửi.
 *  - Ngày hạch toán mặc định = ngày chứng từ.
 */
class StockExitManualFields
{
    public const RULES = [
        'cost_account'                 => ['nullable', 'string', 'max:20'],
        'posting_date'                 => ['nullable', 'date'],
        'items.*.counter_account_code' => ['nullable', 'string', 'max:20'],
    ];

    public static function normalize(array $data, ?string $purpose): array
    {
        $manual = in_array($purpose, StockExit::MANUAL_ACCOUNT_PURPOSES, true);
        $data['posting_date'] = $data['posting_date'] ?? $data['exit_date'];

        if (! $manual) {
            $data['cost_account'] = null;
            foreach ($data['items'] as $i => $item) {
                $data['items'][$i]['counter_account_code'] = null;
            }

            return $data;
        }

        if (($data['item_usage_type'] ?? null) === 'project') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'item_usage_type' => 'Xuất khác / Dùng nội bộ không gắn dự án. Hàng xuất cho dự án dùng mục đích "Xuất dùng cho dự án".',
            ]);
        }
        $data['project_id'] = null;
        $ctx = ['direction' => 'exit', 'customer_id' => $data['customer_id'] ?? null, 'project_id' => null];
        CounterAccountRules::assert($data['cost_account'] ?? null, 'cost_account', $ctx);
        foreach ($data['items'] as $i => $item) {
            $code = $item['counter_account_code'] ?? null;
            $data['items'][$i]['counter_account_code'] = $code ?: null;
            if ($code) {
                CounterAccountRules::assert($code, "items.{$i}.counter_account_code", $ctx);
            }
        }

        return $data;
    }
}

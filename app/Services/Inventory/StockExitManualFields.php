<?php

namespace App\Services\Inventory;

use App\Models\StockExit;

/**
 * Chuẩn hóa phần "kế toán tự chọn" trên phiếu xuất (MANUAL_INVENTORY_TRANSACTION_V1 + UAT_PHASE_2):
 *  - Xuất khác / Dùng nội bộ: bắt buộc TK Nợ chung (cost_account); từng dòng có thể chọn TK riêng + đối tượng.
 *    Được chọn dự án (không bắt buộc): chỉ ghi chiều dự án trên dòng Nợ chi phí — không đổi TK, không tạo WIP.
 *    Hàng xuất vào chi phí dở dang dự án (Nợ 154) vẫn phải dùng mục đích "Xuất dùng cho dự án".
 *  - Mục đích khác: TK Nợ theo cấu hình hệ thống — bỏ cost_account / TK dòng / đối tượng dòng do client gửi.
 *  - Ngày hạch toán mặc định = ngày chứng từ.
 */
class StockExitManualFields
{
    public const RULES = [
        'cost_account'                 => ['nullable', 'string', 'max:20'],
        'posting_date'                 => ['nullable', 'date'],
        'items.*.counter_account_code' => ['nullable', 'string', 'max:20'],
        'items.*.partner_type'         => ['nullable', 'string', 'in:customer,supplier,employee'],
        'items.*.partner_id'           => ['nullable', 'integer'],
    ];

    public static function normalize(array $data, ?string $purpose): array
    {
        $manual = in_array($purpose, StockExit::MANUAL_ACCOUNT_PURPOSES, true);
        $data['posting_date'] = $data['posting_date'] ?? $data['exit_date'];

        if (! $manual) {
            $data['cost_account'] = null;
            foreach ($data['items'] as $i => $item) {
                $data['items'][$i]['counter_account_code'] = null;
                $data['items'][$i]['partner_type'] = null;
                $data['items'][$i]['partner_id'] = null;
            }

            return $data;
        }

        if (($data['item_usage_type'] ?? null) === 'project') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'item_usage_type' => 'Xuất khác / Dùng nội bộ không ghi chi phí dở dang dự án. Hàng xuất cho dự án qua TK 154 dùng mục đích "Xuất dùng cho dự án".',
            ]);
        }
        $projectId = ! empty($data['project_id']) ? (int) $data['project_id'] : null;
        $data['project_id'] = $projectId;
        $header = $data['cost_account'] ?? null;

        foreach ($data['items'] as $i => $item) {
            $code = ($item['counter_account_code'] ?? null) ?: null;
            $data['items'][$i]['counter_account_code'] = $code;
            [$type, $id] = LinePartnerRules::normalize($code ?: $header, $item['partner_type'] ?? null, $item['partner_id'] ?? null, "items.{$i}");
            $data['items'][$i]['partner_type'] = $type;
            $data['items'][$i]['partner_id'] = $id;
        }

        $ctx = ['direction' => 'exit', 'customer_id' => $data['customer_id'] ?? null, 'project_id' => $projectId];
        // TK chung 131: đủ điều kiện khi mọi dòng dùng TK chung đều đã chọn khách hàng
        $headerLines = array_filter($data['items'], fn ($it) => ! $it['counter_account_code']);
        $headerHasCustomer = $headerLines && ! array_filter($headerLines, fn ($it) => $it['partner_type'] !== 'customer');
        CounterAccountRules::assert($header, 'cost_account', $ctx + ['has_customer' => $headerHasCustomer]);
        foreach ($data['items'] as $i => $item) {
            if ($item['counter_account_code']) {
                CounterAccountRules::assert($item['counter_account_code'], "items.{$i}.counter_account_code",
                    $ctx + ['has_customer' => $item['partner_type'] === 'customer']);
            }
        }

        return $data;
    }
}

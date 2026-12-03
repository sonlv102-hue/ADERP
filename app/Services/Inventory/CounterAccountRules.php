<?php

namespace App\Services\Inventory;

use App\Models\AccountCode;
use Illuminate\Validation\ValidationException;

/**
 * Kiểm tra TK đối ứng do kế toán tự chọn trên phiếu nhập khác / xuất khác / dùng nội bộ (TK chung và TK từng dòng).
 *
 * Quy tắc (đã duyệt MANUAL_INVENTORY_TRANSACTION_V1):
 *  - TK phải tồn tại, là TK chi tiết, đang sử dụng.
 *  - Không dùng TK hàng tồn kho 15x làm đối ứng (trừ 154 — chi phí SXKD dở dang).
 *  - 154 KHÔNG bắt buộc dự án. Phiếu xuất khác có chọn dự án + Nợ 154 → phải dùng mục đích "Xuất dùng cho dự án"
 *    (để ghi WIP), tránh 154 có dự án mà thiếu WIP.
 *  - 331x (NCC): nhập → dùng loại "Mua hàng của NCC"; xuất → dùng Trả hàng NCC (phiếu kho không có đối tượng NCC).
 *  - 131x (khách hàng): bắt buộc có khách hàng (trên phiếu hoặc đối tượng của dòng). Phiếu nhập → dùng Trả hàng bán.
 *  - Đối tượng theo TK (141/334/1388...): theo cấu hình Danh mục TK — xem LinePartnerRules.
 */
class CounterAccountRules
{
    /**
     * @param array{direction: 'entry'|'exit', customer_id?: ?int, project_id?: ?int, has_customer?: bool} $ctx
     * @throws ValidationException
     */
    public static function assert(?string $code, string $field, array $ctx): void
    {
        if ($msg = self::error($code, $ctx)) {
            throw ValidationException::withMessages([$field => $msg]);
        }
    }

    public static function error(?string $code, array $ctx): ?string
    {
        if ($code === null || $code === '') {
            return 'Chọn tài khoản đối ứng.';
        }
        $acc = AccountCode::where('code', $code)->first();
        $entry = ($ctx['direction'] ?? 'exit') === 'entry';

        return match (true) {
            ! $acc                         => "TK {$code} không tồn tại trong danh mục.",
            ! $acc->is_detail              => "TK {$code} là TK tổng hợp — chọn TK chi tiết.",
            $acc->is_active === false      => "TK {$code} đang ngừng sử dụng.",
            str_starts_with($code, '15') && ! str_starts_with($code, '154')
                                           => "TK {$code} là TK hàng tồn kho — không dùng làm TK đối ứng.",
            str_starts_with($code, '331')  => $entry
                ? 'Nhập hàng của NCC (TK 331) hãy chọn loại "Mua hàng của NCC".'
                : 'Xuất trả hàng cho NCC (TK 331) hãy dùng chứng từ Trả hàng NCC.',
            str_starts_with($code, '131') && $entry
                                           => 'TK 131 cần đối tượng khách hàng — phiếu nhập kho không có khách hàng, hãy dùng chứng từ Trả hàng bán.',
            str_starts_with($code, '131') && empty($ctx['customer_id']) && empty($ctx['has_customer'])
                                           => 'TK 131 bắt buộc chọn khách hàng.',
            str_starts_with($code, '154') && ! $entry && ! empty($ctx['project_id'])
                                           => 'Xuất cho dự án (Nợ 154 có dự án) hãy dùng mục đích "Xuất dùng cho dự án" để ghi chi phí dở dang.',
            default                        => null,
        };
    }
}

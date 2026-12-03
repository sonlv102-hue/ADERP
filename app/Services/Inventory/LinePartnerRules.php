<?php

namespace App\Services\Inventory;

use App\Models\AccountCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Đối tượng kế toán theo dòng phiếu nhập/xuất thủ công, theo cấu hình của TK (account_codes.partner_type,
 * partner_required — kế toán cấu hình tại Danh mục TK). partner_type 'any' = kế toán tự chọn loại.
 *  - normalize(): khi LƯU phiếu — kiểm tra loại đúng cấu hình TK + đối tượng tồn tại; TK không theo dõi đối tượng → bỏ.
 *  - resolve():   khi DỰNG BÚT TOÁN (xác nhận / xem trước) — áp dụng tính bắt buộc; TK theo dõi khách hàng
 *                 mà dòng chưa chọn → dùng khách hàng trên phiếu (giữ quy tắc 131 cũ).
 */
class LinePartnerRules
{
    public const TYPES = ['customer' => 'khách hàng', 'supplier' => 'nhà cung cấp', 'employee' => 'nhân viên'];
    private const TABLES = ['customer' => 'customers', 'supplier' => 'suppliers', 'employee' => 'employees'];

    /** Cấu hình ban đầu đã duyệt (theo tiền tố TK) — giống migration 900257. */
    public const DEFAULTS = [['131', 'customer', true], ['331', 'supplier', true], ['141', 'employee', true],
                             ['334', 'employee', false], ['1388', 'any', false]];

    /** Áp cấu hình ban đầu cho TK CHƯA cấu hình (cài mới / seed) — không ghi đè cấu hình kế toán đã chỉnh. */
    public static function applyDefaults(): void
    {
        foreach (self::DEFAULTS as [$prefix, $type, $required]) {
            AccountCode::where('code', 'like', $prefix . '%')->whereNull('partner_type')
                ->update(['partner_type' => $type, 'partner_required' => $required]);
        }
    }

    /** @return array{type: ?string, required: bool} */
    public static function config(?string $code): array
    {
        if (! $code) {
            return ['type' => null, 'required' => false];
        }

        $acc = AccountCode::where('code', $code)->first(['code', 'partner_type', 'partner_required']);

        return ['type' => $acc?->partner_type ?: null, 'required' => (bool) ($acc?->partner_required)];
    }

    /** @return array{0: ?string, 1: ?int} */
    public static function normalize(?string $code, ?string $type, mixed $id, string $field): array
    {
        $cfg = self::config($code);
        if (! $cfg['type'] || ! $type || ! $id) {
            return [null, null];
        }
        if (! isset(self::TABLES[$type])) {
            throw ValidationException::withMessages(["{$field}.partner_type" => 'Loại đối tượng không hợp lệ.']);
        }
        if ($cfg['type'] !== 'any' && $type !== $cfg['type']) {
            throw ValidationException::withMessages(["{$field}.partner_type" =>
                "TK {$code} theo dõi đối tượng " . self::TYPES[$cfg['type']] . '.']);
        }
        if (! DB::table(self::TABLES[$type])->where('id', (int) $id)->exists()) {
            throw ValidationException::withMessages(["{$field}.partner_id" => 'Đối tượng không tồn tại.']);
        }

        return [$type, (int) $id];
    }

    /** @return array{partner_type?: string, partner_id?: int} */
    public static function resolve(string $code, ?string $type, ?int $id, ?int $headerCustomerId, string $label): array
    {
        $cfg = self::config($code);
        if (! $cfg['type']) {
            return [];
        }
        if ((! $type || ! $id) && $cfg['type'] === 'customer' && $headerCustomerId) {
            [$type, $id] = ['customer', $headerCustomerId];
        }
        if ($type && $id) {
            if ($cfg['type'] !== 'any' && $type !== $cfg['type']) {
                throw new RuntimeException("{$label}: TK {$code} theo dõi đối tượng " . self::TYPES[$cfg['type']] . '.');
            }

            return ['partner_type' => $type, 'partner_id' => (int) $id];
        }
        if ($cfg['required']) {
            $what = $cfg['type'] === 'any' ? 'đối tượng' : 'đối tượng ' . self::TYPES[$cfg['type']];
            throw new RuntimeException("{$label}: TK {$code} bắt buộc chọn {$what}.");
        }

        return [];
    }

    /** Tên hiển thị "Mã - Tên" của đối tượng (kể cả đã xóa mềm). */
    public static function label(?string $type, mixed $id): ?string
    {
        if (! $type || ! $id || ! isset(self::TABLES[$type])) {
            return null;
        }
        $row = DB::table(self::TABLES[$type])->where('id', (int) $id)->first(['code', 'name']);

        return $row ? trim(($row->code ? $row->code . ' - ' : '') . $row->name) : null;
    }
}

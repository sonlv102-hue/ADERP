<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1_UAT_PHASE_2 (Owner duyệt 2026-12-04):
 *  - account_codes.partner_type (customer|supplier|employee|any) + partner_required: kế toán cấu hình
 *    loại đối tượng theo dõi của TK. Hiện chỉ áp dụng cho phiếu nhập/xuất kho thủ công.
 *  - stock_entry_items / stock_exit_items: đối tượng kế toán theo từng dòng (partner_type + partner_id).
 *  - stock_exit_items.posted_debit_account / posted_credit_account: TK Nợ/Có ĐÃ HẠCH TOÁN của dòng (chốt khi
 *    xác nhận) để hiển thị đúng sau này dù TK kho của sản phẩm đổi. Phiếu cũ để NULL (đọc từ bút toán).
 * Cấu hình ban đầu theo phương án đã duyệt: 131 KH (bắt buộc), 331 NCC (bắt buộc), 141 NV (bắt buộc),
 * 334 NV (không bắt buộc), 1388 tự chọn (không bắt buộc). Không đổi dữ liệu chứng từ/bút toán.
 */
return new class extends Migration
{
    private const INITIAL = [
        ['131', 'customer', true],
        ['331', 'supplier', true],
        ['141', 'employee', true],
        ['334', 'employee', false],
        ['1388', 'any', false],
    ];

    public function up(): void
    {
        Schema::table('account_codes', function (Blueprint $t) {
            $t->string('partner_type', 20)->nullable();
            $t->boolean('partner_required')->default(false);
        });
        Schema::table('stock_entry_items', function (Blueprint $t) {
            $t->string('partner_type', 20)->nullable();
            $t->unsignedBigInteger('partner_id')->nullable();
        });
        Schema::table('stock_exit_items', function (Blueprint $t) {
            $t->string('partner_type', 20)->nullable();
            $t->unsignedBigInteger('partner_id')->nullable();
            $t->string('posted_debit_account', 20)->nullable();
            $t->string('posted_credit_account', 20)->nullable();
        });

        foreach (self::INITIAL as [$prefix, $type, $required]) {
            DB::table('account_codes')->where('code', 'like', $prefix . '%')
                ->update(['partner_type' => $type, 'partner_required' => $required]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_exit_items', fn (Blueprint $t) => $t->dropColumn(['partner_type', 'partner_id', 'posted_debit_account', 'posted_credit_account']));
        Schema::table('stock_entry_items', fn (Blueprint $t) => $t->dropColumn(['partner_type', 'partner_id']));
        Schema::table('account_codes', fn (Blueprint $t) => $t->dropColumn(['partner_type', 'partner_required']));
    }
};

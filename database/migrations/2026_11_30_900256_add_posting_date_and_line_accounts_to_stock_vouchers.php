<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1:
 *  - posting_date: ngày hạch toán (bút toán + khóa kỳ). NULL = dùng ngày chứng từ (dữ liệu cũ không đổi).
 *  - counter_account_code trên dòng: TK đối ứng riêng của dòng (nhập khác / xuất khác / dùng nội bộ).
 *    NULL = dùng TK chung của phiếu.
 *  - PostgreSQL: chk_stock_exits_issue_purpose bổ sung giá trị 'other' (Xuất khác). Các giá trị cũ giữ nguyên.
 * Chỉ thêm cột nullable / nới CHECK — không đổi dữ liệu hiện có.
 */
return new class extends Migration
{
    private const PURPOSES = "'project_cost', 'sale_delivery', 'selling_expense', 'admin_expense', 'internal_use', 'project_transfer'";

    public function up(): void
    {
        Schema::table('stock_entries', fn (Blueprint $t) => $t->date('posting_date')->nullable()->after('entry_date'));
        Schema::table('stock_exits', fn (Blueprint $t) => $t->date('posting_date')->nullable()->after('exit_date'));
        Schema::table('stock_entry_items', fn (Blueprint $t) => $t->string('counter_account_code', 20)->nullable());
        Schema::table('stock_exit_items', fn (Blueprint $t) => $t->string('counter_account_code', 20)->nullable());

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE stock_exits DROP CONSTRAINT IF EXISTS chk_stock_exits_issue_purpose');
            DB::statement('ALTER TABLE stock_exits ADD CONSTRAINT chk_stock_exits_issue_purpose CHECK (issue_purpose IS NULL OR issue_purpose IN ('
                . self::PURPOSES . ", 'other'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('stock_exits')->where('issue_purpose', 'other')->exists()) {
                throw new RuntimeException('Đã có phiếu Xuất khác (other) — không thể khôi phục constraint cũ.');
            }
            DB::statement('ALTER TABLE stock_exits DROP CONSTRAINT IF EXISTS chk_stock_exits_issue_purpose');
            DB::statement('ALTER TABLE stock_exits ADD CONSTRAINT chk_stock_exits_issue_purpose CHECK (issue_purpose IS NULL OR issue_purpose IN ('
                . self::PURPOSES . '))');
        }
        Schema::table('stock_entries', fn (Blueprint $t) => $t->dropColumn('posting_date'));
        Schema::table('stock_exits', fn (Blueprint $t) => $t->dropColumn('posting_date'));
        Schema::table('stock_entry_items', fn (Blueprint $t) => $t->dropColumn('counter_account_code'));
        Schema::table('stock_exit_items', fn (Blueprint $t) => $t->dropColumn('counter_account_code'));
    }
};

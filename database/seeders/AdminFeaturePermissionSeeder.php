<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Nguyên tắc lâu dài (Owner, 2026-11-30): quyền chức năng mới được cấp cho vai trò quản trị
 * (admin + super_admin) theo RBAC hiện có. Gate::before đã cho admin "xem/làm" mọi thứ, nhưng một số quyền
 * phải được cấp thật (vd help.acceptance.approve — HelpAcceptanceService::canApprove bỏ qua Gate bypass).
 *
 * Idempotent, chỉ THÊM liên kết role_permissions còn thiếu; không xóa, không đụng vai trò khác.
 * Khi thêm chức năng mới: bổ sung tiền tố/mã quyền vào PATTERNS rồi chạy lại trên production:
 *   php artisan db:seed --class=AdminFeaturePermissionSeeder --force
 */
class AdminFeaturePermissionSeeder extends Seeder
{
    public const ROLES = ['admin', 'super_admin'];

    /** Mã quyền chính xác hoặc tiền tố kết thúc bằng '%'. */
    public const PATTERNS = [
        'help.%',
        'warehouse.stock_entries.%',
        'warehouse.stock_exits.%',
        'accounting.view',
        'accounting.manage',
        'accounting.journals.view',
        'accounting.journals.post',
    ];

    public function run(): void
    {
        $perms = Permission::where(function ($q) {
            foreach (self::PATTERNS as $p) {
                str_ends_with($p, '%') ? $q->orWhere('code', 'like', $p) : $q->orWhere('code', $p);
            }
        })->pluck('id', 'code');

        foreach (Role::whereIn('code', self::ROLES)->get() as $role) {
            $have = DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission_id')->all();
            $missing = $perms->reject(fn ($id) => in_array($id, $have, true));
            foreach ($missing as $code => $id) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $id]);
                $this->command?->info("+ {$role->code}: {$code}");
            }
        }
    }
}

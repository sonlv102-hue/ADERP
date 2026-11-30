<?php

namespace Database\Seeders;

use App\Models\MenuItem;
use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * Seeder độc lập, idempotent cho menu "Hướng dẫn sử dụng" + 5 quyền.
 * KHÔNG truncate. Chỉ tạo quyền + menu; KHÔNG tự gán quyền cho vai trò nghiệp vụ
 * (admin/super_admin đã có quyền xem/ghi nhận qua Gate::before, NHƯNG quyền phê duyệt phải cấp thật —
 * xem HelpAcceptanceService::canApprove). Việc cấp quyền cho kế toán/Owner
 * làm qua Quản trị → Vai trò / Người dùng sau khi kiểm tra tài khoản thực tế.
 *
 *   php artisan db:seed --class=HelpGuidePermissionSeeder
 */
class HelpGuidePermissionSeeder extends Seeder
{
    public const PERMS = [
        'help.view'                => ['help', 'view', 'Xem hướng dẫn sử dụng'],
        'help.acceptance.view'     => ['help.acceptance', 'view', 'Xem hồ sơ nghiệm thu'],
        'help.acceptance.record'   => ['help.acceptance', 'record', 'Ghi nhận kết quả nghiệm thu'],
        'help.acceptance.approve'  => ['help.acceptance', 'approve', 'Phê duyệt nghiệm thu'],
        'help.documents.download'  => ['help.documents', 'download', 'Tải tài liệu kế toán (hướng dẫn, hồ sơ đối chiếu)'],
    ];

    public function run(): void
    {
        foreach (self::PERMS as $code => [$menuKey, $action, $name]) {
            Permission::updateOrCreate(['code' => $code],
                ['module' => 'help', 'menu_key' => $menuKey, 'action' => $action, 'name' => $name]);
        }

        $order = (int) MenuItem::whereNull('parent_id')->max('order') + 1;
        $group = MenuItem::firstOrCreate(['key' => 'help'], [
            'parent_id' => null, 'label' => 'Hướng dẫn sử dụng', 'route_name' => null, 'icon' => 'book-open',
            'required_permission' => 'help.view', 'order' => $order,
        ]);
        MenuItem::updateOrCreate(['key' => 'help.guides'], [
            'parent_id' => $group->id, 'label' => 'Hướng dẫn và nghiệm thu', 'route_name' => 'help.index',
            'icon' => 'book-open', 'required_permission' => 'help.view', 'order' => 1,
        ]);
    }
}

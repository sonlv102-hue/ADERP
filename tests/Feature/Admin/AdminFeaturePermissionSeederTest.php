<?php

namespace Tests\Feature\Admin;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Help\HelpAcceptanceService;
use Database\Seeders\AdminFeaturePermissionSeeder;
use Database\Seeders\HelpGuidePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Quyền chức năng mới → vai trò quản trị (admin + super_admin); không đụng vai trò khác. */
class AdminFeaturePermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_grants_missing_feature_permissions_to_admin_roles_only_and_is_idempotent(): void
    {
        $this->seed(HelpGuidePermissionSeeder::class);
        foreach (['warehouse.stock_exits.confirm', 'accounting.journals.post', 'sales.orders.view'] as $code) {
            Permission::firstOrCreate(['code' => $code], ['module' => 'x', 'menu_key' => 'x', 'action' => 'x', 'name' => $code]);
        }
        $roles = collect(['admin', 'super_admin', 'accounting'])
            ->mapWithKeys(fn ($c) => [$c => Role::firstOrCreate(['code' => $c], ['name' => $c])]);
        $admin = User::factory()->create();
        $admin->roles()->attach($roles['admin']->id);

        $this->assertFalse(app(HelpAcceptanceService::class)->canApprove($admin));

        $this->seed(AdminFeaturePermissionSeeder::class);
        $this->seed(AdminFeaturePermissionSeeder::class); // chạy lại không lỗi, không nhân bản

        foreach (['admin', 'super_admin'] as $c) {
            $codes = $roles[$c]->permissions()->pluck('code')->all();
            $this->assertContains('help.acceptance.approve', $codes);
            $this->assertContains('help.view', $codes);
            $this->assertContains('warehouse.stock_exits.confirm', $codes);
            $this->assertContains('accounting.journals.post', $codes);
            $this->assertNotContains('sales.orders.view', $codes); // ngoài phạm vi danh sách
        }
        $this->assertSame(0, $roles['accounting']->permissions()->count());
        $this->assertSame(
            DB::table('role_permissions')->count(),
            DB::table('role_permissions')->distinct()->count(DB::raw("role_id || '-' || permission_id"))
        );
        $this->assertTrue(app(HelpAcceptanceService::class)->canApprove($admin->fresh()));
    }
}

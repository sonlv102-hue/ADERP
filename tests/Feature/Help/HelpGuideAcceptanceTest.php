<?php

namespace Tests\Feature\Help;

use App\Models\MenuItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\HelpGuidePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Hướng dẫn sử dụng + nghiệm thu trực tuyến: phân quyền, ghi nhận, phê duyệt, xuất, tải file, không đụng chứng từ. */
class HelpGuideAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const G = 'v7a-inventory';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HelpGuidePermissionSeeder::class);
        foreach (['warehouse.view', 'warehouse.stock_entries.view'] as $c) {
            Permission::updateOrCreate(['code' => $c], ['module' => 'warehouse', 'menu_key' => 'x', 'action' => 'view', 'name' => 'x']);
        }
        Storage::fake('local');
        Storage::disk('local')->put('help/guides/v7a-inventory.json', json_encode([
            'deployed_at' => '01/01/2026',
            'groups' => [
                ['key' => 'a', 'title' => 'A. Nhập kho', 'items' => [
                    ['code' => 'T-1', 'title' => 'Bước 1', 'links' => [
                        ['label' => 'Mở Nhập kho', 'route' => 'warehouse.stock-entries.index'],
                        ['label' => 'Mở Phiếu kế toán', 'route' => 'accounting.journal-entries.index'],
                    ]],
                    ['code' => 'T-2', 'title' => 'Bước 2'],
                ]],
            ],
            'decisions' => ['title' => 'G. Quyết định', 'items' => [['code' => 'VI-1', 'title' => 'Quyết định 1']]],
        ]));
        Storage::disk('local')->put('help/files/V7A_huong_dan_nghiem_thu.docx', 'docx-bytes');
    }

    private function userWith(array $codes): User
    {
        $u = User::factory()->create();
        foreach ($codes as $c) {
            $u->permissions()->attach(Permission::where('code', $c)->value('id'), ['effect' => 'allow']);
        }

        return $u;
    }

    private function accountant(array $extra = []): User
    {
        return $this->userWith(array_merge(['help.view', 'help.acceptance.view', 'help.acceptance.record'], $extra));
    }

    public function test_seeder_is_idempotent_and_creates_menu_and_five_permissions(): void
    {
        $this->seed(HelpGuidePermissionSeeder::class);
        $this->assertSame(5, Permission::where('module', 'help')->count());
        $this->assertSame(1, MenuItem::where('key', 'help')->count());
        $this->assertSame('help.index', MenuItem::where('key', 'help.guides')->value('route_name'));
    }

    public function test_access_requires_permissions(): void
    {
        $this->actingAs($this->userWith([]))->get(route('help.index'))->assertForbidden();

        $viewer = $this->userWith(['help.view']);
        $this->actingAs($viewer)->get(route('help.index'))->assertOk()
            // help.view chỉ thấy hướng dẫn thao tác (manual-inventory, purchase-invoice-edit), không thấy hồ sơ nghiệm thu V7-A
            ->assertInertia(fn (Assert $p) => $p->component('Help/Index')->has('guides', 2)
                ->where('guides.0.key', 'manual-inventory')->where('guides.0.progress', null)
                ->where('guides.1.key', 'purchase-invoice-edit'));
        $this->actingAs($viewer)->get(route('help.show', self::G))->assertForbidden();
        $this->actingAs($viewer)->get(route('help.show', 'khong-ton-tai'))->assertNotFound();
    }

    public function test_show_resolves_links_by_route_permission_and_hides_files_without_download(): void
    {
        // Thiếu quyền nhóm warehouse.view của route → không có link
        $this->actingAs($this->accountant(['warehouse.stock_entries.view']))->get(route('help.show', self::G))
            ->assertInertia(fn (Assert $p) => $p->where('content.groups.0.items.0.links.0.url', null));

        $u = $this->accountant(['warehouse.view', 'warehouse.stock_entries.view']);
        $this->actingAs($u)->get(route('help.show', self::G))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Help/Show')
                ->where('content.groups.0.items.0.links.0.url', route('warehouse.stock-entries.index'))
                ->where('content.groups.0.items.0.links.1.url', null)
                ->where('acceptance.functional.progress.total', 2)
                ->where('acceptance.functional.progress.pending', 2)
                ->has('acceptance.functional.groups', 1)
                ->where('acceptance.opinion.progress.total', 1)
                ->where('acceptance.opinion.statuses', ['pending', 'agreed', 'disagreed', 'discuss'])
                ->has('files', 0)
                ->where('can.approve', false));
    }

    public function test_record_saves_checker_time_and_log_and_requires_comment_when_failed(): void
    {
        $u = $this->accountant();
        $url = route('help.acceptance.record', [self::G, 'T-1']);

        $this->actingAs($u)->put($url, ['status' => 'failed'])->assertSessionHasErrors('comment');
        $this->actingAs($u)->put($url, ['status' => 'passed', 'comment' => 'OK', 'document_refs' => 'NK-0001'])->assertSessionHasNoErrors();
        $this->actingAs($u)->put(route('help.acceptance.record', [self::G, 'KHONG-CO']), ['status' => 'passed'])->assertNotFound();
        $this->actingAs($u)->put($url, ['status' => 'xyz'])->assertSessionHasErrors('status');

        $this->assertDatabaseHas('help_acceptance_results', ['guide_key' => self::G, 'item_code' => 'T-1', 'status' => 'passed',
            'comment' => 'OK', 'document_refs' => 'NK-0001', 'checked_by' => $u->id]);
        $this->assertNotNull(DB::table('help_acceptance_results')->value('checked_at'));
        $this->assertSame(1, DB::table('help_acceptance_logs')->where('action', 'record')->count());

        $readOnly = $this->userWith(['help.view', 'help.acceptance.view']);
        $this->actingAs($readOnly)->put($url, ['status' => 'passed'])->assertForbidden();
    }

    public function test_approval_rules_lock_and_reopen(): void
    {
        $acc = $this->accountant();
        $owner = $this->userWith(['help.view', 'help.acceptance.view', 'help.acceptance.approve']);
        $approve = fn (string $d, ?string $note = null) => $this->actingAs($owner)->post(route('help.acceptance.approve', self::G), ['decision' => $d, 'note' => $note]);
        $rec = fn (string $code, string $st, ?string $c = 'x') => $this->actingAs($acc)->put(route('help.acceptance.record', [self::G, $code]), ['status' => $st, 'comment' => $c]);

        $this->actingAs($acc)->post(route('help.acceptance.approve', self::G), ['decision' => 'approved'])->assertForbidden();
        $approve('approved')->assertSessionHasErrors('decision'); // còn mục chưa kiểm tra

        // Chỉ nghiệm thu chức năng T-1, T-2; ý kiến VI-1 chưa có vẫn phê duyệt được (không phụ thuộc V7-B)
        $rec('T-1', 'passed')->assertSessionHasNoErrors();
        $rec('T-2', 'not_applicable')->assertSessionHasNoErrors();
        $approve('approved')->assertSessionHasErrors('decision'); // Chưa phát sinh không tính là Đạt
        $approve('conditional')->assertSessionHasErrors('note');  // phải ghi điều kiện
        $approve('conditional', 'Kiểm tra T-2 khi phát sinh')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('help_acceptance_approvals', ['guide_key' => self::G, 'decision' => 'conditional', 'decided_by' => $owner->id]);

        $rec('T-1', 'failed')->assertSessionHasErrors('status');       // đã khóa
        $rec('VI-1', 'agreed')->assertSessionHasNoErrors();             // ý kiến V7-B không bị khóa

        $this->actingAs($acc)->post(route('help.acceptance.reopen', self::G), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($owner)->post(route('help.acceptance.reopen', self::G), [])->assertSessionHasErrors('reason');
        $this->actingAs($owner)->post(route('help.acceptance.reopen', self::G), ['reason' => 'Đã phát sinh nghiệp vụ'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('help_acceptance_approvals', ['guide_key' => self::G]);
        $rec('T-2', 'passed')->assertSessionHasNoErrors();
        $approve('approved')->assertSessionHasNoErrors();

        $this->assertSame(['approve', 'reopen', 'approve'], DB::table('help_acceptance_logs')
            ->whereIn('action', ['approve', 'reopen'])->orderBy('id')->pluck('action')->all());
        $this->actingAs($owner)->get(route('help.show', self::G))->assertInertia(fn (Assert $p) => $p
            ->has('acceptance.history', 3)->where('acceptance.history.1.action', 'reopen')->where('can.approve', true));
    }

    public function test_opinion_statuses_are_separate_and_require_comment_when_disagree(): void
    {
        $acc = $this->accountant();
        $url = route('help.acceptance.record', [self::G, 'VI-1']);
        $this->actingAs($acc)->put($url, ['status' => 'passed'])->assertSessionHasErrors('status');
        $this->actingAs($acc)->put($url, ['status' => 'disagreed'])->assertSessionHasErrors('comment');
        $this->actingAs($acc)->put(route('help.acceptance.record', [self::G, 'T-1']), ['status' => 'agreed'])->assertSessionHasErrors('status');
        $this->actingAs($acc)->put($url, ['status' => 'discuss', 'comment' => 'Cần đối chiếu HĐ'])->assertSessionHasNoErrors();
    }

    public function test_admin_role_does_not_get_approve_implicitly(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::create(['name' => 'Admin', 'code' => 'admin'])->id);
        $this->actingAs($admin)->get(route('help.show', self::G))->assertOk()->assertInertia(fn (Assert $p) => $p->where('can.approve', false));
        $this->actingAs($admin)->post(route('help.acceptance.approve', self::G), ['decision' => 'rejected'])->assertForbidden();

        $admin->permissions()->attach(Permission::where('code', 'help.acceptance.approve')->value('id'), ['effect' => 'allow']);
        $this->actingAs($admin)->post(route('help.acceptance.approve', self::G), ['decision' => 'rejected'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('role_permissions')->count()); // seeder không gán quyền cho vai trò nào
    }

    public function test_download_checks_permission_whitelist_and_file_presence(): void
    {
        $this->actingAs($this->accountant())->get(route('help.download', [self::G, 'guide']))->assertForbidden();

        $u = $this->accountant(['help.documents.download']);
        $res = $this->actingAs($u)->get(route('help.download', [self::G, 'guide']))->assertOk();
        $this->assertStringContainsString('V7A_huong_dan_nghiem_thu.docx', $res->headers->get('content-disposition'));
        $this->actingAs($u)->get(route('help.download', [self::G, 'dossier']))->assertNotFound(); // chưa đặt file
        $this->actingAs($u)->get(route('help.download', [self::G, '..%2F..%2F.env']))->assertNotFound();
        $this->actingAs($u)->get(route('help.show', self::G))->assertInertia(fn (Assert $p) => $p->has('files', 2)
            ->where('files.0.available', true)->where('files.1.available', false));
    }

    public function test_export_and_no_business_documents_touched(): void
    {
        $tables = ['stock_entries', 'stock_exits', 'journal_entries', 'stock_movements'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        $u = $this->accountant();
        $this->actingAs($u)->put(route('help.acceptance.record', [self::G, 'T-1']), ['status' => 'passed']);
        $res = $this->actingAs($u)->get(route('help.acceptance.export', self::G))->assertOk();
        $this->assertStringContainsString('.xlsx', $res->headers->get('content-disposition'));
        $this->actingAs($this->userWith(['help.view']))->get(route('help.acceptance.export', self::G))->assertForbidden();

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }

    public function test_missing_content_shows_empty_state(): void
    {
        Storage::disk('local')->delete('help/guides/v7a-inventory.json');
        $this->actingAs($this->accountant())->get(route('help.show', self::G))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('content', null)->where('acceptance', null));
        $this->actingAs($this->accountant())->put(route('help.acceptance.record', [self::G, 'T-1']), ['status' => 'passed'])->assertNotFound();
    }
}

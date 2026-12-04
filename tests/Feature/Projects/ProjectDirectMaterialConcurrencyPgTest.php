<?php

namespace Tests\Feature\Projects;

use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectDirectMaterial;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Integration test đồng thời THẬT trên PostgreSQL: hai process PHP, hai connection,
 * fixture đã COMMIT. Process A giữ transaction sau khi xử lý xong; test xác nhận
 * process B đang chờ khóa (pg_stat_activity.wait_event_type = 'Lock') rồi mới cho A commit.
 *
 * Chỉ chạy khi DB_CONNECTION=pgsql và tên DB chứa "pgtest" (DatabaseTruncation xóa sạch dữ liệu):
 *   DB_CONNECTION=pgsql DB_DATABASE=mini_erp_pgtest_link php artisan test tests/Feature/Projects/ProjectDirectMaterialConcurrencyPgTest.php
 * Trên SQLite (bộ test mặc định) → skip.
 */
class ProjectDirectMaterialConcurrencyPgTest extends TestCase
{
    use DatabaseTruncation;

    private User $user;
    private Project $project;
    private PurchaseInvoiceItem $line;
    private string $dir;
    /** @var array<string, resource> worker đang chạy — luôn được dọn trong race()/tearDown() */
    private array $workers = [];

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'pgsql' || ! str_contains((string) getenv('DB_DATABASE'), 'pgtest')) {
            $this->markTestSkipped('Chỉ chạy trên PostgreSQL test riêng (DB_DATABASE chứa "pgtest").');
        }
        parent::setUp();

        $this->user = User::create(['name' => 'Race', 'email' => 'race@pgtest.local', 'password' => bcrypt('x'), 'is_active' => true]);
        $this->user->roles()->sync([Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'is_system' => true])->id]);
        $customer = Customer::create(['code' => 'KH-RACE', 'name' => 'KH']);
        $supplier = Supplier::create(['code' => 'NCC-RACE', 'name' => 'NCC']);
        $warehouse = Warehouse::create(['name' => 'Kho race']);
        $this->project = Project::create(['code' => 'DA-RACE', 'name' => 'DA', 'customer_id' => $customer->id, 'status' => 'in_progress', 'created_by' => $this->user->id]);
        $po = PurchaseOrder::create(['code' => 'MH-RACE', 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id, 'order_date' => '2026-12-01', 'status' => 'sent', 'total' => 100000, 'created_by' => $this->user->id]);
        $invoice = PurchaseInvoice::create(['code' => 'HDM-RACE', 'purchase_order_id' => $po->id, 'supplier_id' => $supplier->id, 'project_id' => $this->project->id, 'invoice_type' => 'project_construction', 'expense_account_code' => '154', 'invoice_date' => '2026-12-01', 'subtotal' => 100000, 'tax_amount' => 0, 'total' => 100000, 'status' => 'valid', 'created_by' => $this->user->id]);
        $this->line = $invoice->items()->create(['description' => 'Vật tư', 'account_code' => '154', 'project_id' => $this->project->id, 'amount' => 100000, 'tax_amount' => 0]);

        $this->dir = storage_path('framework/testing/pdm-race-'.uniqid());
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        // Worker phải kết thúc trước khi xóa thư mục đồng bộ và truncate.
        $this->reapWorkers();
        if (isset($this->dir) && is_dir($this->dir)) {
            array_map('unlink', glob($this->dir.'/*'));
            rmdir($this->dir);
        }
        // Fixture đã COMMIT thật — dọn luôn sau test để test RefreshDatabase chạy sau trên cùng DB không thấy dữ liệu sót.
        // Truncate xóa cả dữ liệu danh mục do migration seed (vd account_codes) → buộc test sau migrate:fresh lại.
        if (isset($this->app)) {
            $this->assertRealPgTestDatabase();
            $this->truncateTablesForAllConnections();
            RefreshDatabaseState::$migrated = false;
        }
        parent::tearDown();
    }

    /** Hook của DatabaseTruncation — chạy TRƯỚC migrate:fresh lẫn truncate. */
    protected function beforeTruncatingDatabase(): void
    {
        $this->assertRealPgTestDatabase();
    }

    /**
     * Kiểm tra connection Laravel THỰC SỰ dùng (không chỉ biến môi trường): mọi connection sẽ bị
     * migrate/truncate phải là PostgreSQL và database đang kết nối có tên chứa "pgtest".
     * Không khớp → dừng bằng exception, trước khi thay đổi DB.
     */
    private function assertRealPgTestDatabase(): void
    {
        foreach ($this->connectionsToTruncate() as $name) {
            $connection = DB::connection($name);
            $driver = $connection->getDriverName();
            $configured = (string) $connection->getDatabaseName();
            $actual = $driver === 'pgsql' ? (string) $connection->selectOne('select current_database() as db')->db : '';

            if ($driver !== 'pgsql' || ! str_contains($configured, 'pgtest') || ! str_contains($actual, 'pgtest')) {
                throw new \RuntimeException(sprintf(
                    'Dừng: connection "%s" không phải PostgreSQL test riêng (driver=%s, config=%s, current_database=%s). Không migrate/truncate.',
                    $name ?? 'default', $driver, $configured, $actual
                ));
            }
        }
    }

    // ─── Requests ────────────────────────────────────────────────────────────

    private function createActive(): array
    {
        return ['route' => 'projects.projects.direct-materials.store', 'params' => [$this->project->id], 'data' => [
            'product_name' => 'Vật tư', 'quantity' => 1, 'unit_price' => 100000, 'occurrence_date' => '2026-12-01',
            'handling_type' => 'invoice_link', 'purchase_invoice_item_id' => $this->line->id,
        ]];
    }

    private function postDraft(ProjectDirectMaterial $draft): array
    {
        return ['route' => 'projects.projects.direct-materials.post', 'params' => [$this->project->id, $draft->id], 'data' => []];
    }

    private function draft(): ProjectDirectMaterial
    {
        return ProjectDirectMaterial::create([
            'project_id' => $this->project->id, 'product_name' => 'Nháp', 'quantity' => 1, 'unit_price' => 100000,
            'total_amount' => 100000, 'occurrence_date' => '2026-12-01', 'handling_type' => 'invoice_link',
            'purchase_invoice_item_id' => $this->line->id, 'status' => 'draft', 'created_by' => $this->user->id,
        ]);
    }

    // ─── Điều phối hai process ──────────────────────────────────────────────

    private function spawn(string $name, array $request, bool $hold)
    {
        $jobFile = "{$this->dir}/{$name}.job.json";
        file_put_contents($jobFile, json_encode($request + ['name' => $name, 'dir' => $this->dir, 'user_id' => $this->user->id, 'hold' => $hold]));
        $c = config('database.connections.pgsql');
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_DATABASE' => $c['database'], 'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'DB_URL' => '',
            'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $log = "{$this->dir}/{$name}.out.log";
        $proc = proc_open([PHP_BINARY, __DIR__.'/Concurrency/direct_material_race_worker.php', $jobFile], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, base_path(), $env);
        $this->assertIsResource($proc, "Không spawn được worker {$name}");

        return $proc;
    }

    private function waitUntil(callable $check, string $what, float $timeout = 20): void
    {
        $deadline = microtime(true) + $timeout;
        while (! $check()) {
            if (microtime(true) > $deadline) {
                $logs = implode("\n", array_map(fn ($f) => basename($f).': '.file_get_contents($f), glob($this->dir.'/*.{log,json}', GLOB_BRACE)));
                $this->fail("Timeout: {$what}\n{$logs}");
            }
            usleep(50_000);
        }
    }

    /**
     * Giải phóng (release/go), chờ tối đa $grace giây, quá hạn thì terminate; luôn proc_close.
     * Không ném exception — an toàn khi gọi trong finally (không che lỗi gốc).
     */
    private function reapWorkers(float $grace = 15): void
    {
        if ($this->workers === []) {
            return;
        }
        if (isset($this->dir) && is_dir($this->dir)) {
            @touch("{$this->dir}/go_B");
            @touch("{$this->dir}/release");
        }
        $deadline = microtime(true) + $grace;
        foreach ($this->workers as $name => $proc) {
            while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9); // PG tự rollback transaction khi connection của worker đứt.
                for ($i = 0; $i < 100 && proc_get_status($proc)['running']; $i++) {
                    usleep(50_000);
                }
            }
            proc_close($proc);
            unset($this->workers[$name]);
        }
    }

    /**
     * A xử lý xong và GIỮ transaction; B bắt đầu và phải bị chặn bởi khóa; sau đó A commit.
     * @return array{0: array, 1: array} kết quả A, B
     */
    private function race(array $requestA, array $requestB): array
    {
        try {
            $this->workers['A'] = $this->spawn('A', $requestA, true);
            $this->workers['B'] = $this->spawn('B', $requestB, false);

            $this->waitUntil(fn () => file_exists("{$this->dir}/A.held"), 'A xử lý xong và giữ transaction');
            touch("{$this->dir}/go_B");
            $this->waitUntil(fn () => DB::selectOne(
                "select count(*) as n from pg_stat_activity where application_name = 'pdm-race-B' and wait_event_type = 'Lock'"
            )->n > 0, 'B phải đang chờ khóa do A giữ (chứng minh hai yêu cầu chồng lấn)');
        } finally {
            // Luôn giải phóng, chờ/terminate và đóng CẢ HAI worker, kể cả khi timeout/assertion fail.
            $this->reapWorkers();
        }

        $results = [];
        foreach (['A', 'B'] as $name) {
            $file = "{$this->dir}/{$name}.result.json";
            $this->assertFileExists($file, "Worker {$name} không ghi kết quả (đã bị terminate?)");
            $r = json_decode(file_get_contents($file), true);
            $this->assertSame('ok', $r['exit'], "Worker {$name} lỗi: ".json_encode($r, JSON_UNESCAPED_UNICODE));
            $this->assertSame(302, $r['status'], "Worker {$name} không được trả 500: ".json_encode($r, JSON_UNESCAPED_UNICODE));
            $results[] = $r;
        }

        return $results;
    }

    private function assertSingleActiveWithoutPosting(): void
    {
        $this->assertSame(1, ProjectDirectMaterial::where('purchase_invoice_item_id', $this->line->id)->where('status', 'active')->count(), 'Tối đa một vật tư active cho dòng HĐ');
        $this->assertSame(0, JournalEntry::count(), 'invoice_link không tạo bút toán');
        $this->assertSame(0, ProjectWipEntry::count(), 'invoice_link không tạo WIP');
    }

    private const DUPLICATE = 'Dòng hóa đơn này đã được liên kết với vật tư phát sinh khác. Tránh ghi trùng chi phí.';

    // ─── Cases ──────────────────────────────────────────────────────────────

    public function test_two_concurrent_active_creates_link_line_once(): void
    {
        [$a, $b] = $this->race($this->createActive(), $this->createActive());

        $this->assertSame('Đã thêm vật tư phát sinh.', $a['success']);
        $this->assertSame([self::DUPLICATE], $b['errors']['general'] ?? null);
        $this->assertSame(1, ProjectDirectMaterial::count(), 'Yêu cầu bị từ chối không để lại bản ghi');
        $this->assertSingleActiveWithoutPosting();
    }

    public function test_active_create_racing_draft_post_activates_only_one(): void
    {
        $draft = $this->draft();
        $before = $draft->fresh()->getAttributes();

        [, $b] = $this->race($this->createActive(), $this->postDraft($draft));

        $this->assertSame(self::DUPLICATE, $b['error']);
        $this->assertSame($before, $draft->fresh()->getAttributes(), 'Nháp bị từ chối giữ nguyên');
        $this->assertSingleActiveWithoutPosting();
    }

    public function test_draft_post_racing_active_create_activates_only_one(): void
    {
        $draft = $this->draft();

        [$a, $b] = $this->race($this->postDraft($draft), $this->createActive());

        $this->assertNotNull($a['success']);
        $this->assertSame([self::DUPLICATE], $b['errors']['general'] ?? null);
        $this->assertSame('active', $draft->fresh()->status);
        $this->assertSame(1, ProjectDirectMaterial::count());
        $this->assertSingleActiveWithoutPosting();
    }

    public function test_two_different_drafts_posted_concurrently_activate_only_one(): void
    {
        [$first, $second] = [$this->draft(), $this->draft()];
        $before = $second->fresh()->getAttributes();

        [$a, $b] = $this->race($this->postDraft($first), $this->postDraft($second));

        $this->assertNotNull($a['success']);
        $this->assertSame(self::DUPLICATE, $b['error']);
        $this->assertSame('active', $first->fresh()->status);
        $this->assertSame($before, $second->fresh()->getAttributes());
        $this->assertSingleActiveWithoutPosting();
    }

    public function test_same_draft_posted_twice_concurrently_has_no_side_effects(): void
    {
        $draft = $this->draft();

        [$a, $b] = $this->race($this->postDraft($draft), $this->postDraft($draft));

        $this->assertNotNull($a['success']);
        $this->assertSame('Chỉ có thể ghi nhận vật tư phát sinh đang ở trạng thái nháp.', $b['error']);
        $this->assertSame('active', $draft->fresh()->status);
        $this->assertSame(1, ProjectDirectMaterial::count());
        $this->assertSingleActiveWithoutPosting();
    }
}

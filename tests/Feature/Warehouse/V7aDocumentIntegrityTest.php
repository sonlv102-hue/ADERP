<?php

namespace Tests\Feature\Warehouse;

use App\Enums\StockEntryStatus;
use App\Enums\StockExitStatus;
use App\Models\AccountCode;
use App\Models\AccountingPeriod;
use App\Models\InventoryBalance;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\StockEntry;
use App\Models\StockEntryItem;
use App\Models\StockExit;
use App\Models\StockExitItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingService;
use App\Services\AvcoService;
use App\Services\DocumentCodeRegistry;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/** INVENTORY_V7_PHASE_A — chứng từ không xóa/không tái dùng mã, L2, L3, khóa kỳ. */
class V7aDocumentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private StockService $svc;
    private User $user;
    private Warehouse $wh;
    private Supplier $supplier;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->svc = app(StockService::class);
        $this->user = User::factory()->create();
        $role = Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'is_system' => true]);
        $this->user->roles()->sync([$role->id]);
        $this->actingAs($this->user);

        foreach (['1331' => 'asset', '1561' => 'asset', '3311' => 'liability', '632' => 'expense'] as $code => $type) {
            AccountCode::firstOrCreate(['code' => $code], [
                'name' => $code, 'type' => $type, 'is_detail' => true,
                'normal_balance' => $type === 'liability' ? 'credit' : 'debit',
            ]);
        }
        $this->wh = Warehouse::create(['code' => 'WH-1', 'name' => 'Kho']);
        $this->supplier = Supplier::create(['code' => 'NCC-T', 'name' => 'NCC', 'payable_account_code' => '3311']);
        $cat = ProductCategory::create(['name' => 'Cat']);
        $this->product = Product::create(['code' => 'SP-T', 'name' => 'SP', 'category_id' => $cat->id, 'cost_price' => 110000, 'vat_percent' => 10]);
    }

    private function draftEntry(int $qty, float $unit, ?string $code = null, ?string $date = null): StockEntry
    {
        $e = StockEntry::create([
            'code' => $code ?? StockEntry::nextCode(), 'warehouse_id' => $this->wh->id, 'supplier_id' => $this->supplier->id,
            'status' => StockEntryStatus::Draft, 'entry_date' => $date ?? now()->toDateString(), 'created_by' => $this->user->id,
        ]);
        StockEntryItem::create(['stock_entry_id' => $e->id, 'product_id' => $this->product->id, 'quantity' => $qty,
            'unit_price' => $unit, 'unit_cost' => $unit, 'tax_rate' => 10]);
        return $e;
    }

    private function draftExit(int $qty, ?string $date = null): StockExit
    {
        $x = StockExit::create(['code' => StockExit::nextCode(), 'warehouse_id' => $this->wh->id, 'issue_purpose' => 'sale_delivery',
            'item_usage_type' => 'commercial', 'status' => StockExitStatus::Draft,
            'exit_date' => $date ?? now()->toDateString(), 'created_by' => $this->user->id]);
        StockExitItem::create(['stock_exit_id' => $x->id, 'product_id' => $this->product->id, 'quantity' => $qty, 'unit_price' => 0]);
        return $x;
    }

    // ── 1. Mã không tái sử dụng ──────────────────────────────────────────────

    public function test_code_of_deleted_draft_is_never_reissued(): void
    {
        $x = $this->draftExit(1);
        $this->assertSame('XK-0001', $x->code);
        $this->delete(route('warehouse.stock-exits.destroy', $x->id))->assertSessionHas('success');
        $this->assertNull(StockExit::find($x->id));

        $this->assertSame('XK-0002', StockExit::nextCode(), 'Mã của phiếu đã xóa không được gợi ý lại.');
        $this->expectException(ValidationException::class);
        StockExit::create(['code' => 'XK-0001', 'warehouse_id' => $this->wh->id, 'status' => StockExitStatus::Draft,
            'exit_date' => now()->toDateString(), 'created_by' => $this->user->id]);
    }

    public function test_preview_does_not_consume_and_claim_is_unique(): void
    {
        $this->assertSame('NK-0001', StockEntry::nextCode());
        $this->assertSame('NK-0001', StockEntry::nextCode());
        $this->assertSame('NK-0001', StockEntry::claimCode());
        $this->assertSame('NK-0002', StockEntry::claimCode(), 'Hai lần cấp liên tiếp không được trùng.');
        $this->draftEntry(1, 1000, 'NK-0050'); // mã nhập tay đúng mẫu → sequence nhảy theo
        $this->assertSame('NK-0051', StockEntry::nextCode());
    }

    public function test_same_code_cannot_be_registered_for_two_documents(): void
    {
        DocumentCodeRegistry::register('XK-', 'XK-0100', 1);
        DocumentCodeRegistry::register('XK-', 'XK-0100', 1); // cùng chứng từ → bỏ qua
        $this->expectException(ValidationException::class);
        DocumentCodeRegistry::register('XK-', 'XK-0100', 2);
    }

    public function test_journal_entry_code_is_not_reused_after_draft_delete(): void
    {
        $acc = app(AccountingService::class);
        $lines = [['account' => '1561', 'debit' => 100, 'credit' => 0], ['account' => '3311', 'debit' => 0, 'credit' => 100]];
        $je = $acc->post('Test', now(), $lines, 'test', 1, true);
        $code = $je->code;
        $je->lines()->delete();
        $je->delete();
        $this->assertNotSame($code, $acc->post('Test 2', now(), $lines, 'test', 2, true)->code);
    }

    // ── 2. Không xóa vật lý chứng từ đã từng xác nhận / ghi sổ ───────────────

    public function test_recalled_entry_cannot_be_deleted(): void
    {
        $e = $this->draftEntry(3, 100000);
        $this->svc->confirmEntry($e);
        $this->svc->recallEntry($e->fresh());
        $this->delete(route('warehouse.stock-entries.destroy', $e->id))->assertSessionHas('error');
        $this->assertNotNull(StockEntry::find($e->id));
    }

    public function test_journal_entry_ever_posted_cannot_be_deleted_and_is_voided_on_source_cancel(): void
    {
        $e = $this->draftEntry(2, 100000);
        $this->svc->confirmEntry($e);
        $je = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $e->id)->firstOrFail();
        $acc = app(AccountingService::class);
        $acc->markPosted($je);
        $acc->unpost($je->fresh());

        $this->assertTrue($je->fresh()->wasEverPosted());
        $this->delete(route('accounting.journal-entries.destroy', $je->id))->assertSessionHas('error');

        $this->svc->cancelEntry($e->fresh());
        $this->assertSame('voided', $je->fresh()->status, 'JE từng ghi sổ phải được hủy, không xóa.');
    }

    public function test_draft_journal_of_confirmed_stock_document_cannot_be_deleted(): void
    {
        $e = $this->draftEntry(2, 100000);
        $this->svc->confirmEntry($e);
        $je = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $e->id)->firstOrFail();
        $this->delete(route('accounting.journal-entries.destroy', $je->id))->assertSessionHas('error');
        $this->assertNotNull(JournalEntry::find($je->id));
    }

    // ── 3. L2: thu hồi không làm mất giá trị tồn ─────────────────────────────

    public function test_reverse_entry_blocks_when_residual_value_would_be_dropped(): void
    {
        InventoryBalance::create(['product_id' => $this->product->id, 'warehouse_id' => $this->wh->id,
            'qty_on_hand' => 5, 'value_on_hand' => 11771885.49, 'avg_cost' => 2354377.098]);

        try {
            app(AvcoService::class)->reverseEntry($this->product->id, $this->wh->id, 5, 2268518.51);
            $this->fail('Phải chặn khi còn chênh lệch 429.292,94đ.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('chênh lệch giá trị', $e->getMessage());
        }
        $b = InventoryBalance::first();
        $this->assertEquals([5.0, 11771885.49], [(float) $b->qty_on_hand, (float) $b->value_on_hand]);
    }

    public function test_reverse_entry_allows_rounding_residual(): void
    {
        InventoryBalance::create(['product_id' => $this->product->id, 'warehouse_id' => $this->wh->id,
            'qty_on_hand' => 3, 'value_on_hand' => 300000.6, 'avg_cost' => 100000.2]);
        app(AvcoService::class)->reverseEntry($this->product->id, $this->wh->id, 3, 100000);
        $this->assertEquals(0.0, (float) InventoryBalance::first()->qty_on_hand);
    }

    public function test_final_exit_blocks_when_residual_value_would_be_dropped(): void
    {
        InventoryBalance::create(['product_id' => $this->product->id, 'warehouse_id' => $this->wh->id,
            'qty_on_hand' => 2, 'value_on_hand' => 250000, 'avg_cost' => 100000]);
        try {
            app(AvcoService::class)->recordExit($this->product->id, $this->wh->id, 2);
            $this->fail('Phải chặn khi xuất hết mà còn dư 50.000đ.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('chênh lệch giá trị 50.000đ', $e->getMessage());
        }
        $b = InventoryBalance::first();
        $this->assertEquals([2.0, 250000.0], [(float) $b->qty_on_hand, (float) $b->value_on_hand]);
    }

    public function test_final_exit_allows_rounding_residual(): void
    {
        InventoryBalance::create(['product_id' => $this->product->id, 'warehouse_id' => $this->wh->id,
            'qty_on_hand' => 3, 'value_on_hand' => 100000.5, 'avg_cost' => 33333.33]);
        app(AvcoService::class)->recordExit($this->product->id, $this->wh->id, 3);
        $b = InventoryBalance::first();
        $this->assertEquals([0.0, 0.0], [(float) $b->qty_on_hand, (float) $b->value_on_hand]);
    }

    // ── 4. L3: hạch toán bắt buộc, không trùng ────────────────────────────────

    public function test_entry_confirm_rolls_back_when_journal_fails(): void
    {
        AccountCode::where('code', '1561')->delete(); // TK kho không tồn tại → không hạch toán được
        $e = $this->draftEntry(2, 100000);
        try {
            $this->svc->confirmEntry($e);
            $this->fail('Phải throw khi không hạch toán được.');
        } catch (\Throwable) {
        }
        $this->assertSame(StockEntryStatus::Draft, $e->fresh()->status);
        $this->assertSame(0, StockMovement::where('source_type', StockEntry::class)->where('source_id', $e->id)->count());
        $this->assertNull(InventoryBalance::first());
    }

    public function test_post_required_is_idempotent(): void
    {
        $acc = app(AccountingService::class);
        $lines = [['account' => '1561', 'debit' => 100, 'credit' => 0], ['account' => '3311', 'debit' => 0, 'credit' => 100]];
        $a = $acc->postRequired('X', now(), $lines, 'stock_entry', 999, 'inbound');
        $b = $acc->postRequired('X', now(), $lines, 'stock_entry', 999, 'inbound');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', 999)->count());
    }

    public function test_reconfirm_after_recall_creates_exactly_one_active_journal(): void
    {
        $e = $this->draftEntry(2, 100000);
        $this->svc->confirmEntry($e);
        $this->svc->recallEntry($e->fresh());
        $this->svc->confirmEntry($e->fresh());
        $active = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $e->id)
            ->whereIn('status', ['draft', 'posted'])->count();
        $this->assertSame(1, $active);
    }

    // ── 5. Kỳ kế toán đã khóa ────────────────────────────────────────────────

    public function test_stock_documents_in_locked_period_are_blocked(): void
    {
        $date = now()->subMonth();
        $e = $this->draftEntry(5, 100000, null, $date->toDateString());
        $this->svc->confirmEntry($e);
        $x = $this->draftExit(1, $date->toDateString());
        AccountingPeriod::updateOrCreate(['year' => $date->year, 'month' => $date->month], ['status' => 'locked']);

        foreach ([
            fn () => $this->svc->confirmExit($x),
            fn () => $this->svc->recallEntry($e->fresh()),
            fn () => $this->svc->cancelEntry($e->fresh()),
        ] as $action) {
            try {
                $action();
                $this->fail('Phải chặn thao tác kho trong kỳ đã khóa.');
            } catch (RuntimeException $ex) {
                $this->assertStringContainsString('đã đóng/khóa', $ex->getMessage());
            }
        }
        $this->assertSame(StockExitStatus::Draft, $x->fresh()->status);
        $this->assertSame(StockEntryStatus::Confirmed, $e->fresh()->status);
    }
}

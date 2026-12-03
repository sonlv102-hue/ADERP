<?php

namespace Tests\Feature\Warehouse;

use App\Enums\StockEntryStatus;
use App\Enums\StockExitStatus;
use App\Models\AccountCode;
use App\Models\AccountingPeriod;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProjectWipEntry;
use App\Models\StockEntry;
use App\Models\StockExit;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Fixture chung MANUAL_INVENTORY_TRANSACTION_V1 — nhập khác / xuất khác / dùng nội bộ: TK tự chọn (chung + theo dòng),
 * ngày hạch toán, Lưu & Xác nhận, thu hồi để sửa, khóa kỳ, rollback, không trùng bút toán/biến động.
 */
abstract class ManualInventoryTestCase extends TestCase
{
    use RefreshDatabase;

    protected Warehouse $wh;
    protected Product $p1;
    protected Product $p2;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $user = User::factory()->create(['email' => 'mit@test.local']);
        $this->actingAs($user);
        Gate::before(fn ($u) => $u->email === 'mit@test.local' ? true : null);

        foreach ([
            ['1331', 'asset', true], ['1561', 'asset', true], ['156', 'asset', false], ['154', 'asset', true],
            ['3311', 'liability', true], ['3381', 'liability', true], ['711', 'revenue', true], ['1311', 'asset', true],
            ['6422', 'expense', true], ['6421', 'expense', true], ['811', 'expense', true], ['642', 'expense', false],
        ] as [$code, $type, $detail]) {
            AccountCode::firstOrCreate(['code' => $code], ['name' => "TK {$code}", 'type' => $type,
                'normal_balance' => in_array($type, ['asset', 'expense']) ? 'debit' : 'credit', 'is_detail' => $detail, 'is_active' => true]);
        }
        \App\Services\Inventory\LinePartnerRules::applyDefaults(); // như production sau migration 900257
        $this->wh = Warehouse::create(['code' => 'WH-MIT', 'name' => 'Kho MIT', 'is_active' => true]);
        $cat = ProductCategory::create(['name' => 'Cat']);
        $this->p1 = Product::create(['code' => 'SP-MIT1', 'name' => 'Cáp', 'category_id' => $cat->id, 'cost_price' => 0, 'vat_percent' => 10]);
        $this->p2 = Product::create(['code' => 'SP-MIT2', 'name' => 'Switch', 'category_id' => $cat->id, 'cost_price' => 0, 'vat_percent' => 10]);
    }

    // ─── helpers ────────────────────────────────────────────────────────────

    protected function entryPayload(array $o = []): array
    {
        return array_merge([
            'kind' => 'other', 'code' => 'NK-MIT1', 'entry_date' => '2026-11-20', 'warehouse_id' => $this->wh->id,
            'credit_account_code' => '154', 'items' => [
                ['product_id' => $this->p1->id, 'quantity' => 10, 'unit_price' => 100_000, 'tax_rate' => 0],
                ['product_id' => $this->p2->id, 'quantity' => 4, 'unit_price' => 250_000, 'tax_rate' => 0],
            ],
        ], $o);
    }

    protected function exitPayload(array $o = []): array
    {
        return array_merge([
            'code' => 'XK-MIT1', 'exit_date' => '2026-11-22', 'warehouse_id' => $this->wh->id, 'item_usage_type' => 'commercial',
            'issue_purpose' => 'other', 'cost_account' => '811',
            'items' => [['product_id' => $this->p1->id, 'quantity' => 3, 'unit_price' => 0]],
        ], $o);
    }

    /** Nhập tồn ban đầu: 10 × 100.000 (p1), 4 × 250.000 (p2) qua phiếu nhập khác. */
    protected function seedStock(): StockEntry
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['confirm' => true]))->assertSessionHasNoErrors();
        return StockEntry::where('code', 'NK-MIT1')->firstOrFail();
    }

    protected function lines(string $type, int $id): array
    {
        $je = JournalEntry::where('reference_type', $type)->where('reference_id', $id)->whereIn('status', ['posted', 'draft'])
            ->whereRaw("description NOT LIKE 'Đảo:%'")->firstOrFail();
        return $je->lines()->orderBy('id')->get()->map(fn ($l) => [$l->account_code, (int) $l->debit, (int) $l->credit])->all();
    }

    protected function bal(Product $p): array
    {
        $b = InventoryBalance::where('product_id', $p->id)->where('warehouse_id', $this->wh->id)->first();
        return [(float) $b->qty_on_hand, (float) $b->value_on_hand];
    }

    protected function activeJournals(string $type, int $id): int
    {
        return JournalEntry::where('reference_type', $type)->where('reference_id', $id)->whereIn('status', ['posted', 'draft'])
            ->whereRaw("description NOT LIKE 'Đảo:%'")->count();
    }
}

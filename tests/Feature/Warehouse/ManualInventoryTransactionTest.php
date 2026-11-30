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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1 — nhập khác / xuất khác / dùng nội bộ: TK tự chọn (chung + theo dòng),
 * ngày hạch toán, Lưu & Xác nhận, thu hồi để sửa, khóa kỳ, rollback, không trùng bút toán/biến động.
 */
class ManualInventoryTransactionTest extends ManualInventoryTestCase
{
    // ─── Nhập kho khác ─────────────────────────────────────────────────────

    public function test_entry_other_debit_1561_credit_154_without_project_and_no_wip(): void
    {
        $e = $this->seedStock();

        $this->assertSame(StockEntryStatus::Confirmed, $e->status);
        $this->assertNull($e->project_id);
        $this->assertSame('2026-11-20', $e->postingDate()->toDateString());
        $this->assertEqualsCanonicalizing([['1561', 1_000_000, 0], ['1561', 1_000_000, 0], ['154', 0, 2_000_000]], $this->lines('stock_entry', $e->id));
        $this->assertNull(JournalEntry::where('reference_type', 'stock_entry')->first()->lines()->where('account_code', '154')->value('project_id'));
        $this->assertSame(0, ProjectWipEntry::count());
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));
    }

    public function test_entry_line_accounts_group_credit_lines(): void
    {
        $p = $this->entryPayload(['credit_account_code' => '711', 'confirm' => true]);
        $p['items'][1]['counter_account_code'] = '3381';
        $this->post(route('warehouse.stock-entries.manual.store'), $p)->assertSessionHasNoErrors();
        $e = StockEntry::where('code', 'NK-MIT1')->firstOrFail();

        $this->assertSame('3381', $e->items()->where('product_id', $this->p2->id)->value('counter_account_code'));
        $lines = $this->lines('stock_entry', $e->id);
        $this->assertContains(['711', 0, 1_000_000], $lines);
        $this->assertContains(['3381', 0, 1_000_000], $lines);
    }

    public function test_counter_account_rules(): void
    {
        $post = fn (array $o) => $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload($o));
        $post(['credit_account_code' => '1561'])->assertSessionHasErrors('credit_account_code');   // TK kho 15x
        $post(['credit_account_code' => '642'])->assertSessionHasErrors('credit_account_code');    // TK tổng hợp
        $post(['credit_account_code' => '3311'])->assertSessionHasErrors('credit_account_code');   // NCC → loại mua hàng
        $post(['credit_account_code' => '1311'])->assertSessionHasErrors('credit_account_code');   // 131 cần KH
        $this->assertSame(0, StockEntry::count());

        $this->seedStock();
        $x = fn (array $o) => $this->post(route('warehouse.stock-exits.store'), $this->exitPayload($o));
        $x(['cost_account' => '1311'])->assertSessionHasErrors('cost_account');                    // 131 thiếu khách hàng
        $x(['issue_purpose' => 'internal_use', 'cost_account' => null])->assertSessionHasErrors('cost_account');

        $customer = Customer::create(['code' => 'KH-MIT', 'name' => 'KH', 'receivable_account_code' => '1311']);
        $x(['cost_account' => '1311', 'customer_id' => $customer->id, 'confirm' => true])->assertSessionHasNoErrors();
        $exit = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $line = JournalEntry::where('reference_type', 'stock_exit')->first()->lines()->where('account_code', '1311')->first();
        $this->assertSame(['customer', $customer->id], [$line->partner_type, (int) $line->partner_id]);
        $this->assertSame(StockExitStatus::Confirmed, $exit->status);
    }

    // ─── Xuất kho khác / dùng nội bộ ───────────────────────────────────────

    public function test_exit_other_uses_chosen_debit_account_at_system_cost(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]))->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $this->assertSame(StockExitStatus::Confirmed, $x->status);
        $this->assertSame([['811', 300_000, 0], ['1561', 0, 300_000]], $this->lines('stock_exit', $x->id));
        $this->assertSame([7.0, 700_000.0], $this->bal($this->p1));
    }

    public function test_internal_use_exit_confirms_with_chosen_account(): void
    {
        // Lỗi khảo sát: trước đây "Dùng nội bộ" không có chỗ nhập TK → xác nhận luôn lỗi
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['issue_purpose' => 'internal_use', 'cost_account' => '6422']))
            ->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $this->post(route('warehouse.stock-exits.confirm', $x))->assertSessionHas('success');

        $this->assertSame([['6422', 300_000, 0], ['1561', 0, 300_000]], $this->lines('stock_exit', $x->id));
        $this->assertStringContainsString('nội bộ', JournalEntry::where('reference_type', 'stock_exit')->value('description'));
    }

    public function test_exit_multiple_lines_with_different_debit_accounts(): void
    {
        $this->seedStock();
        $p = $this->exitPayload(['cost_account' => '6422', 'confirm' => true]);
        $p['items'][] = ['product_id' => $this->p2->id, 'quantity' => 2, 'unit_price' => 0, 'counter_account_code' => '6421'];
        $this->post(route('warehouse.stock-exits.store'), $p)->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $this->assertSame([['6422', 300_000, 0], ['1561', 0, 300_000], ['6421', 500_000, 0], ['1561', 0, 500_000]],
            $this->lines('stock_exit', $x->id));
    }

    public function test_non_manual_purpose_ignores_client_accounts(): void
    {
        $this->seedStock();
        $p = $this->exitPayload(['issue_purpose' => 'admin_expense', 'cost_account' => '811', 'confirm' => true]);
        $p['items'][0]['counter_account_code'] = '711';
        $this->post(route('warehouse.stock-exits.store'), $p)->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $this->assertNull($x->cost_account);
        $this->assertSame([['6422', 300_000, 0], ['1561', 0, 300_000]], $this->lines('stock_exit', $x->id));
    }

    // ─── Ngày hạch toán + khóa kỳ ──────────────────────────────────────────

    public function test_posting_date_differs_from_document_date(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'),
            $this->entryPayload(['posting_date' => '2026-12-02', 'confirm' => true]))->assertSessionHasNoErrors();
        $e = StockEntry::where('code', 'NK-MIT1')->firstOrFail();

        $this->assertSame('2026-11-20', $e->entry_date->toDateString());
        $je = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $e->id)->firstOrFail();
        $this->assertSame('2026-12-02', $je->entry_date->toDateString());

        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload())->assertSessionHasNoErrors();
        $this->assertSame('2026-11-22', StockExit::where('code', 'XK-MIT1')->first()->postingDate()->toDateString());
    }

    public function test_locked_posting_period_blocks_and_rolls_back_save_and_confirm(): void
    {
        AccountingPeriod::updateOrCreate(['year' => 2026, 'month' => 12], ['status' => 'locked']);
        $this->post(route('warehouse.stock-entries.manual.store'),
            $this->entryPayload(['posting_date' => '2026-12-02', 'confirm' => true]))->assertSessionHasErrors('confirm');
        $this->assertSame(0, StockEntry::count());
        $this->assertSame(0, StockMovement::count());

        // Ngày chứng từ thuộc kỳ khóa cũng bị chặn
        $this->post(route('warehouse.stock-entries.manual.store'),
            $this->entryPayload(['entry_date' => '2026-12-05', 'posting_date' => '2026-11-30', 'confirm' => true]))->assertSessionHasErrors('confirm');
        $this->assertSame(0, StockEntry::count());
    }

    public function test_exit_date_edit_blocked_when_posting_date_differs(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['posting_date' => '2026-11-25', 'confirm' => true]))
            ->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $this->expectExceptionMessage('ngày hạch toán riêng');
        app(\App\Services\StockExitDateService::class)->updateExitDate($x, '2026-11-23', 'test', auth()->user());
    }

    // ─── Rollback + không trùng ────────────────────────────────────────────

    public function test_journal_failure_rolls_back_save_and_confirm(): void
    {
        $this->seedStock();
        $this->p1->update(['inventory_account' => '156']); // TK tổng hợp → ghi sổ bị từ chối
        $before = $this->bal($this->p1);

        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]))->assertSessionHasErrors('confirm');

        $this->assertSame(0, StockExit::count());
        $this->assertSame($before, $this->bal($this->p1));
        $this->assertSame(0, StockMovement::where('source_type', StockExit::class)->count());
    }

    public function test_no_duplicate_journal_or_movements_on_repeat_confirm(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]));
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $this->post(route('warehouse.stock-exits.confirm', $x))->assertSessionHas('error');
        $this->assertSame(1, $this->activeJournals('stock_exit', $x->id));
        $this->assertSame(1, StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->count());
    }

    public function test_negative_stock_blocked_and_zero_quantity_leaves_zero_value(): void
    {
        $this->seedStock();
        $p = $this->exitPayload(['confirm' => true]);
        $p['items'][0]['quantity'] = 11;
        $this->post(route('warehouse.stock-exits.store'), $p)->assertSessionHasErrors();
        $this->assertSame(0, StockExit::count());

        $p['items'][0]['quantity'] = 10;
        $this->post(route('warehouse.stock-exits.store'), $p)->assertSessionHasNoErrors();
        $this->assertSame([0.0, 0.0], $this->bal($this->p1));
    }

    // ─── Thu hồi / sửa / xác nhận lại / hủy ───────────────────────────────

    public function test_recall_edit_reconfirm_and_cancel_exit_keeps_code_and_item_ids(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]));
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $itemId = $x->items()->value('id');

        $this->post(route('warehouse.stock-exits.recall', $x))->assertRedirect(route('warehouse.stock-exits.edit', $x));
        $x->refresh();
        $this->assertSame(StockExitStatus::Draft, $x->status);
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));
        $this->assertSame(0, $this->activeJournals('stock_exit', $x->id));

        // Sửa: SL 3 → 5, đổi TK Nợ, cố đổi mã (bị giữ nguyên), rồi Lưu & Xác nhận
        $p = $this->exitPayload(['code' => 'XK-KHAC', 'cost_account' => '6422', 'confirm' => true]);
        $p['items'][0]['quantity'] = 5;
        $this->put(route('warehouse.stock-exits.update', $x), $p)->assertSessionHasNoErrors();
        $x->refresh();

        $this->assertSame('XK-MIT1', $x->code);
        $this->assertSame(StockExitStatus::Confirmed, $x->status);
        $this->assertSame($itemId, $x->items()->value('id'));
        $this->assertSame(1, $this->activeJournals('stock_exit', $x->id));
        $this->assertSame([['6422', 500_000, 0], ['1561', 0, 500_000]], $this->lines('stock_exit', $x->id));
        $this->assertSame(-5, (int) StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->sum('quantity'));
        $this->assertSame([5.0, 500_000.0], $this->bal($this->p1));

        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('success');
        $this->assertSame(StockExitStatus::Cancelled, $x->fresh()->status);
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));
        $this->assertSame(0, (int) StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->sum('quantity'));
        $this->assertTrue($x->fresh()->wasEverConfirmed()); // không xóa vật lý được
    }

    public function test_recall_blocked_for_sales_and_project_exits_and_locked_period(): void
    {
        $x = StockExit::create(['code' => 'XK-MIT9', 'warehouse_id' => $this->wh->id, 'item_usage_type' => 'commercial',
            'issue_purpose' => 'sale_delivery', 'exit_date' => '2026-11-22', 'status' => StockExitStatus::Confirmed, 'created_by' => auth()->id()]);
        $this->post(route('warehouse.stock-exits.recall', $x))->assertSessionHas('error');
        $this->assertSame(StockExitStatus::Confirmed, $x->fresh()->status);

        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]));
        $y = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        AccountingPeriod::updateOrCreate(['year' => 2026, 'month' => 11], ['status' => 'locked']);
        $this->post(route('warehouse.stock-exits.recall', $y))->assertSessionHas('error');
        $this->assertSame(StockExitStatus::Confirmed, $y->fresh()->status);
    }

    public function test_recall_entry_edit_and_reconfirm_keeps_code(): void
    {
        $e = $this->seedStock();
        app(StockService::class)->recallEntry($e->fresh());

        $p = $this->entryPayload(['code' => 'NK-KHAC', 'credit_account_code' => '711', 'confirm' => true]);
        $p['items'][0]['quantity'] = 8;
        $this->put(route('warehouse.stock-entries.manual.update', $e), $p)->assertSessionHasNoErrors();
        $e->refresh();

        $this->assertSame('NK-MIT1', $e->code);
        $this->assertSame(StockEntryStatus::Confirmed, $e->status);
        $this->assertSame(1, $this->activeJournals('stock_entry', $e->id));
        $this->assertContains(['711', 0, 1_800_000], $this->lines('stock_entry', $e->id));
        $this->assertSame([8.0, 800_000.0], $this->bal($this->p1));
    }

    // ─── Xem trước ────────────────────────────────────────────────────────

    public function test_preview_matches_posted_journal_and_writes_nothing(): void
    {
        $this->seedStock();
        $p = $this->exitPayload(['cost_account' => '6422']);
        $p['items'][] = ['product_id' => $this->p2->id, 'quantity' => 2, 'unit_price' => 0, 'counter_account_code' => '6421'];
        $res = $this->postJson(route('warehouse.stock-exits.preview'), $p)->assertOk()->json();

        $this->assertTrue($res['journal']['balanced']);
        $this->assertSame(800_000, $res['journal']['total_debit']);
        $this->assertSame([7.0, 700_000], [(float) $res['movements'][0]['qty_after'], $res['movements'][0]['value_after']]);
        $this->assertSame(0, StockExit::count());

        $p['confirm'] = true;
        $this->post(route('warehouse.stock-exits.store'), $p)->assertSessionHasNoErrors();
        $posted = $this->lines('stock_exit', StockExit::first()->id);
        $this->assertSame(array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $res['journal']['lines']), $posted);

        $warn = $this->postJson(route('warehouse.stock-exits.preview'), $this->exitPayload(['cost_account' => '1561']))->json('warnings');
        $this->assertNotEmpty($warn);
    }
}

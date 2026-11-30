<?php

namespace Tests\Feature\Warehouse;

use App\Enums\StockEntryStatus;
use App\Enums\StockExitStatus;
use App\Models\JournalEntry;
use App\Models\StockEntry;
use App\Models\StockExit;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\VoucherJournalPostingService;
use App\Services\StockService;
use Illuminate\Support\Facades\Gate;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1_RELEASE — "Lưu, xác nhận & ghi sổ" + vòng đời phiếu đã xác nhận
 * có bút toán ĐÃ GHI SỔ: thu hồi, sửa SL/đơn giá/TK/ngày, ghi sổ lại, hủy.
 */
class ManualInventoryPostingLifecycleTest extends ManualInventoryTestCase
{
    private function journals(string $type, int $id): array
    {
        return JournalEntry::where('reference_type', $type)->where('reference_id', $id)->orderBy('id')
            ->get()->map(fn ($j) => [$j->status, str_starts_with($j->description, 'Đảo:')])->all();
    }

    private function postedLive(string $type, int $id): int
    {
        return JournalEntry::where('reference_type', $type)->where('reference_id', $id)->where('status', 'posted')
            ->whereRaw("description NOT LIKE 'Đảo:%'")->count();
    }

    /** Biến động kho không gắn phiếu còn tồn tại (mồ côi). */
    private function orphanMovements(): int
    {
        return StockMovement::where('source_type', StockExit::class)->whereNotIn('source_id', StockExit::select('id'))->count()
            + StockMovement::where('source_type', StockEntry::class)->whereNotIn('source_id', StockEntry::select('id'))->count();
    }

    public function test_save_confirm_and_post_creates_posted_journal_for_entry_and_exit(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['post' => true]))->assertSessionHasNoErrors();
        $e = StockEntry::where('code', 'NK-MIT1')->firstOrFail();
        $this->assertSame(StockEntryStatus::Confirmed, $e->status);
        $this->assertSame([['posted', false]], $this->journals('stock_entry', $e->id));

        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]))->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $this->assertSame(StockExitStatus::Confirmed, $x->status);
        $this->assertSame([['posted', false]], $this->journals('stock_exit', $x->id));
        $this->assertSame([['811', 300_000, 0], ['1561', 0, 300_000]], $this->lines('stock_exit', $x->id));

        // Lưu & Xác nhận (không ghi sổ) vẫn tạo bút toán nháp như cũ
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['code' => 'XK-MIT2', 'confirm' => true]));
        $y = StockExit::where('code', 'XK-MIT2')->firstOrFail();
        $this->assertSame([['draft', false]], $this->journals('stock_exit', $y->id));
    }

    public function test_post_requires_accounting_permission_and_writes_nothing(): void
    {
        $u = User::factory()->create(['email' => 'kho-only@test.local']);
        Gate::before(fn ($user, $ability) => $user->email === 'kho-only@test.local' ? ! str_starts_with($ability, 'accounting.') : null);
        $this->assertFalse(VoucherJournalPostingService::canPost($u));
        $this->actingAs($u);

        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['post' => true]))->assertForbidden();
        $this->assertSame(0, StockEntry::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_post_failure_rolls_back_voucher_stock_cost_and_journal(): void
    {
        $this->seedStock();
        $movements = StockMovement::count();
        $this->mock(VoucherJournalPostingService::class)->shouldReceive('postFor')->andThrow(new \RuntimeException('Ghi sổ lỗi giả lập'));

        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]))->assertSessionHasErrors('confirm');

        $this->assertSame(0, StockExit::count());
        $this->assertSame($movements, StockMovement::count());
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));
        $this->assertSame(0, JournalEntry::where('reference_type', 'stock_exit')->count());
    }

    public function test_posted_exit_recall_edit_all_fields_repost_and_cancel(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]));
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        // Thu hồi: bút toán đã ghi sổ → đảo (không xóa), kho + giá vốn hoàn nguyên
        $this->post(route('warehouse.stock-exits.recall', $x))->assertSessionHasNoErrors();
        $this->assertSame([['reversed', false], ['posted', true]], $this->journals('stock_exit', $x->id));
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));

        // Sửa SL, đơn giá, TK Nợ (chung + dòng), ngày chứng từ, ngày hạch toán → ghi sổ lại
        $p = $this->exitPayload(['exit_date' => '2026-11-25', 'posting_date' => '2026-11-26', 'cost_account' => '6422', 'post' => true]);
        $p['items'][0] = ['product_id' => $this->p1->id, 'quantity' => 4, 'unit_price' => 120_000, 'counter_account_code' => '6421'];
        $this->put(route('warehouse.stock-exits.update', $x), $p)->assertSessionHasNoErrors();
        $x->refresh();

        $this->assertSame('XK-MIT1', $x->code);
        $this->assertSame('2026-11-26', $x->postingDate()->toDateString());
        $this->assertSame(1, $this->postedLive('stock_exit', $x->id));
        $this->assertSame(1, $this->activeJournals('stock_exit', $x->id));
        $this->assertSame([['6421', 400_000, 0], ['1561', 0, 400_000]], $this->lines('stock_exit', $x->id));
        $live = JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $x->id)->where('status', 'posted')
            ->whereRaw("description NOT LIKE 'Đảo:%'")->first();
        $this->assertSame('2026-11-26', $live->entry_date->toDateString());
        $this->assertSame(-4, (int) StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->sum('quantity'));
        $this->assertSame([6.0, 600_000.0], $this->bal($this->p1));

        // Hủy: bút toán đã ghi sổ được đảo, kho về nguyên trạng, lịch sử còn đủ 4 bút toán
        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('success');
        $this->assertSame(StockExitStatus::Cancelled, $x->fresh()->status);
        $this->assertSame([['reversed', false], ['posted', true], ['reversed', false], ['posted', true]], $this->journals('stock_exit', $x->id));
        $this->assertSame(0, $this->activeJournals('stock_exit', $x->id));
        $this->assertSame([10.0, 1_000_000.0], $this->bal($this->p1));
        $this->assertSame(0, (int) StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->sum('quantity'));
        $this->assertSame(0, $this->orphanMovements());
    }

    public function test_posted_entry_recall_change_price_and_dates_then_repost(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['post' => true]));
        $e = StockEntry::where('code', 'NK-MIT1')->firstOrFail();

        app(StockService::class)->recallEntry($e->fresh());
        $this->assertSame([['reversed', false], ['posted', true]], $this->journals('stock_entry', $e->id));

        $p = $this->entryPayload(['entry_date' => '2026-11-21', 'posting_date' => '2026-11-23', 'credit_account_code' => '711', 'post' => true]);
        $p['items'][0]['unit_price'] = 110_000;
        $this->put(route('warehouse.stock-entries.manual.update', $e), $p)->assertSessionHasNoErrors();
        $e->refresh();

        $this->assertSame(StockEntryStatus::Confirmed, $e->status);
        $this->assertSame(1, $this->postedLive('stock_entry', $e->id));
        $this->assertContains(['711', 0, 2_100_000], $this->lines('stock_entry', $e->id));
        $this->assertSame([10.0, 1_100_000.0], $this->bal($this->p1));
        $this->assertSame(0, $this->orphanMovements());
    }

    public function test_entry_recall_blocked_when_later_exit_exists(): void
    {
        $e = $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]));

        try {
            app(StockService::class)->recallEntry($e->fresh());
            $this->fail('Phải chặn thu hồi phiếu nhập khi đã có phiếu xuất phát sinh sau.');
        } catch (\RuntimeException $ex) {
            $this->assertStringContainsString('Không thể thu hồi', $ex->getMessage());
        }
        $this->assertSame(StockEntryStatus::Confirmed, $e->fresh()->status);
        $this->assertSame(1, $this->activeJournals('stock_entry', $e->id));
        $this->assertSame([7.0, 700_000.0], $this->bal($this->p1));
    }

    public function test_recall_of_posted_exit_requires_posting_permission(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]));
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['code' => 'XK-MIT2', 'confirm' => true]));
        $posted = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $draftJe = StockExit::where('code', 'XK-MIT2')->firstOrFail();

        $u = User::factory()->create(['email' => 'kho-only@test.local']);
        Gate::before(fn ($user, $ability) => $user->email === 'kho-only@test.local' ? ! str_starts_with($ability, 'accounting.') : null);
        $this->actingAs($u);

        $this->post(route('warehouse.stock-exits.recall', $posted))->assertSessionHas('error');
        $this->assertSame(StockExitStatus::Confirmed, $posted->fresh()->status);
        $this->assertSame(1, $this->postedLive('stock_exit', $posted->id));

        // Bút toán còn nháp (chưa ghi sổ) → thủ kho thu hồi được như trước
        $this->post(route('warehouse.stock-exits.recall', $draftJe))->assertSessionHasNoErrors();
        $this->assertSame(StockExitStatus::Draft, $draftJe->fresh()->status);
    }

    /** Cast decimal:3 trả "3.000" → form gửi lại bị rule integer chặn; edit DTO phải trả số nguyên. */
    public function test_edit_form_round_trips_quantity_as_integer(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload());
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        $qty = null;
        $this->get(route('warehouse.stock-exits.edit', $x))->assertInertia(function ($pg) use (&$qty) {
            $qty = $pg->toArray()['props']['exit']['items'][0]['quantity'];
            return $pg;
        });
        $this->assertSame(3, $qty);

        $p = $this->exitPayload(['confirm' => true]);
        $p['items'][0]['quantity'] = $qty;
        $this->put(route('warehouse.stock-exits.update', $x), $p)->assertSessionHasNoErrors();
    }

    public function test_manual_purpose_with_project_usage_type_gets_clear_error(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['item_usage_type' => 'project']))
            ->assertSessionHasErrors('item_usage_type');
        $this->assertSame(0, StockExit::count());
    }

    public function test_show_pages_expose_journal_entries_with_status(): void
    {
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['code' => 'XK-X'])); // nháp: chưa có bút toán
        $e = $this->seedStock();

        $this->get(route('warehouse.stock-entries.show', $e))->assertInertia(fn ($pg) => $pg
            ->has('journalEntries', 1)->where('journalEntries.0.status', 'draft')->where('journalEntries.0.total', 2_000_000));
        $x = StockExit::where('code', 'XK-X')->firstOrFail();
        $this->get(route('warehouse.stock-exits.show', $x))->assertInertia(fn ($pg) => $pg->has('journalEntries', 0));
    }
}

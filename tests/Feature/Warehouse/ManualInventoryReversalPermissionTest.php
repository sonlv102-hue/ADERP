<?php

namespace Tests\Feature\Warehouse;

use App\Enums\StockEntryStatus;
use App\Enums\StockExitStatus;
use App\Http\Middleware\CustomRoleMiddleware;
use App\Models\JournalEntry;
use App\Models\StockEntry;
use App\Models\StockExit;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1_SECURITY_HOTFIX — thu hồi / hủy / sửa ngày phiếu kho có bút toán
 * ĐÃ GHI SỔ cần thêm accounting.journals.post + accounting.manage; bút toán còn nháp → quyền kho như cũ.
 */
class ManualInventoryReversalPermissionTest extends ManualInventoryTestCase
{
    /** Người chỉ có quyền kho (mọi quyền trừ accounting.*). */
    private function actAsWarehouseOnly(): void
    {
        $u = User::factory()->create(['email' => 'kho-only@test.local']);
        Gate::before(fn ($user, $ability) => $user->email === 'kho-only@test.local' ? ! str_starts_with($ability, 'accounting.') : null);
        $this->actingAs($u);
    }

    /** Ảnh chụp kho + giá vốn + bút toán để so sánh trước/sau khi bị từ chối. */
    private function snapshot(): array
    {
        return [
            $this->bal($this->p1),
            StockMovement::orderBy('id')->get(['id', 'quantity', 'status'])->toArray(),
            JournalEntry::orderBy('id')->get(['id', 'status', 'entry_date'])->toArray(),
            StockEntry::orderBy('id')->pluck('status', 'id')->map->value->all(),
            StockExit::orderBy('id')->pluck('status', 'id')->map->value->all(),
        ];
    }

    /** NK-MIT1 + XK-MIT1 đều đã ghi sổ (phiếu nhập có SL còn dư để thu hồi không bị chặn bởi phiếu xuất sau). */
    private function postedPair(): array
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT0', 'confirm' => true]));
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['post' => true]))->assertSessionHasNoErrors();
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['post' => true]))->assertSessionHasNoErrors();

        return [StockEntry::where('code', 'NK-MIT1')->firstOrFail(), StockExit::where('code', 'XK-MIT1')->firstOrFail()];
    }

    public function test_warehouse_only_user_cannot_recall_cancel_or_redate_posted_vouchers(): void
    {
        [$e, $x] = $this->postedPair();
        $this->actAsWarehouseOnly();
        $before = $this->snapshot();

        $this->post(route('warehouse.stock-entries.recall', $e))->assertSessionHas('error');
        $this->post(route('warehouse.stock-entries.cancel', $e))->assertSessionHas('error');
        $this->post(route('warehouse.stock-exits.recall', $x))->assertSessionHas('error');
        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('error');
        $this->withoutMiddleware(CustomRoleMiddleware::class)
            ->post(route('warehouse.stock-exits.edit-date', $x), ['new_date' => '2026-11-15', 'reason' => 'thử'])
            ->assertSessionHas('error');

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(StockEntryStatus::Confirmed, $e->fresh()->status);
        $this->assertSame(StockExitStatus::Confirmed, $x->fresh()->status);

        $this->get(route('warehouse.stock-entries.show', $e))->assertInertia(fn ($pg) => $pg->where('postedLocked', true));
        $this->get(route('warehouse.stock-exits.show', $x))->assertInertia(fn ($pg) => $pg->where('postedLocked', true));
    }

    public function test_full_rights_user_can_recall_and_cancel_posted_vouchers(): void
    {
        [$e, $x] = $this->postedPair();
        $this->get(route('warehouse.stock-exits.show', $x))->assertInertia(fn ($pg) => $pg->where('postedLocked', false));

        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('success');
        $this->assertSame(StockExitStatus::Cancelled, $x->fresh()->status);
        $this->assertSame(0, $this->activeJournals('stock_exit', $x->id));

        $this->post(route('warehouse.stock-entries.recall', $e))->assertSessionHas('success');
        $this->assertSame(StockEntryStatus::Draft, $e->fresh()->status);
        $this->assertSame(0, $this->activeJournals('stock_entry', $e->id));

        $this->post(route('warehouse.stock-entries.cancel', $e))->assertSessionHas('success');
        $this->assertSame(StockEntryStatus::Cancelled, $e->fresh()->status);
    }

    public function test_unposted_vouchers_still_work_with_warehouse_rights_only(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT0', 'confirm' => true]));
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]));
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['confirm' => true]));
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT2', 'confirm' => true]));
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $e1 = StockEntry::where('code', 'NK-MIT1')->firstOrFail();
        $e2 = StockEntry::where('code', 'NK-MIT2')->firstOrFail();
        $this->actAsWarehouseOnly();

        $this->get(route('warehouse.stock-entries.show', $e1))->assertInertia(fn ($pg) => $pg->where('postedLocked', false));
        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('success');
        $this->assertSame(StockExitStatus::Cancelled, $x->fresh()->status);
        $this->post(route('warehouse.stock-entries.recall', $e1))->assertSessionHas('success');
        $this->assertSame(StockEntryStatus::Draft, $e1->fresh()->status);
        $this->post(route('warehouse.stock-entries.cancel', $e2))->assertSessionHas('success');
        $this->assertSame(StockEntryStatus::Cancelled, $e2->fresh()->status);
    }

    /**
     * Mô phỏng thao tác đồng thời: bút toán còn NHÁP lúc request bắt đầu, kế toán ghi sổ xong đúng lúc
     * phiếu được khóa → kiểm tra quyền phải đọc lại trạng thái SAU khi khóa và từ chối, không đảo sổ.
     */
    public function test_posting_that_lands_just_before_the_lock_is_still_enforced(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT0', 'confirm' => true]));
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]))->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $je = JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $x->id)->firstOrFail();
        $this->assertSame('draft', $je->status);
        $this->actAsWarehouseOnly();
        $before = $this->snapshot(); // cập nhật giả lập nằm trong cùng transaction nên cũng bị rollback

        $flipped = false;
        $levels = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$flipped, &$levels, $je) {
            if (! $flipped && str_contains($q->sql, '"stock_exits"."id" = ?')) {   // khóa phiếu trong guardReversal
                $flipped = true;
                DB::table('journal_entries')->where('id', $je->id)->update(['status' => 'posted']); // "kế toán vừa ghi sổ"
            }
            if (str_contains($q->sql, 'from "journal_entries"') && str_contains($q->sql, 'reference_type')) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHas('error');

        $this->assertTrue($flipped);
        $this->assertGreaterThanOrEqual(1, $levels[0] ?? 0, 'Kiểm tra bút toán phải chạy bên trong transaction');
        $this->assertSame(StockExitStatus::Confirmed, $x->fresh()->status);
        $this->assertSame($before, $this->snapshot());
    }

    /** Chiều ngược lại: màn kế toán giữ bản bút toán nháp cũ trong khi phiếu vừa bị thu hồi/hủy → không ghi sổ lại. */
    public function test_mark_posted_rereads_status_under_lock_and_refuses_stale_draft(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT0', 'confirm' => true]));
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['confirm' => true]));
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        $stale = JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $x->id)->firstOrFail();

        DB::table('journal_entries')->where('id', $stale->id)->update(['status' => 'voided']); // thu hồi/hủy vừa commit

        try {
            app(\App\Services\AccountingService::class)->markPosted($stale);
            $this->fail('Không được ghi sổ bút toán đã đổi trạng thái.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Nháp', $e->getMessage());
        }
        $this->assertSame('voided', DB::table('journal_entries')->where('id', $stale->id)->value('status'));
    }
}

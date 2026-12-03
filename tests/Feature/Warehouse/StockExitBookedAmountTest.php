<?php

namespace Tests\Feature\Warehouse;

use App\Models\StockExit;
use App\Models\StockMovement;
use App\Services\Reports\StockMovementDetailReportService;

/**
 * UAT_IMPROVEMENT A — giá trị phiếu xuất đồng nhất giữa form/nháp, màn chi tiết, PDF, bút toán, biến động kho, báo cáo/Excel.
 * Đơn giá client gửi lên bị bỏ qua: backend tự tính giá vốn dự kiến; phiếu đã xác nhận dùng giá vốn thực tế lúc xác nhận.
 */
class StockExitBookedAmountTest extends ManualInventoryTestCase
{
    /** p1: 10×100.000 + 3×100.001 → AVCO lẻ (100.000,2307…); p2: 4×250.000. */
    private function seedOddCost(): void
    {
        $this->seedStock();
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT2', 'confirm' => true,
            'items' => [['product_id' => $this->p1->id, 'quantity' => 3, 'unit_price' => 100_001, 'tax_rate' => 0]]]))
            ->assertSessionHasNoErrors();
    }

    /** Phiếu 2 dòng, client cố gửi đơn giá sai (120.000 / 1). */
    private function twoLinePayload(array $o = []): array
    {
        return $this->exitPayload($o + ['items' => [
            ['product_id' => $this->p1->id, 'quantity' => 7, 'unit_price' => 120_000],
            ['product_id' => $this->p2->id, 'quantity' => 3, 'unit_price' => 1],
        ]]);
    }

    private function pdf(StockExit $x): string
    {
        $x->load(['warehouse', 'customer', 'order', 'creator', 'items.product', 'items.serials']);

        return view('pdf.stock_exit', ['stockExit' => $x])->render();
    }

    private function journalDebit(StockExit $x): int
    {
        return collect($this->lines('stock_exit', $x->id))->sum(fn ($l) => $l[1]);
    }

    public function test_draft_ignores_client_unit_price_and_uses_backend_expected_cost(): void
    {
        $this->seedOddCost();
        $this->post(route('warehouse.stock-exits.store'), $this->twoLinePayload())->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();
        [$i1, $i2] = $x->items()->orderBy('id')->get()->all();

        $this->assertEqualsWithDelta(100_000.23, (float) $i1->unit_price, 0.001);
        $this->assertEquals(250_000, (float) $i2->unit_price);
        $html = $this->pdf($x);
        $this->assertStringNotContainsString('120.000', $html);
        $this->assertStringContainsString('750.000', $html);

        // Sửa nháp vẫn bỏ qua đơn giá client
        $this->put(route('warehouse.stock-exits.update', $x), $this->twoLinePayload(['code' => 'XK-MIT1']))->assertSessionHasNoErrors();
        $this->assertEquals(250_000, (float) $x->items()->where('product_id', $this->p2->id)->value('unit_price'));
    }

    public function test_confirmed_posted_recalled_cancelled_amounts_match_journal_movements_pdf_and_report(): void
    {
        $this->seedOddCost();
        $this->post(route('warehouse.stock-exits.store'), $this->twoLinePayload(['post' => true]))->assertSessionHasNoErrors();
        $x = StockExit::where('code', 'XK-MIT1')->firstOrFail();

        // 7 × 100.000,2307… = 700.001,6 → 700.002 ; 3 × 250.000 = 750.000 ; tổng 1.450.002
        $booked = $x->items->map->bookedAmount()->all();
        $this->assertEquals([700_002.0, 750_000.0], $booked);
        $this->assertSame(1_450_002, $this->journalDebit($x));
        $mov = -StockMovement::where('source_type', StockExit::class)->where('source_id', $x->id)->sum('amount');
        $this->assertEqualsWithDelta(1_450_002, $mov, 1);

        $this->get(route('warehouse.stock-exits.show', $x))->assertInertia(fn ($pg) => $pg
            ->where('exit.items.0.total', fn ($v) => (float) $v === 700002.0)
            ->where('exit.items.1.total', fn ($v) => (float) $v === 750000.0));
        $html = $this->pdf($x);
        $this->assertStringContainsString('1.450.002', $html);
        $this->assertStringNotContainsString('840.000', $html); // 7 × 120.000 gõ tay

        $rows = (new StockMovementDetailReportService())->buildStockExitRows(['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
        $r = collect($rows)->firstWhere('product_code', 'SP-MIT1');
        $this->assertEqualsWithDelta(700_002, $r['quantity'] * $r['unit_price'], 1);

        // Mở / in lại không tính lại giá vốn lịch sử
        $before = $x->items()->orderBy('id')->pluck('total_cost')->all();
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['code' => 'NK-MIT3', 'confirm' => true,
            'items' => [['product_id' => $this->p1->id, 'quantity' => 5, 'unit_price' => 500_000, 'tax_rate' => 0]]]));
        $this->pdf($x->fresh());
        $this->get(route('warehouse.stock-exits.show', $x))->assertOk();
        $this->assertSame($before, $x->items()->orderBy('id')->pluck('total_cost')->all());

        // Sản phẩm đã xóa mềm vẫn mở được màn chi tiết và in phiếu
        $this->p2->delete();
        $this->get(route('warehouse.stock-exits.show', $x))->assertOk();
        $this->get(route('warehouse.stock-exits.pdf', $x))->assertOk();
        $this->p2->restore();

        // Thu hồi → nháp: hiển thị giá vốn dự kiến (backend), không phải giá trị cũ
        $this->post(route('warehouse.stock-exits.recall', $x))->assertSessionHasNoErrors();
        $this->assertNull($x->items()->first()->cost_source);

        // Xác nhận lại rồi hủy: phiếu hủy giữ giá trị lúc xác nhận
        $this->post(route('warehouse.stock-exits.confirm', $x))->assertSessionHasNoErrors();
        $confirmedTotal = $x->fresh()->items->sum->bookedAmount();
        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $x->fresh()->status->value);
        $this->assertEquals($confirmedTotal, $x->fresh()->items->sum->bookedAmount());
    }
}

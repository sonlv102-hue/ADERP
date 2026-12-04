<?php

namespace Tests\Feature\Purchasing;

use App\Enums\PurchaseInvoiceStatus;
use App\Models\AccountCode;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockEntry;
use App\Models\Supplier;
use App\Services\AccountingService;
use App\Services\ProjectDirectMaterialService;
use App\Services\PurchaseInvoiceService;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Warehouse\ManualInventoryTestCase;

/** Rà soát bàn giao bản 4cb4d59 (04/12/2026): tổng tiền khớp bút toán, chặn sửa tiền hóa đơn hàng hóa cũ, đồng bộ dòng theo ID. */
class PurchaseInvoiceAmountAndLineSyncTest extends ManualInventoryTestCase
{
    private function invoice(?string $type = 'management_expense', string $status = 'reviewing'): PurchaseInvoice
    {
        AccountCode::firstOrCreate(['code' => '3312'], ['name' => '3312', 'type' => 'liability', 'normal_balance' => 'credit', 'is_detail' => true, 'is_active' => true]);
        $sup = Supplier::firstOrCreate(['code' => 'AL-NCC'], ['name' => 'NCC', 'payable_account_code' => '3311']);
        $n = PurchaseInvoice::count() + 1;
        $po = PurchaseOrder::create(['code' => "AL-PO{$n}", 'supplier_id' => $sup->id, 'warehouse_id' => $this->wh->id, 'order_date' => now(), 'status' => 'sent', 'total' => 100000, 'created_by' => auth()->id()]);

        return PurchaseInvoice::create(['code' => "AL-PI{$n}", 'purchase_order_id' => $po->id, 'supplier_id' => $sup->id, 'invoice_type' => $type,
            'expense_account_code' => '6422', 'invoice_date' => now(), 'subtotal' => 100000, 'tax_amount' => 0, 'total' => 100000, 'status' => $status, 'created_by' => auth()->id()]);
    }

    private function edit(PurchaseInvoice $invoice, array $changes)
    {
        return $this->put(route('purchasing.purchase-invoices.update', $invoice), array_merge([
            'subtotal' => 100000, 'tax_amount' => 0, 'total' => 100000, 'invoice_type' => $invoice->invoice_type?->value,
            'expense_account_code' => $invoice->expense_account_code,
        ], $changes));
    }

    private function journalCredit(PurchaseInvoice $invoice): float
    {
        return (float) JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)
            ->whereIn('status', ['posted', 'draft'])->whereRaw("description NOT LIKE 'Đảo:%'")->sole()->lines()->sum('credit');
    }

    private function net331(): float
    {
        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->whereIn('j.status', JournalEntry::LEDGER_STATUSES)->where('l.account_code', 'like', '331%')->selectRaw('SUM(l.credit - l.debit) v')->value('v');
    }

    /** Hóa đơn dự án 2 dòng A=40.000, B=60.000 đã hợp lệ; vật tư dự án liên kết dòng A. */
    private function projectInvoiceWithMaterial(): array
    {
        $invoice = $this->invoice('project_construction');
        $customer = Customer::create(['code' => 'AL-KH', 'name' => 'KH']);
        $project = Project::create(['code' => 'AL-DA', 'name' => 'DA', 'customer_id' => $customer->id, 'status' => 'in_progress', 'created_by' => auth()->id()]);
        $invoice->update(['project_id' => $project->id, 'expense_account_code' => '154']);
        $line = fn ($d, $amt, $i) => ['description' => $d, 'account_code' => '154', 'credit_account_code' => '3312', 'project_id' => $project->id, 'amount' => $amt, 'tax_amount' => 0, 'sort_order' => $i];
        $a = $invoice->items()->create($line('Material A', 40000, 0));
        $b = $invoice->items()->create($line('Material B', 60000, 1));
        app(PurchaseInvoiceService::class)->transition($invoice, PurchaseInvoiceStatus::Valid);
        $material = app(ProjectDirectMaterialService::class)->create($project, [
            'product_name' => 'Material A', 'quantity' => 1, 'unit_price' => 40000, 'occurrence_date' => now()->toDateString(),
            'handling_type' => 'invoice_link', 'purchase_invoice_item_id' => $a->id,
        ]);

        return [$invoice->fresh(), $project, $a, $b, $material];
    }

    private function payload($item): array
    {
        return ['id' => $item->id, 'description' => $item->description, 'account_code' => $item->account_code, 'credit_account_code' => $item->credit_account_code,
            'project_id' => $item->project_id, 'amount' => (float) $item->amount, 'tax_amount' => (float) $item->tax_amount];
    }

    // ── P1: tổng tiền phải khớp bút toán ──────────────────────────────────

    public function test_header_total_that_disagrees_with_subtotal_and_tax_is_rejected_on_edit(): void
    {
        $invoice = $this->invoice();
        app(PurchaseInvoiceService::class)->transition($invoice, PurchaseInvoiceStatus::Valid);

        $this->edit($invoice, ['total' => 200000])->assertSessionHasErrors('total');
        $this->assertEquals(100000, (float) $invoice->fresh()->total);
        $this->assertEquals($this->journalCredit($invoice), (float) $invoice->fresh()->total);
    }

    public function test_create_rejects_inconsistent_totals_and_accepts_consistent_ones(): void
    {
        $sup = Supplier::create(['code' => 'AL-NEW', 'name' => 'NCC', 'payable_account_code' => '3311']);
        $po = PurchaseOrder::create(['code' => 'AL-PO-NEW', 'supplier_id' => $sup->id, 'warehouse_id' => $this->wh->id, 'order_date' => now(), 'status' => 'sent', 'total' => 110000, 'created_by' => auth()->id()]);
        $base = ['supplier_id' => $sup->id, 'purchase_order_id' => $po->id, 'invoice_type' => 'management_expense', 'expense_account_code' => '6422', 'invoice_date' => now()->toDateString()];
        $item = ['account_code' => '6422', 'credit_account_code' => '3312', 'amount' => 100000, 'vat_rate' => 10, 'tax_amount' => 10000];

        $this->post(route('purchasing.purchase-invoices.store'), $base + ['code' => 'AL-C1', 'subtotal' => 100000, 'tax_amount' => 10000, 'total' => 150000])
            ->assertSessionHasErrors('total');
        $this->post(route('purchasing.purchase-invoices.store'), $base + ['code' => 'AL-C2', 'subtotal' => 300000, 'tax_amount' => 30000, 'total' => 330000, 'items' => [$item]])
            ->assertSessionHasErrors('subtotal');
        $this->assertSame(0, PurchaseInvoice::whereIn('code', ['AL-C1', 'AL-C2'])->count());

        $this->post(route('purchasing.purchase-invoices.store'), $base + ['code' => 'AL-C3', 'subtotal' => 100000, 'tax_amount' => 10000, 'total' => 110000, 'items' => [$item]])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $created = PurchaseInvoice::where('code', 'AL-C3')->sole();
        $this->assertEquals([100000, 10000, 110000], [(float) $created->subtotal, (float) $created->tax_amount, (float) $created->total]);

        $created->update(['status' => 'reviewing']);
        app(PurchaseInvoiceService::class)->transition($created, PurchaseInvoiceStatus::Valid);
        $this->assertEquals(110000, $this->journalCredit($created));
    }

    // ── P1: hóa đơn hàng hóa cũ (chưa có loại) không sửa được tiền ────────

    public function test_legacy_goods_invoice_amount_and_type_edits_are_blocked(): void
    {
        $invoice = $this->invoice(null);
        $po = $invoice->purchaseOrder;
        $poLine = $po->items()->create(['product_id' => $this->p1->id, 'quantity' => 1, 'unit_price' => 100000, 'vat_rate' => 0, 'line_type' => 'goods']);
        $entry = StockEntry::create(['code' => 'AL-NK', 'purchase_order_id' => $po->id, 'warehouse_id' => $this->wh->id, 'entry_date' => now(), 'status' => 'draft', 'created_by' => auth()->id()]);
        $entry->items()->create(['product_id' => $this->p1->id, 'purchase_order_item_id' => $poLine->id, 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]);
        app(StockService::class)->confirmEntry($entry);
        app(AccountingService::class)->markPosted(JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $entry->id)->sole());
        $invoice->update(['status' => 'valid']);
        $this->assertTrue(app(PurchaseInvoiceService::class)->isGoodsPurchase($invoice));

        $this->edit($invoice, ['subtotal' => 200000, 'total' => 200000])->assertSessionHas('error');
        $this->assertEquals(100000, (float) $invoice->fresh()->total);

        // Đổi sang loại dịch vụ để vượt chặn → vẫn bị chặn
        $this->edit($invoice, ['subtotal' => 200000, 'total' => 200000, 'invoice_type' => 'management_expense'])->assertSessionHas('error');
        $this->assertNull($invoice->fresh()->invoice_type);
        $this->assertEquals(100000, $this->net331());

        $this->edit($invoice, ['notes' => 'Chỉ ghi chú'])->assertSessionMissing('error');
        $this->assertSame('Chỉ ghi chú', $invoice->fresh()->notes);
    }

    // ── P1: liên kết vật tư dự án không bị chuyển sang dòng khác ──────────

    public function test_removing_linked_line_is_blocked_and_link_is_not_retargeted(): void
    {
        [$invoice, $project, , $b, $material] = $this->projectInvoiceWithMaterial();

        $this->edit($invoice, ['subtotal' => 60000, 'total' => 60000, 'project_id' => $project->id, 'items' => [$this->payload($b)]])
            ->assertSessionHasErrors('items');
        $this->assertSame('Material A', $material->fresh()->purchaseInvoiceItem?->description);
        $this->assertSame(2, $invoice->items()->count());

        // Gửi dòng B KHÔNG kèm ID (client cũ) → dòng A, B bị coi là xóa → vẫn chặn vì A đang liên kết
        $noId = array_diff_key($this->payload($b), ['id' => 1]);
        $this->edit($invoice, ['subtotal' => 60000, 'total' => 60000, 'project_id' => $project->id, 'items' => [$noId]])->assertSessionHasErrors('items');
        $this->assertSame('Material A', $material->fresh()->purchaseInvoiceItem?->description);
    }

    public function test_delete_middle_line_and_reorder_keep_links_by_id(): void
    {
        [$invoice, $project, $a, $b, $material] = $this->projectInvoiceWithMaterial();
        $c = $invoice->items()->create(['description' => 'Material C', 'account_code' => '154', 'credit_account_code' => '3312', 'project_id' => $project->id, 'amount' => 30000, 'tax_amount' => 0, 'sort_order' => 2]);

        // Xóa dòng giữa (B), đảo thứ tự C lên trước A, thêm dòng mới D
        $d = ['description' => 'Material D', 'account_code' => '154', 'credit_account_code' => '3312', 'project_id' => $project->id, 'amount' => 5000, 'tax_amount' => 0];
        $this->edit($invoice, ['subtotal' => 75000, 'total' => 75000, 'project_id' => $project->id,
            'items' => [$this->payload($c), $this->payload($a), $d]])->assertSessionHasNoErrors();

        $this->assertNull($b->fresh());
        $this->assertSame(['Material C', 'Material A'], [$c->fresh()->description, $a->fresh()->description]);
        $this->assertSame([0, 1], [$c->fresh()->sort_order, $a->fresh()->sort_order]);
        $this->assertSame($a->id, $material->fresh()->purchase_invoice_item_id);
        $this->assertSame(['Material C', 'Material A', 'Material D'], $invoice->items()->orderBy('sort_order')->pluck('description')->all());

        // Bút toán + chi phí dở dang theo dòng mới: mỗi dòng 1 WIP, trỏ đúng ID dòng còn tồn tại
        $this->assertEquals(75000, $this->journalCredit($invoice));
        $wip = ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $invoice->id)->where('status', 'active')->get();
        $this->assertEquals(75000, $wip->sum('amount'));
        $this->assertEqualsCanonicalizing($invoice->items()->pluck('id')->all(), $wip->pluck('source_item_id')->all());
    }

    public function test_line_id_of_another_invoice_is_rejected(): void
    {
        [$invoice, $project, $a, $b] = $this->projectInvoiceWithMaterial();
        $other = $this->invoice('management_expense');
        $foreign = $other->items()->create(['description' => 'Khác', 'account_code' => '6422', 'credit_account_code' => '3312', 'amount' => 100000, 'tax_amount' => 0, 'sort_order' => 0]);

        $this->edit($invoice, ['project_id' => $project->id, 'items' => [$this->payload($a), $this->payload($b), array_merge($this->payload($b), ['id' => $foreign->id, 'amount' => 0])]])
            ->assertSessionHasErrors('items.2.id');
        $this->assertSame('Khác', $foreign->fresh()->description);
        $this->assertSame($other->id, $foreign->fresh()->purchase_invoice_id);
        $this->assertSame(2, $invoice->items()->count());

        // Gửi trùng ID → từ chối, không ghi đè
        $this->edit($invoice, ['project_id' => $project->id, 'items' => [$this->payload($a), array_merge($this->payload($a), ['amount' => 60000, 'description' => 'X'])]])
            ->assertSessionHasErrors('items.1.id');
        $this->assertSame('Material A', $a->fresh()->description);
    }
}

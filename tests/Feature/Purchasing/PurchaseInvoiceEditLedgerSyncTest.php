<?php

namespace Tests\Feature\Purchasing;

use App\Enums\PurchaseInvoiceStatus;
use App\Models\AccountCode;
use App\Models\AccountingPeriod;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockEntry;
use App\Models\Supplier;
use App\Services\Accounting\AccountBalanceService;
use App\Services\AccountingService;
use App\Services\Inventory\Integrity\IntegrityValueReconciliation;
use App\Services\PurchaseInvoiceService;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Warehouse\ManualInventoryTestCase;

/** Đánh giá lại lần 2 (04/12/2026): sửa hóa đơn mua đã hợp lệ — hàng hóa, ứng trước, liên kết WIP; đối chiếu kho sau đảo. */
class PurchaseInvoiceEditLedgerSyncTest extends ManualInventoryTestCase
{
    private function invoice(string $type, string $status = 'valid'): PurchaseInvoice
    {
        AccountCode::firstOrCreate(['code' => '3312'], ['name' => '3312', 'type' => 'liability', 'normal_balance' => 'credit', 'is_detail' => true, 'is_active' => true]);
        $sup = Supplier::create(['code' => 'ES-NCC', 'name' => 'NCC', 'payable_account_code' => '3311']);
        $po = PurchaseOrder::create(['code' => 'ES-PO', 'supplier_id' => $sup->id, 'warehouse_id' => $this->wh->id, 'order_date' => now(), 'status' => 'sent', 'total' => 100000, 'created_by' => auth()->id()]);

        return PurchaseInvoice::create(['code' => 'ES-PI', 'purchase_order_id' => $po->id, 'supplier_id' => $sup->id, 'invoice_type' => $type,
            'expense_account_code' => '6422', 'invoice_date' => now(), 'subtotal' => 100000, 'tax_amount' => 0, 'total' => 100000, 'status' => $status, 'created_by' => auth()->id()]);
    }

    private function edit(PurchaseInvoice $invoice, int $amount, array $extra = [])
    {
        return $this->put(route('purchasing.purchase-invoices.update', $invoice), array_merge([
            'subtotal' => $amount, 'tax_amount' => 0, 'total' => $amount, 'invoice_type' => $invoice->invoice_type->value,
            'expense_account_code' => $invoice->expense_account_code,
        ], $extra));
    }

    private function net331(): float
    {
        return (float) DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->whereIn('j.status', JournalEntry::LEDGER_STATUSES)->where('l.account_code', 'like', '331%')->selectRaw('SUM(l.credit - l.debit) v')->value('v');
    }

    public function test_goods_invoice_amount_edit_is_blocked_but_notes_edit_allowed(): void
    {
        $invoice = $this->invoice('resale_goods');
        $po = $invoice->purchaseOrder;
        $line = $po->items()->create(['product_id' => $this->p1->id, 'quantity' => 1, 'unit_price' => 100000, 'vat_rate' => 0]);
        $entry = StockEntry::create(['code' => 'ES-NK', 'purchase_order_id' => $po->id, 'warehouse_id' => $this->wh->id, 'entry_date' => now(), 'status' => 'draft', 'created_by' => auth()->id()]);
        $entry->items()->create(['product_id' => $this->p1->id, 'purchase_order_item_id' => $line->id, 'quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 0]);
        app(StockService::class)->confirmEntry($entry);
        app(AccountingService::class)->markPosted(JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $entry->id)->sole());

        $this->edit($invoice, 200000)->assertSessionHas('error');
        $this->assertEquals(100000, (float) $invoice->fresh()->total);
        $this->assertEquals(100000, $this->net331());

        $this->edit($invoice, 200000, ['invoice_type' => 'management_expense'])->assertSessionHas('error');
        $this->assertSame('resale_goods', $invoice->fresh()->invoice_type->value);

        $this->edit($invoice, 100000, ['notes' => 'Chỉ ghi chú'])->assertSessionMissing('error');
        $this->assertSame('Chỉ ghi chú', $invoice->fresh()->notes);
        $this->assertEquals(100000, $this->net331());
    }

    public function test_edit_invoice_paid_by_advance_reopens_remaining_debt(): void
    {
        $invoice = $this->invoice('management_expense', 'paid');
        $invoice->update(['advance_allocated_amount' => 100000]);

        $this->edit($invoice, 200000)->assertSessionMissing('error');
        $this->assertEquals(100000, $invoice->fresh()->amountDue());
        $this->assertSame(PurchaseInvoiceStatus::PartialPaid, $invoice->fresh()->status);

        $this->edit($invoice->fresh(), 50000)->assertSessionHas('error'); // thấp hơn phần đã cấn trừ
        $this->assertEquals(200000, (float) $invoice->fresh()->total);
    }

    private function projectInvoice(): array
    {
        $invoice = $this->invoice('project_construction', 'reviewing');
        $customer = Customer::create(['code' => 'ES-KH', 'name' => 'KH']);
        $project = Project::create(['code' => 'ES-DA', 'name' => 'DA', 'customer_id' => $customer->id, 'status' => 'in_progress', 'created_by' => auth()->id()]);
        $invoice->update(['project_id' => $project->id]);
        $items = [['account_code' => '154', 'credit_account_code' => '3312', 'project_id' => $project->id, 'amount' => 100000, 'tax_amount' => 0, 'description' => 'VT']];
        $invoice->items()->create($items[0]);
        app(PurchaseInvoiceService::class)->transition($invoice, PurchaseInvoiceStatus::Valid);

        return [$invoice->fresh(), $project, $items];
    }

    private function activeWip(PurchaseInvoice $invoice): ProjectWipEntry
    {
        return ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $invoice->id)->where('status', 'active')->sole();
    }

    public function test_notes_edit_keeps_wip_linked_to_existing_invoice_line(): void
    {
        [$invoice, $project, $items] = $this->projectInvoice();
        $itemId = $invoice->items()->value('id');
        $items[0]['id'] = $itemId; // form gửi kèm ID dòng → cập nhật đúng dòng

        $this->edit($invoice, 100000, ['project_id' => $project->id, 'items' => $items, 'notes' => 'Chỉ ghi chú'])->assertSessionMissing('error');

        $this->assertSame($itemId, $invoice->items()->sole()->id);
        $this->assertSame($itemId, $this->activeWip($invoice)->source_item_id);
    }

    public function test_amount_edit_recreates_wip_on_same_line(): void
    {
        [$invoice, $project, $items] = $this->projectInvoice();
        $itemId = $invoice->items()->value('id');
        $items[0]['id'] = $itemId;
        $items[0]['amount'] = 150000;

        $this->edit($invoice, 150000, ['project_id' => $project->id, 'items' => $items])->assertSessionMissing('error');

        $wip = $this->activeWip($invoice);
        $this->assertSame($itemId, $wip->source_item_id);
        $this->assertEquals(150000, (float) $wip->amount);
        $this->assertEquals(1, ProjectWipEntry::where('source_id', $invoice->id)->where('status', 'cancelled')->count());
    }

    private function wip154Gap(PurchaseInvoice $invoice): array
    {
        $je = JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)
            ->whereIn('status', ['posted', 'draft'])->whereRaw("description NOT LIKE 'Đảo:%'")->sole();
        $active = ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $invoice->id)->where('status', 'active');

        return [(float) $je->lines()->where('account_code', '154')->sum('debit'), (float) $active->sum('amount'), $active->count()];
    }

    public function test_switching_lines_to_header_total_keeps_wip_in_sync(): void
    {
        [$invoice, $project] = $this->projectInvoice();
        $invoice->update(['expense_account_code' => '154']);

        $this->edit($invoice->fresh(), 100000, ['project_id' => $project->id, 'items' => []])->assertSessionMissing('error');
        $this->assertSame(0, $invoice->items()->count());
        $this->assertSame([100000.0, 100000.0, 1], $this->wip154Gap($invoice));

        // sửa tiếp ở chế độ tổng tiền: WIP cũ hủy, dựng lại 1 WIP theo số mới
        $this->edit($invoice->fresh(), 120000, ['project_id' => $project->id, 'items' => []])->assertSessionMissing('error');
        $this->assertSame([120000.0, 120000.0, 1], $this->wip154Gap($invoice));
    }

    public function test_header_total_project_invoice_creates_wip_on_validation(): void
    {
        $invoice = $this->invoice('project_construction', 'reviewing');
        $customer = Customer::create(['code' => 'ES-KH', 'name' => 'KH']);
        $project = Project::create(['code' => 'ES-DA', 'name' => 'DA', 'customer_id' => $customer->id, 'status' => 'in_progress', 'created_by' => auth()->id()]);
        $invoice->update(['project_id' => $project->id, 'expense_account_code' => '154']);

        app(PurchaseInvoiceService::class)->transition($invoice, PurchaseInvoiceStatus::Valid);
        $this->assertSame([100000.0, 100000.0, 1], $this->wip154Gap($invoice));
    }

    public function test_cancel_and_delete_project_invoice_cancel_wip_with_journal(): void
    {
        $wip = fn (PurchaseInvoice $i) => ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $i->id)->where('status', 'active')->count();
        $je = fn (PurchaseInvoice $i) => JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $i->id)->whereRaw("description NOT LIKE 'Đảo:%'")->first();

        // bút toán nháp → hủy hóa đơn: xóa cứng bút toán không vướng FK WIP, WIP hủy theo
        [$draftInv] = $this->projectInvoice();
        $this->assertSame(1, $wip($draftInv));
        $je($draftInv)->update(['status' => 'draft']);
        app(PurchaseInvoiceService::class)->transition($draftInv, PurchaseInvoiceStatus::Cancelled);
        $this->assertSame(0, $wip($draftInv));
        $this->assertNull($je($draftInv));

        // bút toán đã ghi sổ → xóa hóa đơn: bút toán đảo, WIP hủy theo (154 và WIP cùng về 0)
        PurchaseInvoice::query()->update(['code' => 'ES-OLD']);
        PurchaseOrder::query()->update(['code' => 'ES-OLD-PO']);
        Supplier::query()->update(['code' => 'ES-OLD-NCC']);
        Customer::query()->update(['code' => 'ES-OLD-KH']);
        Project::query()->update(['code' => 'ES-OLD-DA']);
        [$postedInv] = $this->projectInvoice();
        app(AccountingService::class)->markPosted($je($postedInv));
        $this->delete(route('purchasing.purchase-invoices.destroy', $postedInv))->assertSessionMissing('error');
        $this->assertSame(0, ProjectWipEntry::where('source_id', $postedInv->id)->where('status', 'active')->count());
    }

    public function test_cancel_or_delete_in_locked_period_keeps_invoice_wip_and_journal_unchanged(): void
    {
        [$invoice] = $this->projectInvoice();
        $je = JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)->sole();
        app(AccountingService::class)->markPosted($je);
        AccountingPeriod::updateOrCreate(['year' => now()->year, 'month' => now()->month], ['status' => 'locked']);
        $state = fn () => [
            PurchaseInvoice::find($invoice->id)?->status->value,
            (int) ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $invoice->id)->where('status', 'active')->sum('amount'),
            $je->fresh()->status,
            JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)->count(),
        ];
        $expected = ['valid', 100000, 'posted', 1];

        $this->post(route('purchasing.purchase-invoices.transition', $invoice), ['status' => 'cancelled'])->assertSessionHas('error');
        $this->assertSame($expected, $state());

        $this->delete(route('purchasing.purchase-invoices.destroy', $invoice))->assertSessionHas('error');
        $this->assertSame($expected, $state());
    }

    public function test_inventory_reconciliation_matches_balance_after_reversal(): void
    {
        $svc = app(AccountingService::class);
        $je = $svc->post('Đảo', now(), [['account' => '1561', 'debit' => 100000, 'credit' => 0], ['account' => '3311', 'debit' => 0, 'credit' => 100000]], 'assessment', 1);
        $svc->reverse($je);

        $balance = app(AccountBalanceService::class)->getAllBalancesAsOf(now()->toDateString());
        $rec = app(IntegrityValueReconciliation::class)->compute(collect(), []);
        $this->assertEquals(0, $balance['1561'] ?? 0);
        $this->assertEquals(0, $rec['totals']['gl156_total']);
    }
}

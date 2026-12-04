<?php

namespace Tests\Feature\Accounting;

use App\Enums\PurchaseInvoiceStatus;
use App\Models\AccountCode;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Project;
use App\Models\ProjectSubcontract;
use App\Models\ProjectWipEntry;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\StockExit;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\AccountBalanceService;
use App\Services\AccountingService;
use App\Services\ProjectSubcontractAcceptanceService;
use App\Services\ProjectWipService;
use App\Services\PurchaseInvoiceService;
use App\Services\Reports\ProfitReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Warehouse\ManualInventoryTestCase;

/**
 * Đánh giá lại 04/12/2026: 10 lỗi nghiệp vụ cũ + 2 điểm hiển thị/cảnh báo của xuất kho khác.
 */
class LedgerIntegrityReassessmentTest extends ManualInventoryTestCase
{
    private function acc(string $code, string $type, string $normal): void
    {
        AccountCode::firstOrCreate(['code' => $code], ['name' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_detail' => true, 'is_active' => true]);
    }

    private function project(): Project
    {
        $c = Customer::create(['code' => 'LI-KH', 'name' => 'KH']);

        return Project::create(['code' => 'LI-DA', 'name' => 'DA', 'customer_id' => $c->id, 'status' => 'in_progress', 'created_by' => auth()->id()]);
    }

    private function payable(int $amount, int $supplierId, int $ref): JournalEntry
    {
        return app(AccountingService::class)->post('Nhập', now(), [
            ['account' => '1561', 'debit' => $amount, 'credit' => 0],
            ['account' => '3311', 'debit' => 0, 'credit' => $amount, 'partner_type' => 'supplier', 'partner_id' => $supplierId],
        ], 'assessment', $ref);
    }

    public function test_reversal_nets_to_zero_and_keeps_partner_per_supplier(): void
    {
        $sup = Supplier::create(['code' => 'LI-NCC', 'name' => 'NCC', 'payable_account_code' => '3311']);
        $rev = app(AccountingService::class)->reverse($this->payable(100_000, $sup->id, 1), 'test');

        $bal = app(AccountBalanceService::class)->getAllBalancesAsOf(now()->toDateString());
        $this->assertEquals(0, $bal['1561'] ?? 0);
        $this->assertEquals(0, $bal['3311'] ?? 0);
        $line = $rev->lines()->where('account_code', '3311')->first();
        $this->assertSame(['supplier', $sup->id], [$line->partner_type, (int) $line->partner_id]);
        // Sổ chi tiết theo NCC: gốc + đảo cùng hiện, số dư 0
        $this->get(route('reports.ap.detail', ['supplier_id' => $sup->id, 'date_from' => now()->startOfYear()->toDateString(), 'date_to' => now()->addDay()->toDateString()]))
            ->assertOk()->assertInertia(fn ($p) => $p->where('closing_bal_331', 0)->where('total_credit_331', 100000)->where('total_debit_331', 100000)->has('rows', 2));
    }

    public function test_backfill_command_copies_partner_to_legacy_reversal(): void
    {
        $sup = Supplier::create(['code' => 'LI-NCC2', 'name' => 'NCC2', 'payable_account_code' => '3311']);
        $rev = app(AccountingService::class)->reverse($this->payable(50_000, $sup->id, 2), 'test');
        JournalEntryLine::where('journal_entry_id', $rev->id)->update(['partner_type' => null, 'partner_id' => null]); // như dữ liệu cũ

        $this->artisan('journal-entries:backfill-reversal-partners')->assertSuccessful();
        $this->assertNull(JournalEntryLine::where('journal_entry_id', $rev->id)->where('account_code', '3311')->value('partner_id'));
        $this->artisan('journal-entries:backfill-reversal-partners', ['--apply' => true])->assertSuccessful();
        $l = JournalEntryLine::where('journal_entry_id', $rev->id)->where('account_code', '3311')->first();
        $this->assertSame(['supplier', $sup->id, 50_000], [$l->partner_type, (int) $l->partner_id, (int) $l->debit]);
    }

    public function test_recognition_uses_active_wip_only_and_never_duplicates(): void
    {
        $this->acc('632', 'expense', 'debit');
        $project = $this->project();
        foreach ([['active', 100_000], ['cancelled', 50_000]] as [$status, $amount]) {
            ProjectWipEntry::create(['project_id' => $project->id, 'source_type' => Project::class, 'source_id' => $project->id, 'cost_type' => 'material',
                'amount' => $amount, 'entry_date' => now(), 'status' => $status, 'created_by' => auth()->id()]);
        }
        $svc = app(ProjectWipService::class);
        $svc->recognizeCost($project);
        $je = JournalEntry::where('reference_type', 'project')->where('reference_id', $project->id)->sole();
        $this->assertEquals(100_000, $je->lines()->sum('debit'));

        $this->expectException(\RuntimeException::class);
        try {
            $svc->recognizeCost($project);
        } finally {
            $this->assertSame(1, JournalEntry::where('reference_type', 'project')->where('reference_id', $project->id)->count());
        }
    }

    public function test_recognition_after_new_wip_only_takes_the_increment(): void
    {
        $this->acc('632', 'expense', 'debit');
        $project = $this->project();
        $wip = fn ($a) => ProjectWipEntry::create(['project_id' => $project->id, 'source_type' => Project::class, 'source_id' => $project->id,
            'cost_type' => 'material', 'amount' => $a, 'entry_date' => now(), 'status' => 'active', 'created_by' => auth()->id()]);
        $wip(100_000);
        $svc = app(ProjectWipService::class);
        $svc->recognizeCost($project);
        $wip(30_000);
        $svc->recognizeCost($project);
        $this->assertSame([100_000, 30_000], JournalEntry::where('reference_type', 'project')->orderBy('id')->get()
            ->map(fn ($j) => (int) $j->lines()->sum('debit'))->all());
    }

    public function test_profit_report_nets_revenue_debit_adjustment(): void
    {
        $this->acc('5111', 'revenue', 'credit');
        $svc = app(AccountingService::class);
        $svc->post('DT', now(), [['account' => '1311', 'debit' => 100_000, 'credit' => 0], ['account' => '5111', 'debit' => 0, 'credit' => 100_000]], 'assessment', 3);
        $svc->post('Giảm DT', now(), [['account' => '5111', 'debit' => 20_000, 'credit' => 0], ['account' => '1311', 'debit' => 0, 'credit' => 20_000]], 'assessment', 4);
        DB::table('journal_entries')->update(['entry_date' => now()->toDateString()]);
        $d = now()->toDateString();
        $this->assertEquals(80_000, app(ProfitReportService::class)->buildSummary(['date_from' => $d, 'date_to' => $d])['revenue']);
    }

    public function test_balance_sheet_keeps_debit_and_credit_per_supplier(): void
    {
        $svc = app(AccountingService::class);
        $this->payable(100_000, 1, 5);
        $svc->post('Ứng B', now(), [['account' => '3311', 'debit' => 40_000, 'credit' => 0, 'partner_type' => 'supplier', 'partner_id' => 2],
            ['account' => '1561', 'debit' => 0, 'credit' => 40_000]], 'assessment', 6);
        $bal = app(AccountBalanceService::class);
        $this->assertEquals(40_000, $bal->getDebitExcessSum(now()->toDateString(), ['3311']));
        $this->assertEquals(100_000, $bal->getCreditExcessSum(now()->toDateString(), ['3311']));
    }

    public function test_editing_valid_purchase_invoice_resyncs_ledger(): void
    {
        $sup = Supplier::create(['code' => 'LI-PI', 'name' => 'NCC', 'payable_account_code' => '3311']);
        $po = PurchaseOrder::create(['code' => 'LI-PO', 'supplier_id' => $sup->id, 'warehouse_id' => $this->wh->id, 'order_date' => now(), 'status' => 'sent', 'total' => 100_000, 'created_by' => auth()->id()]);
        $inv = PurchaseInvoice::create(['code' => 'LI-HD', 'purchase_order_id' => $po->id, 'supplier_id' => $sup->id, 'invoice_type' => 'management_expense',
            'expense_account_code' => '6422', 'invoice_date' => now(), 'subtotal' => 100_000, 'tax_amount' => 0, 'total' => 100_000, 'status' => 'reviewing', 'created_by' => auth()->id()]);
        app(PurchaseInvoiceService::class)->transition($inv, PurchaseInvoiceStatus::Valid);
        $orig = JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $inv->id)->sole();
        app(AccountingService::class)->markPosted($orig);

        $this->put(route('purchasing.purchase-invoices.update', $inv), ['subtotal' => 200_000, 'tax_amount' => 0, 'total' => 200_000,
            'invoice_type' => 'management_expense', 'expense_account_code' => '6422'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame('reversed', $orig->fresh()->status);
        $current = JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $inv->id)
            ->where('status', 'posted')->whereRaw("description NOT LIKE 'Đảo:%'")->sole();
        $this->assertEquals(200_000, $current->lines()->sum('debit'));
        $net = (int) DB::table('journal_entry_lines as l')->join('journal_entries as je', 'je.id', '=', 'l.journal_entry_id')
            ->where('je.reference_type', 'purchase_invoice')->where('je.reference_id', $inv->id)->whereIn('je.status', JournalEntry::LEDGER_STATUSES)
            ->where('l.account_code', 'like', '331%')->selectRaw('SUM(l.credit) - SUM(l.debit) as v')->value('v');
        $this->assertSame(200_000, $net);

        // Sửa ghi chú (không đổi giá trị) → không phát sinh bút toán mới
        $count = JournalEntry::count();
        $this->put(route('purchasing.purchase-invoices.update', $inv), ['subtotal' => 200_000, 'tax_amount' => 0, 'total' => 200_000,
            'invoice_type' => 'management_expense', 'expense_account_code' => '6422', 'notes' => 'ghi chú'])->assertSessionHasNoErrors();
        $this->assertSame($count, JournalEntry::count());
    }

    public function test_unpaid_invoice_cannot_be_marked_paid(): void
    {
        $c = Customer::create(['code' => 'LI-AR', 'name' => 'KH']);
        $inv = Invoice::create(['code' => 'LI-INV', 'customer_id' => $c->id, 'issue_date' => now(), 'subtotal' => 100_000, 'tax_amount' => 0, 'total' => 100_000, 'status' => 'sent', 'created_by' => auth()->id()]);
        $this->post(route('accounting.invoices.mark-paid', $inv))->assertSessionHas('error');
        $this->assertSame('sent', $inv->fresh()->status->value);
    }

    public function test_partial_acceptance_is_not_completed_until_full_value(): void
    {
        $this->acc('3312', 'liability', 'credit');
        $sub = ProjectSubcontract::create(['project_id' => $this->project()->id, 'contractor_name' => 'NT', 'contractor_type' => 'company', 'contract_no' => 'LI-SUB',
            'contract_date' => now(), 'cost_group' => 'subcontractor', 'amount_before_vat' => 100_000, 'vat_amount' => 0, 'total_amount' => 100_000, 'status' => 'draft', 'created_by' => auth()->id()]);
        $svc = app(ProjectSubcontractAcceptanceService::class);
        $first = $svc->post($sub, ['acceptance_date' => now()->toDateString(), 'amount_before_vat' => 60_000, 'vat_amount' => 0]);
        $this->assertSame('partially_accepted', $sub->fresh()->status->value);
        $svc->post($sub->fresh(), ['acceptance_date' => now()->toDateString(), 'amount_before_vat' => 40_000, 'vat_amount' => 0]);
        $this->assertSame('completed', $sub->fresh()->status->value);
        $svc->cancel($first, 'sai');
        $this->assertSame('partially_accepted', $sub->fresh()->status->value);
    }

    public function test_purchase_view_only_user_cannot_transition_invoice(): void
    {
        $sup = Supplier::create(['code' => 'LI-ACL', 'name' => 'NCC']);
        $po = PurchaseOrder::create(['code' => 'LI-ACL-PO', 'supplier_id' => $sup->id, 'warehouse_id' => $this->wh->id, 'order_date' => now(), 'status' => 'sent', 'total' => 100_000, 'created_by' => auth()->id()]);
        $inv = PurchaseInvoice::create(['code' => 'LI-ACL-PI', 'purchase_order_id' => $po->id, 'supplier_id' => $sup->id, 'invoice_date' => now(), 'subtotal' => 100_000, 'tax_amount' => 0, 'total' => 100_000, 'status' => 'pending', 'created_by' => auth()->id()]);
        $user = User::factory()->create(['email' => 'li-view@test.local']);
        Gate::before(fn ($u, $ability) => $u->email === 'li-view@test.local' && $ability === 'purchasing.view' ? true : null);

        $this->actingAs($user)->post(route('purchasing.purchase-invoices.transition', $inv), ['status' => 'received'])->assertForbidden();
        $this->assertSame('pending', $inv->fresh()->status->value);
    }

    public function test_preview_accepts_line_customers_for_header_131(): void
    {
        $this->seedStock();
        $c = Customer::create(['code' => 'LI-LINE', 'name' => 'KH dòng']);
        $payload = $this->exitPayload(['cost_account' => '1311']);
        $payload['items'][0] += ['partner_type' => 'customer', 'partner_id' => $c->id];
        $w = $this->postJson(route('warehouse.stock-exits.preview'), $payload)->assertOk()->json('warnings');
        $this->assertEmpty(array_filter($w, fn ($m) => str_contains($m, 'bắt buộc chọn khách hàng')));

        unset($payload['items'][0]['partner_type'], $payload['items'][0]['partner_id']);
        $w = $this->postJson(route('warehouse.stock-exits.preview'), $payload)->assertOk()->json('warnings');
        $this->assertNotEmpty(array_filter($w, fn ($m) => str_contains($m, 'bắt buộc chọn khách hàng')), 'Thiếu khách hàng vẫn phải cảnh báo');
    }

    public function test_header_customer_shown_as_line_partner(): void
    {
        $this->seedStock();
        $c = Customer::create(['code' => 'LI-HDR', 'name' => 'KH đầu phiếu']);
        $this->post(route('warehouse.stock-exits.store'), $this->exitPayload(['cost_account' => '1311', 'customer_id' => $c->id, 'confirm' => true]))->assertSessionHasNoErrors();
        $x = StockExit::firstOrFail();
        $this->get(route('warehouse.stock-exits.show', $x))->assertInertia(fn ($p) => $p->where('exit.items.0.partner', 'LI-HDR - KH đầu phiếu'));
        $this->get(route('warehouse.stock-exits.pdf', $x))->assertOk();
    }
}

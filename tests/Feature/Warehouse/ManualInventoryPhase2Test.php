<?php

namespace Tests\Feature\Warehouse;

use App\Enums\StockExitStatus;
use App\Models\AccountCode;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectWipEntry;
use App\Models\StockEntry;
use App\Models\StockExit;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\Inventory\LinePartnerRules;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1_UAT_PHASE_2:
 *  B — TK Nợ/Có theo dòng (đã hạch toán = TK chốt, không lấy lại TK kho hiện tại);
 *  C — đối tượng kế toán theo dòng theo cấu hình TK (bắt buộc kiểm tại backend khi xác nhận, không gom khác đối tượng);
 *  D — dự án tùy chọn trên xuất khác: chỉ chiều dự án trên dòng Nợ, không WIP, giữ qua thu hồi/xác nhận lại/hủy.
 */
class ManualInventoryPhase2Test extends ManualInventoryTestCase
{
    private Employee $emp;
    private Customer $cus;
    private Supplier $sup;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['1411', 'asset'], ['1388', 'asset'], ['1521', 'asset']] as [$code, $type]) {
            AccountCode::firstOrCreate(['code' => $code], ['name' => "TK {$code}", 'type' => $type,
                'normal_balance' => 'debit', 'is_detail' => true, 'is_active' => true]);
        }
        LinePartnerRules::applyDefaults();
        $this->emp = Employee::create(['code' => 'NV-P2', 'name' => 'Nhân viên P2', 'status' => 'active', 'base_salary' => 1, 'created_by' => auth()->id()]);
        $this->cus = Customer::create(['code' => 'KH-P2', 'name' => 'Khách P2', 'receivable_account_code' => '1311']);
        $this->sup = Supplier::create(['code' => 'NCC-P2', 'name' => 'NCC P2', 'payable_account_code' => '3311']);
    }

    private function exitPost(array $o)
    {
        return $this->post(route('warehouse.stock-exits.store'), $this->exitPayload($o));
    }

    private function jeLines(StockExit $x)
    {
        return JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $x->id)
            ->whereRaw("description NOT LIKE 'Đảo:%'")->firstOrFail()->lines()->orderBy('id')->get();
    }

    public function test_141_requires_employee_at_confirm_and_journal_keeps_partner(): void
    {
        $this->seedStock();
        // Lưu nháp được (chưa xác nhận), nhưng xác nhận thiếu nhân viên → chặn, rollback cả phiếu
        $this->exitPost(['cost_account' => '1411', 'confirm' => true])->assertSessionHasErrors('confirm');
        $this->assertSame(0, StockExit::count());
        // Sai loại đối tượng theo cấu hình TK → lỗi validate dòng
        $this->exitPost(['cost_account' => '1411', 'items' => [['product_id' => $this->p1->id, 'quantity' => 3,
            'partner_type' => 'customer', 'partner_id' => $this->cus->id]]])->assertSessionHasErrors('items.0.partner_type');

        $this->exitPost(['cost_account' => '1411', 'confirm' => true, 'items' => [['product_id' => $this->p1->id, 'quantity' => 3,
            'partner_type' => 'employee', 'partner_id' => $this->emp->id]]])->assertSessionHasNoErrors();
        $x = StockExit::firstOrFail();
        $debit = $this->jeLines($x)->firstWhere('debit', '>', 0);
        $this->assertSame(['1411', 'employee', $this->emp->id], [$debit->account_code, $debit->partner_type, (int) $debit->partner_id]);
    }

    public function test_1388_any_partner_optional_and_lines_not_merged_across_partners(): void
    {
        $this->seedStock();
        $this->exitPost(['cost_account' => '1388', 'confirm' => true, 'items' => [
            ['product_id' => $this->p1->id, 'quantity' => 2, 'partner_type' => 'customer', 'partner_id' => $this->cus->id],
            ['product_id' => $this->p1->id, 'quantity' => 1, 'partner_type' => 'supplier', 'partner_id' => $this->sup->id],
            ['product_id' => $this->p2->id, 'quantity' => 1], // không bắt buộc
        ]])->assertSessionHasNoErrors();
        $debits = $this->jeLines(StockExit::firstOrFail())->where('debit', '>', 0)->values();
        $this->assertCount(3, $debits);
        $this->assertSame([['customer', $this->cus->id], ['supplier', $this->sup->id], [null, null]],
            $debits->map(fn ($l) => [$l->partner_type, $l->partner_id ? (int) $l->partner_id : null])->all());
    }

    public function test_entry_other_credit_lines_split_by_partner(): void
    {
        $this->post(route('warehouse.stock-entries.manual.store'), $this->entryPayload(['credit_account_code' => '1388', 'confirm' => true, 'items' => [
            ['product_id' => $this->p1->id, 'quantity' => 1, 'unit_price' => 100_000, 'tax_rate' => 0, 'partner_type' => 'employee', 'partner_id' => $this->emp->id],
            ['product_id' => $this->p2->id, 'quantity' => 1, 'unit_price' => 200_000, 'tax_rate' => 0, 'partner_type' => 'customer', 'partner_id' => $this->cus->id],
        ]]))->assertSessionHasNoErrors();
        $e = StockEntry::firstOrFail();
        $credits = JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $e->id)->firstOrFail()
            ->lines()->where('credit', '>', 0)->orderBy('id')->get();
        $this->assertSame([['1388', 100000, 'employee'], ['1388', 200000, 'customer']],
            $credits->map(fn ($l) => [$l->account_code, (int) $l->credit, $l->partner_type])->all());
    }

    public function test_other_exit_with_project_tracks_debit_line_only_no_wip_and_survives_recall_cancel(): void
    {
        $this->seedStock();
        $project = Project::create(['code' => 'DA-P2', 'name' => 'Dự án P2', 'status' => 'in_progress', 'customer_id' => $this->cus->id, 'created_by' => auth()->id()]);
        // Nợ 154 có dự án trên xuất khác → phải dùng "Xuất dùng cho dự án"
        $this->exitPost(['cost_account' => '154', 'project_id' => $project->id])->assertSessionHasErrors('cost_account');

        $this->exitPost(['cost_account' => '6422', 'project_id' => $project->id, 'confirm' => true])->assertSessionHasNoErrors();
        $x = StockExit::firstOrFail();
        $this->assertSame($project->id, $x->project_id);
        $lines = $this->jeLines($x);
        $this->assertSame([['6422', $project->id], ['1561', null]], $lines->map(fn ($l) => [$l->account_code, $l->project_id])->all());
        $this->assertSame(0, ProjectWipEntry::count());
        $this->assertNull(StockMovement::where('source_type', StockExit::class)->value('project_id')); // hàng kho chung
        $this->assertSame([7.0, 700000.0], $this->bal($this->p1));

        $this->post(route('warehouse.stock-exits.recall', $x))->assertSessionHasNoErrors();
        $x->refresh();
        $this->assertSame([StockExitStatus::Draft, $project->id], [$x->status, $x->project_id]);
        $this->assertNull($x->items()->value('posted_credit_account'));
        $this->put(route('warehouse.stock-exits.update', $x), $this->exitPayload(['cost_account' => '6422', 'project_id' => $project->id, 'confirm' => true]))
            ->assertSessionHasNoErrors();
        $this->assertSame($project->id, $this->jeLines($x)->first()->project_id);
        $this->post(route('warehouse.stock-exits.cancel', $x))->assertSessionHasNoErrors();
        $x->refresh();
        $this->assertSame([StockExitStatus::Cancelled, $project->id], [$x->status, $x->project_id]);
        $this->assertSame(0, ProjectWipEntry::count());
    }

    public function test_posted_accounts_snapshot_not_relabelled_when_product_inventory_account_changes(): void
    {
        $this->seedStock();
        $this->exitPost(['confirm' => true])->assertSessionHasNoErrors();
        $x = StockExit::firstOrFail();
        $this->assertSame(['811', '1561'], [$x->items[0]->posted_debit_account, $x->items[0]->posted_credit_account]);

        $this->p1->update(['inventory_account' => '1521']);
        $show = fn () => $this->get(route('warehouse.stock-exits.show', $x))->assertOk()
            ->assertInertia(fn ($p) => $p->where('exit.items.0.credit_account', '1561 - TK 1561')->where('exit.items.0.debit_account', '811 - TK 811'));
        $show();
        // Phiếu cũ chưa có cột chốt TK: đọc từ bút toán gốc, vẫn là 1561
        $x->items()->update(['posted_debit_account' => null, 'posted_credit_account' => null]);
        $show();
        $this->get(route('warehouse.stock-exits.pdf', $x))->assertOk();

        // Phiếu nháp: TK Có theo TK kho hiện tại của sản phẩm
        $res = $this->postJson(route('warehouse.stock-exits.line-accounts'), ['issue_purpose' => 'other', 'cost_account' => '1411',
            'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $this->p1->id]]])->assertOk();
        $this->assertSame(['1411', '1521', 'employee', true], [$res['lines'][0]['debit'], $res['lines'][0]['credit'],
            $res['lines'][0]['partner_type'], $res['lines'][0]['partner_required']]);
    }

    public function test_legacy_merged_journal_shows_unresolved_instead_of_guessing(): void
    {
        $this->seedStock();
        $this->exitPost(['confirm' => true, 'items' => [
            ['product_id' => $this->p1->id, 'quantity' => 1],
            ['product_id' => $this->p2->id, 'quantity' => 1],
        ]])->assertSessionHasNoErrors();
        $x = StockExit::firstOrFail();
        $x->items()->update(['posted_debit_account' => null, 'posted_credit_account' => null]);
        // Bút toán cũ gộp dòng Có: 2 dòng hàng nhưng chỉ 1 dòng Có tổng → không ghép theo thứ tự
        $credits = $this->jeLines($x)->where('credit', '>', 0)->values();
        $credits[0]->update(['credit' => $credits->sum('credit')]);
        $credits[1]->delete();
        $this->get(route('warehouse.stock-exits.show', $x))->assertOk()->assertInertia(fn ($p) => $p
            ->where('exit.items.0.accounts_unresolved', true)->where('exit.items.0.credit_account', null)
            ->where('exit.items.1.accounts_unresolved', true));
        $this->get(route('warehouse.stock-exits.pdf', $x))->assertOk();
    }

    public function test_account_code_partner_config_is_editable(): void
    {
        $this->put(route('accounting.account-codes.update', '6422'), ['name' => 'TK 6422', 'is_detail' => true, 'is_active' => true,
            'partner_type' => 'employee', 'partner_required' => true])->assertSessionHasNoErrors();
        $this->assertSame(['employee', true], [AccountCode::find('6422')->partner_type, AccountCode::find('6422')->partner_required]);
        $this->put(route('accounting.account-codes.update', '6422'), ['name' => 'TK 6422', 'is_detail' => true, 'is_active' => true,
            'partner_type' => null, 'partner_required' => true])->assertSessionHasNoErrors();
        $this->assertSame([null, false], [AccountCode::find('6422')->partner_type, AccountCode::find('6422')->partner_required]);
        $this->put(route('accounting.account-codes.update', '6422'), ['name' => 'TK 6422', 'partner_type' => 'bogus'])
            ->assertSessionHasErrors('partner_type');
    }
}

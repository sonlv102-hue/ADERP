<?php

namespace App\Services\Inventory;

use App\Enums\ItemUsageType;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\StockEntry;
use App\Models\StockEntryItem;
use App\Models\StockExit;
use App\Models\Supplier;
use App\Services\AccountingSettings;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Dựng dòng bút toán cho phiếu nhập / xuất kho. Dùng CHUNG cho ghi sổ (StockService) và xem trước (preview)
 * để số liệu xem trước luôn khớp bút toán thật. Không ghi DB.
 * Phiếu chưa lưu (preview) phải setRelation('items') + từng item setRelation('product').
 */
class InventoryJournalLines
{
    /** @return array{lines: array, total: int} total = tổng bên Có (0 = không phát sinh bút toán) */
    public function entry(StockEntry $entry): array
    {
        $lines = [];
        $credits = []; // "TK|đối tượng" => số tiền (nhập khác: TK theo dòng hoặc TK chung)
        $n = 0;
        $manualOther = $entry->isManual() && ! $entry->isManualPurchase() && ! $entry->isManualProjectReturn();

        foreach ($entry->items as $item) {
            $unitExclTax = (float) ($item->unit_price ?? $item->product?->cost_price ?? 0);
            $taxRate     = (float) ($item->tax_rate ?? 10);
            $lineExclTax = $unitExclTax * $item->quantity;
            $lineTax     = $item->tax_amount !== null ? (float) $item->tax_amount : $lineExclTax * $taxRate / 100;
            $exclRounded = (int) round($lineExclTax);
            $taxRounded  = (int) round($lineTax);

            if ($exclRounded > 0) {
                $lines[] = ['account' => $this->entryInventoryAccount($item), 'debit' => $exclRounded, 'credit' => 0,
                            'description' => "Nhập kho {$item->product?->name}"];
            }
            if ($taxRounded > 0) {
                $lines[] = ['account' => AccountingSettings::get('vat_input_account', '1331'), 'debit' => $taxRounded, 'credit' => 0,
                            'description' => "Thuế GTGT đầu vào {$item->product?->name}"];
            }
            $acc = $manualOther ? ($item->counter_account_code ?: $entry->credit_account_code) : '';
            // Nhập khác: gom theo TK Có + đối tượng — không gom chung dòng khác đối tượng
            $partner = $manualOther && $acc
                ? LinePartnerRules::resolve($acc, $item->partner_type, $item->partner_id, null, 'Dòng ' . (++$n))
                : [];
            $key = $acc . '|' . ($partner['partner_type'] ?? '') . '|' . ($partner['partner_id'] ?? '');
            $credits[$key] ??= ['account' => $acc, 'amount' => 0, 'partner' => $partner];
            $credits[$key]['amount'] += max(0, $exclRounded) + max(0, $taxRounded);
        }

        // Bên Có = tổng các dòng Nợ đã làm tròn → bút toán luôn cân
        $total = array_sum(array_column($lines, 'debit'));
        if ($total <= 0) {
            return ['lines' => [], 'total' => 0];
        }

        if ($entry->isManualProjectReturn()) {
            $projectCode = \App\Models\Project::whereKey($entry->project_id)->value('code');
            $lines[] = ['account' => $entry->credit_account_code, 'debit' => 0, 'credit' => $total,
                        'description' => "Nhập lại vật tư từ dự án {$projectCode} - phiếu {$entry->code}", 'project_id' => $entry->project_id];
        } elseif ($manualOther) {
            // Nhập khác (Có 711/3381/411/154...) — không qua công nợ NCC; gom theo TK Có
            foreach ($credits as $c) {
                if ($c['amount'] > 0) {
                    $lines[] = ['account' => $c['account'], 'debit' => 0, 'credit' => $c['amount'],
                                'description' => "Nhập kho khác - phiếu {$entry->code}"] + $c['partner'];
                }
            }
        } else {
            $supplierId = $entry->purchase_order_id
                ? DB::table('purchase_orders')->where('id', $entry->purchase_order_id)->value('supplier_id')
                : $entry->supplier_id;
            $supplier = $supplierId ? Supplier::find($supplierId) : null;
            if (! $supplier) {
                throw new RuntimeException("Phiếu nhập kho {$entry->code} không xác định được nhà cung cấp. Không thể tạo bút toán.");
            }
            $lines[] = ['account' => $entry->isManualPurchase() ? $entry->credit_account_code : $supplier->getPayableAccount(),
                        'debit' => 0, 'credit' => $total, 'description' => "Phải trả NCC - phiếu {$entry->code}",
                        'partner_type' => 'supplier', 'partner_id' => $supplierId];
        }

        return ['lines' => $lines, 'total' => $total];
    }

    /**
     * @param callable(\App\Models\StockExitItem): float $costOf giá vốn của dòng (ghi sổ: total_cost đã tính; preview: ước tính)
     * accounts: TK Nợ/Có của từng dòng hàng (theo key của $exit->items) — lưu lại khi ghi sổ để hiển thị đúng TK đã hạch toán.
     * @return array{lines: array, total: int, project: bool, accounts: array<int|string, array{0: string, 1: string}>}
     */
    public function exit(StockExit $exit, callable $costOf): array
    {
        if ($exit->issue_purpose === 'project_transfer') {
            return ['lines' => [], 'total' => 0, 'project' => false, 'accounts' => []]; // điều chuyển kho dự án không tạo bút toán
        }

        $isProject = $this->isProjectScopedExit($exit);
        $projectId = $isProject ? $exit->project_id : null;
        // Xuất khác / dùng nội bộ có chọn dự án: chỉ ghi chiều dự án trên dòng Nợ chi phí — không đổi TK, không WIP
        $debitProjectId = $isProject || $exit->usesManualAccount() ? $exit->project_id : null;
        $header    = $this->exitDebitAccount($exit);
        $lines     = [];
        $accounts  = [];
        $total     = 0;
        $n         = 0;

        foreach ($exit->items as $k => $item) {
            $n++;
            $debit  = ($exit->usesManualAccount() ? $item->counter_account_code : null) ?: $header;
            $credit = $this->exitInventoryAccount($item->product_id, $exit);
            $accounts[$k] = [$debit, $credit];
            $cogs = (int) round($costOf($item));
            if ($cogs <= 0) {
                continue;
            }
            $total += $cogs;
            $lines[] = ['account' => $debit, 'debit' => $cogs, 'credit' => 0,
                        'description' => $isProject ? "CP vật tư dự án {$item->product?->name}" : "Giá vốn {$item->product?->name}",
                        'project_id' => $debitProjectId]
                + ($exit->usesManualAccount()
                    ? LinePartnerRules::resolve($debit, $item->partner_type, $item->partner_id, $exit->customer_id, "Dòng {$n}")
                    : []);
            $lines[] = ['account' => $credit, 'debit' => 0, 'credit' => $cogs,
                        'description' => "Xuất kho {$item->product?->name}", 'project_id' => $projectId];
        }

        return ['lines' => $lines, 'total' => $total, 'project' => $isProject, 'accounts' => $accounts];
    }

    public function exitDescription(StockExit $exit, bool $isProject): string
    {
        return match ($exit->issue_purpose) {
            'project_cost'    => "Xuất vật tư dự án {$exit->code}",
            'selling_expense' => "Chi phí bán hàng {$exit->code}",
            'admin_expense'   => "Chi phí QLDN {$exit->code}",
            'internal_use'    => "Xuất dùng nội bộ {$exit->code}",
            'other'           => "Xuất kho khác {$exit->code}",
            default           => $isProject ? "Xuất vật tư dự án {$exit->code}" : "Giá vốn hàng bán {$exit->code}",
        };
    }

    public function isProjectScopedExit(StockExit $exit): bool
    {
        // project_transfer chỉ tạo stock movements, không tạo N154/WIP — không tính là "project scoped" cho JE
        return $exit->issue_purpose === 'project_cost'
            || ($exit->item_usage_type === ItemUsageType::Project && $exit->issue_purpose !== 'project_transfer');
    }

    public function exitDebitAccount(StockExit $exit): string
    {
        if ($exit->cost_account) {
            return $exit->cost_account;
        }
        $purpose = $exit->issue_purpose;
        if (! $purpose) { // dữ liệu cũ chưa có issue_purpose → theo item_usage_type
            return $exit->item_usage_type === ItemUsageType::Project
                ? AccountingSettings::get('project_wip_account', '154')
                : AccountingSettings::get('default_cogs_account', '632');
        }

        return match ($purpose) {
            'project_cost'    => AccountingSettings::get('project_wip_account', '154'),
            'sale_delivery'   => AccountingSettings::get('default_cogs_account', '632'),
            'selling_expense' => AccountingSettings::get('selling_expense_account', '6421'),
            'admin_expense'   => AccountingSettings::get('admin_expense_account', '6422'),
            'internal_use', 'other' => throw new RuntimeException("Phiếu xuất {$exit->code}: mục đích này bắt buộc chọn TK Nợ."),
            default           => throw new RuntimeException("issue_purpose '{$purpose}' không hợp lệ."),
        };
    }

    public function exitInventoryAccount(int $productId, StockExit $exit): string
    {
        return Product::whereKey($productId)->value('inventory_account')
            ?? $exit->inventory_account
            ?? AccountingSettings::get('default_inventory_account', '1561');
    }

    public function entryInventoryAccount(StockEntryItem $item): string
    {
        if ($item->purchase_order_item_id) { // ưu tiên line_type của dòng PO
            $mapped = match (PurchaseOrderItem::whereKey($item->purchase_order_item_id)->value('line_type')) {
                'material'    => '1521',
                'tool'        => '1531',
                'fixed_asset' => AccountingSettings::get('fixed_asset_account', '2111'),
                default       => null,
            };
            if ($mapped !== null) {
                return $mapped;
            }
        }
        $product = $item->product ?? Product::find($item->product_id);

        return $product?->inventory_account ?? AccountingSettings::get('default_inventory_account', '1561');
    }
}

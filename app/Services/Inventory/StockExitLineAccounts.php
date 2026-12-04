<?php

namespace App\Services\Inventory;

use App\Enums\StockExitStatus;
use App\Models\AccountCode;
use App\Models\JournalEntry;
use App\Models\StockExit;

/**
 * TK Nợ / TK Có hiển thị theo từng dòng phiếu xuất (form, màn chi tiết, PDF). Chỉ đọc.
 *  - Dòng đã hạch toán: TK đã chốt khi ghi sổ (posted_debit_account / posted_credit_account).
 *  - Phiếu đã xác nhận trước khi có cột trên: đọc từ bút toán gốc của phiếu (KHÔNG lấy TK kho hiện tại của sản phẩm).
 *  - Phiếu nháp: theo cấu hình hiện tại (cùng logic dựng bút toán) — TK Có = TK kho thực tế của sản phẩm.
 * Kèm cấu hình đối tượng của TK Nợ (cho ô chọn đối tượng trên form).
 */
class StockExitLineAccounts
{
    public function __construct(private InventoryJournalLines $builder) {}

    /** @return list<array{unresolved: bool, debit: ?string, debit_name: ?string, credit: ?string, credit_name: ?string, partner_type: ?string, partner_required: bool, partner: ?string}> */
    public function forExit(StockExit $exit): array
    {
        $items = $exit->items->values();
        $draft = $exit->status === null || $exit->status === StockExitStatus::Draft;
        $legacy = null;
        $header = null;
        if ($draft && $exit->issue_purpose !== 'project_transfer') {
            try {
                $header = $this->builder->exitDebitAccount($exit);
            } catch (\RuntimeException) {
                $header = null; // Xuất khác chưa chọn TK Nợ chung
            }
        }

        $pairs = $items->map(function ($item, $k) use ($exit, $draft, $header, &$legacy, $items) {
            if ($item->posted_debit_account || $item->posted_credit_account) {
                return [$item->posted_debit_account, $item->posted_credit_account];
            }
            if (! $draft) {
                $legacy ??= $this->fromJournal($exit, $items);

                return $legacy[$k] ?? [null, null];
            }
            if ($exit->issue_purpose === 'project_transfer') {
                return [null, null]; // không tạo bút toán
            }

            return [($exit->usesManualAccount() ? $item->counter_account_code : null) ?: $header,
                    $item->product_id ? $this->builder->exitInventoryAccount((int) $item->product_id, $exit) : null];
        })->all();

        $codes = array_values(array_unique(array_filter(array_merge([], ...$pairs))));
        $meta = AccountCode::whereIn('code', $codes)->get(['code', 'name', 'partner_type', 'partner_required'])->keyBy('code');

        // Phiếu đã hạch toán mà không xác định được TK theo dòng → báo "chưa đủ căn cứ", KHÔNG suy từ danh mục hiện tại
        // (dòng giá vốn 0 không có dòng bút toán; phiếu đã hủy không còn bút toán → không coi là thiếu căn cứ)
        $canResolve = ! $draft && $exit->status !== StockExitStatus::Cancelled && $exit->issue_purpose !== 'project_transfer';

        return array_map(fn ($p, $k) => [
            'unresolved'       => $canResolve && ! $p[0] && ! $p[1] && (int) round((float) $items[$k]->total_cost) > 0,
            'debit'            => $p[0],
            'debit_name'       => $p[0] ? trim($p[0] . ' - ' . ($meta[$p[0]]->name ?? '')) : null,
            'credit'           => $p[1],
            'credit_name'      => $p[1] ? trim($p[1] . ' - ' . ($meta[$p[1]]->name ?? '')) : null,
            'partner_type'     => $p[0] ? ($meta[$p[0]]->partner_type ?? null) : null,
            'partner_required' => $p[0] ? (bool) ($meta[$p[0]]->partner_required ?? false) : false,
            'partner'          => $this->partnerLabel($exit, $items[$k], $p[0] ? ($meta[$p[0]]->partner_type ?? null) : null),
        ], $pairs, array_keys($pairs));
    }

    /**
     * Đối tượng hiển thị của dòng = đúng đối tượng ghi vào bút toán: chọn trên dòng, nếu không thì kế thừa khách hàng
     * ở đầu phiếu khi TK Nợ theo dõi khách hàng (cùng quy tắc LinePartnerRules::resolve lúc dựng bút toán).
     */
    private function partnerLabel(StockExit $exit, $item, ?string $debitPartnerType): ?string
    {
        if ($item->partner_type && $item->partner_id) {
            return LinePartnerRules::label($item->partner_type, $item->partner_id);
        }

        return $debitPartnerType === 'customer' && $exit->customer_id ? LinePartnerRules::label('customer', $exit->customer_id) : null;
    }

    /**
     * Phiếu cũ (chưa có cột chốt TK): đọc từ bút toán gốc. Bút toán xuất kho dựng 1 cặp (Nợ, Có) cùng số tiền cho mỗi dòng
     * có giá vốn > 0, nhưng thứ tự dòng bút toán có thể khác thứ tự dòng hàng → ghép theo SỐ TIỀN.
     * Chỉ gán khi: số cặp = số dòng có giá vốn, mỗi cặp Nợ = Có, và mọi cặp cùng số tiền có cùng TK Nợ/Có
     * (nếu cùng số tiền mà khác TK → không đủ căn cứ cho các dòng đó). Bút toán gộp / sửa tay → để trống, không đoán.
     */
    private function fromJournal(StockExit $exit, $items): array
    {
        $je = JournalEntry::where('reference_type', 'stock_exit')->where('reference_id', $exit->id)
            ->whereRaw("description NOT LIKE 'Đảo:%'")->orderBy('id')->first();
        if (! $je) {
            return [];
        }
        $lines = $je->lines()->orderBy('id')->get(['account_code', 'debit', 'credit']);
        $debits = $lines->filter(fn ($l) => (float) $l->debit > 0)->values();
        $credits = $lines->filter(fn ($l) => (float) $l->credit > 0)->values();
        $costed = $items->filter(fn ($i) => (int) round((float) $i->total_cost) > 0);
        if ($costed->count() !== $debits->count() || $costed->count() !== $credits->count()) {
            return [];
        }
        $byAmount = [];
        foreach ($debits as $n => $d) {
            $amt = (int) round((float) $d->debit);
            if ((int) round((float) $credits[$n]->credit) !== $amt) {
                return []; // không phải cấu trúc từng cặp Nợ/Có
            }
            $byAmount[$amt][] = [$d->account_code, $credits[$n]->account_code];
        }
        $amountsOfItems = $costed->map(fn ($i) => (int) round((float) $i->total_cost))->sort()->values()->all();
        $amountsOfPairs = collect($byAmount)->flatMap(fn ($ps, $a) => array_fill(0, count($ps), (int) $a))->sort()->values()->all();
        if ($amountsOfItems !== $amountsOfPairs) {
            return [];
        }

        $out = [];
        foreach ($costed as $k => $item) {
            $pairs = $byAmount[(int) round((float) $item->total_cost)];
            $uniq = array_unique(array_map(fn ($p) => $p[0] . '|' . $p[1], $pairs));
            if (count($uniq) === 1) {
                $out[$k] = $pairs[0];
            }
        }

        return $out;
    }
}

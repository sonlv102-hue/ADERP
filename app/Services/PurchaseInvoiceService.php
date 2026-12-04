<?php

namespace App\Services;

use App\Enums\CashVoucherBusinessType;
use App\Enums\CashVoucherStatus;
use App\Enums\CashVoucherType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseInvoiceType;
use App\Enums\StockEntryStatus;
use App\Models\CashVoucher;
use App\Models\Fund;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoicePayment;
use App\Models\PurchaseOrderItem;
use App\Models\StockEntry;
use App\Services\AccountingSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PurchaseInvoiceService
{
    public function __construct(
        private AccountingService $accounting,
        private CashVoucherService $cashVoucherService,
        private ProjectWipService $wipService,
    ) {}

    private const TRANSITIONS = [
        'pending'        => ['received', 'cancelled'],
        'received'       => ['reviewing', 'cancelled'],
        'reviewing'      => ['valid', 'need_supplement', 'cancelled'],
        'valid'          => ['cancelled'],
        'need_supplement'=> ['reviewing', 'cancelled'],
        'partial_paid'   => ['cancelled'],
        'paid'           => [],
        'cancelled'      => [],
    ];

    public function transition(PurchaseInvoice $invoice, PurchaseInvoiceStatus $newStatus): void
    {
        $allowed = self::TRANSITIONS[$invoice->status->value] ?? [];
        if (!in_array($newStatus->value, $allowed)) {
            throw new \RuntimeException("Không thể chuyển sang trạng thái \"{$newStatus->label()}\".");
        }

        $oldStatus = $invoice->status;
        try {
            // Đổi trạng thái + hủy chi phí dở dang + đảo bút toán phải cùng thành công hoặc cùng hoàn tác
            // (vd. kỳ đã khóa → giữ nguyên hóa đơn, chi phí dở dang và sổ cái).
            DB::transaction(function () use ($invoice, $newStatus) {
                $invoice->update(['status' => $newStatus]);

                // Khi hóa đơn được duyệt hợp lệ: kiểm tra có cần post JE không (mua dịch vụ)
                if ($newStatus === PurchaseInvoiceStatus::Valid) {
                    $this->postInvoiceEntryIfNeeded($invoice);
                }

                // Khi hủy hóa đơn: đảo JE nếu đã post (trường hợp dịch vụ)
                if ($newStatus === PurchaseInvoiceStatus::Cancelled) {
                    $this->reverseJournalAndWip($invoice, "Hủy hóa đơn {$invoice->code}");
                }
            });
        } catch (\Throwable $e) {
            $invoice->status = $oldStatus; // model trong bộ nhớ khớp lại DB sau rollback
            $invoice->syncOriginalAttribute('status');
            throw $e;
        }
    }

    public function addPayment(PurchaseInvoice $invoice, array $data): PurchaseInvoicePayment
    {
        if (!in_array($invoice->status, [
            PurchaseInvoiceStatus::Valid,
            PurchaseInvoiceStatus::PartialPaid,
        ])) {
            throw new \RuntimeException('Chỉ có thể ghi nhận thanh toán khi hóa đơn ở trạng thái Hợp lệ hoặc TT một phần.');
        }

        $payment = DB::transaction(function () use ($invoice, $data) {
            $payment = $invoice->payments()->create([
                ...$data,
                'created_by' => auth()->id(),
            ]);

            $this->recalculatePaid($invoice);

            // Tạo Phiếu CHI (PC-) + hạch toán Dr 331 / Cr quỹ
            $voucher = $this->createAndConfirmPaymentVoucher($payment, $invoice);
            $payment->update(['cash_voucher_id' => $voucher->id]);

            return $payment;
        });

        return $payment;
    }

    private function createAndConfirmPaymentVoucher(PurchaseInvoicePayment $payment, PurchaseInvoice $invoice): CashVoucher
    {
        $invoice->loadMissing('supplier');
        $voucher = CashVoucher::create([
            'code'           => CashVoucher::generateCode(CashVoucherType::Payment),
            'type'           => CashVoucherType::Payment,
            'status'         => CashVoucherStatus::Draft,
            'fund_id'        => $payment->fund_id,
            'supplier_id'    => $invoice->supplier_id,
            'partner_type'   => 'supplier',
            'amount'         => $payment->amount,
            'voucher_date'   => $payment->payment_date,
            'description'    => "Trả tiền NCC {$invoice->code}",
            'business_type'  => CashVoucherBusinessType::PaySupplier->value,
            'reference_type' => 'purchase_invoice',
            'reference_id'   => $invoice->id,
            'created_by'     => auth()->id(),
        ]);
        $this->cashVoucherService->confirm($voucher);
        return $voucher;
    }

    public function removePayment(PurchaseInvoice $invoice, PurchaseInvoicePayment $payment): void
    {
        if ($payment->isVoided()) {
            throw new \RuntimeException('Khoản thanh toán này đã bị thu hồi trước đó.');
        }

        DB::transaction(function () use ($invoice, $payment) {
            if ($payment->cash_voucher_id) {
                $voucher = CashVoucher::find($payment->cash_voucher_id);
                if ($voucher) {
                    $this->cashVoucherService->cancel($voucher);
                }
            } else {
                // Fallback: thanh toán cũ chưa có Phiếu CHI
                $this->accounting->reverseOrDelete('purchase_invoice_payment', $payment->id, "Thu hồi thanh toán {$invoice->code}");
            }
            $payment->update([
                'status'      => 'voided',
                'void_reason' => 'Xóa từng khoản',
                'voided_by'   => auth()->id(),
                'voided_at'   => now(),
            ]);
            $this->recalculatePaid($invoice);
        });
    }

    /**
     * Thu hồi toàn bộ thanh toán của một hóa đơn.
     * - Đảo JE từng khoản (hoặc xóa nếu còn draft)
     * - Đánh dấu voided (không xóa record)
     * - Reset trạng thái hóa đơn về valid
     */
    public function recallPayments(PurchaseInvoice $invoice, string $reason): int
    {
        $allowedStatuses = [
            PurchaseInvoiceStatus::Paid,
            PurchaseInvoiceStatus::PartialPaid,
        ];

        if (!in_array($invoice->status, $allowedStatuses)) {
            throw new \RuntimeException('Chỉ thu hồi thanh toán được hóa đơn đã thanh toán hoặc thanh toán một phần.');
        }

        $activePayments = $invoice->payments()->active()->get();
        if ($activePayments->isEmpty()) {
            throw new \RuntimeException('Hóa đơn này không có khoản thanh toán nào để thu hồi.');
        }

        DB::transaction(function () use ($invoice, $activePayments, $reason) {
            $userId = auth()->id();

            foreach ($activePayments as $payment) {
                if ($payment->cash_voucher_id) {
                    $voucher = CashVoucher::find($payment->cash_voucher_id);
                    if ($voucher) {
                        $this->cashVoucherService->cancel($voucher);
                    }
                } else {
                    $this->accounting->reverseOrDelete(
                        'purchase_invoice_payment',
                        $payment->id,
                        "Thu hồi thanh toán {$invoice->code}: {$reason}"
                    );
                }
                $payment->update([
                    'status'      => 'voided',
                    'void_reason' => $reason,
                    'voided_by'   => $userId,
                    'voided_at'   => now(),
                ]);
            }

            // Tính lại paid_amount và status dựa trên advance_allocated_amount còn active,
            // tránh hardcode paid_amount=0 khi hóa đơn vẫn có khoản đối trừ trả trước.
            $this->recalculatePaid($invoice->fresh());

            Log::info("PurchaseInvoice #{$invoice->id} ({$invoice->code}): recall {$activePayments->count()} payments by user {$userId}. Reason: {$reason}");
        });

        return $activePayments->count();
    }

    /** Đang đồng bộ lại sau sửa hóa đơn → WIP vừa hủy theo bút toán cũ được tạo lại cho dòng hiện tại. */
    private bool $resyncingAfterEdit = false;

    /**
     * Sau khi sửa số tiền/TK/dự án của hóa đơn ĐÃ hợp lệ: bút toán phải theo hóa đơn mới.
     * Bút toán cũ: nháp → xóa/hủy; đã ghi sổ → đảo (cần quyền ghi sổ). WIP 154 cũ của hóa đơn → hủy, dựng lại theo dòng mới.
     * Bút toán mới giữ trạng thái như bút toán cũ (cũ đã ghi sổ → ghi sổ luôn). Gọi TRONG transaction của controller.
     */
    public function resyncJournalAfterEdit(PurchaseInvoice $invoice, ?PurchaseInvoice $before = null): void
    {
        if (! in_array($invoice->status, [PurchaseInvoiceStatus::Valid, PurchaseInvoiceStatus::PartialPaid, PurchaseInvoiceStatus::Paid], true)) {
            return; // chưa hợp lệ → chưa có bút toán hóa đơn
        }
        // Hàng hóa nhận diện theo isGoodsPurchase() (cả hóa đơn cũ chưa có loại: theo PO/phiếu nhập kho) — trước VÀ sau khi sửa,
        // để không vượt chặn bằng cách đổi sang loại dịch vụ
        $backed = fn (PurchaseInvoice $i) => $this->isGoodsPurchase($i) || ($i->invoice_type?->isFixedAssetBacked() ?? false);
        $oldType = $before ? $before->invoice_type : $invoice->invoice_type;
        if ($backed($before ?? $invoice) || $backed($invoice)) {
            // Hàng hóa/TSCĐ: công nợ NCC ghi theo phiếu nhập kho / ghi tăng TSCĐ, không theo hóa đơn → không tự đồng bộ được
            $money = fn (PurchaseInvoice $i) => [(int) round((float) $i->subtotal), (int) round((float) $i->tax_amount), (int) round((float) $i->total)];
            if ($oldType !== $invoice->invoice_type || ($before && $money($before) !== $money($invoice))) {
                throw new \RuntimeException('Hóa đơn hàng hóa/TSCĐ đã hợp lệ: công nợ NCC ghi theo phiếu nhập kho/ghi tăng TSCĐ — không sửa được số tiền hoặc loại hóa đơn. Điều chỉnh qua phiếu nhập kho, trả hàng hoặc TSCĐ.');
            }
            return; // không có bút toán hóa đơn để đồng bộ
        }
        if ($invoice->amountPaid() + (float) $invoice->advance_allocated_amount > (float) $invoice->total + 0.5) {
            throw new \RuntimeException('Tổng tiền mới nhỏ hơn số đã thanh toán/cấn trừ ứng trước — thu hồi thanh toán hoặc bỏ cấn trừ trước khi giảm giá trị hóa đơn.');
        }

        $old = \App\Models\JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)
            ->whereIn('status', ['posted', 'draft'])->whereRaw("description NOT LIKE 'Đảo:%'")->lockForUpdate()->first();
        $wasPosted = $old?->status === 'posted';
        if ($wasPosted && ! \App\Services\Inventory\VoucherJournalPostingService::canPost(auth()->user())) {
            throw new \RuntimeException('Hóa đơn đã có bút toán ghi sổ — cần quyền ghi sổ kế toán để sửa giá trị/TK.');
        }

        $this->reverseJournalAndWip($invoice, "Sửa hóa đơn {$invoice->code}");

        $invoice->unsetRelation('items');
        $this->resyncingAfterEdit = true;
        try {
            $this->postInvoiceEntryIfNeeded($invoice);
        } finally {
            $this->resyncingAfterEdit = false;
        }

        $new = \App\Models\JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)
            ->whereIn('status', ['posted', 'draft'])->whereRaw("description NOT LIKE 'Đảo:%'")->latest('id')->first();
        if ($old && ! $new && ((float) $invoice->subtotal > 0 || (float) $invoice->tax_amount > 0)
            && ! ($invoice->invoice_type?->isInventoryBacked() || $invoice->invoice_type?->isFixedAssetBacked())) {
            // tryPost nuốt lỗi (kỳ khóa, TK không hợp lệ...) → không để hóa đơn mất bút toán
            throw new \RuntimeException('Không tạo được bút toán mới cho hóa đơn (kiểm tra kỳ kế toán / TK). Chưa lưu thay đổi.');
        }
        if ($wasPosted && $new?->status === 'draft') {
            $this->accounting->markPosted($new);
        }

        // Trạng thái thanh toán theo tổng tiền mới (tiền đã trả + ứng trước đã cấn trừ)
        $this->recalculatePaid($invoice);
    }

    /**
     * Đảo JE liên quan (nếu có) trước khi xóa hóa đơn — dùng trong controller destroy().
     * An toàn gọi khi không có JE (reverseOrDelete là no-op).
     */
    public function cleanupJeForDelete(PurchaseInvoice $invoice): void
    {
        $this->reverseJournalAndWip($invoice, "Xóa hóa đơn {$invoice->code}");
    }

    /**
     * Hủy WIP hiệu lực của hóa đơn rồi đảo/xóa bút toán hóa đơn (sửa/hủy/xóa) — 154 và WIP luôn đi cùng nhau.
     * WIP hủy TRƯỚC: bút toán nháp bị xóa cứng → bỏ FK journal_entry_id của WIP trỏ vào nó.
     */
    private function reverseJournalAndWip(PurchaseInvoice $invoice, string $reason): void
    {
        \App\Models\ProjectWipEntry::where('source_type', PurchaseInvoice::class)->where('source_id', $invoice->id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'cancelled_by' => auth()->id(), 'cancelled_at' => now()]);
        $draftIds = \App\Models\JournalEntry::where('reference_type', 'purchase_invoice')->where('reference_id', $invoice->id)
            ->where('status', 'draft')->pluck('id');
        if ($draftIds->isNotEmpty()) {
            \App\Models\ProjectWipEntry::whereIn('journal_entry_id', $draftIds)->update(['journal_entry_id' => null]);
        }
        $this->accounting->reverseOrDelete('purchase_invoice', $invoice->id, $reason);
    }

    // ─── Private helpers ────────────────────────────────────────────────────

    /**
     * Post JE khi hóa đơn được duyệt hợp lệ.
     *
     * Ưu tiên 1: Nếu có purchase_invoice_items → per-line JE (mỗi dòng = một debit với project_id riêng)
     * Ưu tiên 2: invoice_type rõ ràng → routing theo loại (header-level, không có items)
     * Ưu tiên 3: invoice_type = null (hóa đơn cũ) → legacy fallback
     *
     * Hàng hóa/NVL/CCDC: JE post bởi StockService khi NK xác nhận — không post ở đây.
     * TSCĐ: JE post bởi FixedAssetService khi ghi nhận TSCĐ — không post ở đây.
     * Dịch vụ/chi phí/dự án: Post Dr [debit] + Dr 1331 / Cr 3311 tại đây.
     */
    private function postInvoiceEntryIfNeeded(PurchaseInvoice $invoice): void
    {
        // Ưu tiên 1: Có invoice_items → per-line JE với project_id riêng mỗi dòng
        $invoice->loadMissing(['items', 'supplier']);
        if ($invoice->items->isNotEmpty()) {
            $this->postFromItems($invoice);
            return;
        }

        $type = $invoice->invoice_type;

        if ($type !== null) {
            // Explicit invoice_type: inventory và fixed_asset không tạo JE ở đây
            if ($type->isInventoryBacked() || $type->isFixedAssetBacked()) {
                return;
            }

            $subtotal = (float) $invoice->subtotal;
            $tax      = (float) $invoice->tax_amount;

            if ($subtotal <= 0 && $tax <= 0) return;

            // TK Có: dùng defaultCreditAccount() theo loại (3311 hàng hóa / 3312 dịch vụ)
            $payableAccount = $type->defaultCreditAccount();

            $debitAccount = $invoice->expense_account_code ?? $type->defaultDebitAccount();
            $vatAccount   = $type->vatInputAccount();

            $lines = [];

            if ($subtotal > 0) {
                $projectId = $invoice->project_id;
                $lines[] = [
                    'account'     => $debitAccount,
                    'debit'       => (int) round($subtotal),
                    'credit'      => 0,
                    'description' => "{$type->label()} - {$invoice->code}",
                    'project_id'  => $projectId,
                ];
            }

            if ($tax > 0) {
                $lines[] = [
                    'account'     => $vatAccount,
                    'debit'       => (int) round($tax),
                    'credit'      => 0,
                    'description' => "Thuế GTGT đầu vào ({$vatAccount}) - {$invoice->code}",
                ];
            }

            $totalCredit = array_sum(array_column($lines, 'debit'));
            if ($totalCredit <= 0) return;

            $lines[] = [
                'account'      => $payableAccount,
                'debit'        => 0,
                'credit'       => $totalCredit,
                'description'  => "Phải trả NCC - {$invoice->code}",
                'partner_type' => 'supplier',
                'partner_id'   => $invoice->supplier_id,
            ];

            $je = $this->accounting->tryPost(
                "{$type->label()} {$invoice->code}",
                Carbon::parse($invoice->invoice_date ?? now()),
                $lines,
                'purchase_invoice',
                $invoice->id,
                'ap'
            );

            // Nhập tổng tiền Nợ 154 có dự án → WIP như nhánh theo dòng (154 không có WIP = lệch chi phí dự án)
            if ($je && $subtotal > 0 && str_starts_with((string) $debitAccount, '154') && $invoice->project_id) {
                $this->wipService->createFromPurchaseInvoiceHeader($invoice, (int) round($subtotal), (int) round($tax), $je->id, $this->resyncingAfterEdit);
            }

            return;
        }

        // Legacy fallback (invoice_type = null): dùng getServicePortion()
        $serviceInfo = $this->getServicePortion($invoice);

        if ($serviceInfo['subtotal'] <= 0 && $serviceInfo['tax'] <= 0) {
            return;
        }

        $invoice->loadMissing('supplier');
        $payableAccount = $invoice->supplier->getPayableAccount();

        $expenseAccount = $invoice->expense_account_code
            ?? AccountingSettings::get('admin_expense_account', '6422');

        $lines = [];

        if ($serviceInfo['subtotal'] > 0) {
            $lines[] = [
                'account'     => $expenseAccount,
                'debit'       => (int) round($serviceInfo['subtotal']),
                'credit'      => 0,
                'description' => "Chi phí dịch vụ ({$expenseAccount}) - {$invoice->code}",
            ];
        }

        if ($serviceInfo['tax'] > 0) {
            $lines[] = [
                'account'     => AccountingSettings::get('vat_input_account', '1331'),
                'debit'       => (int) round($serviceInfo['tax']),
                'credit'      => 0,
                'description' => "Thuế GTGT đầu vào - {$invoice->code}",
            ];
        }

        $totalCredit = array_sum(array_column($lines, 'debit'));
        if ($totalCredit <= 0) return;

        $lines[] = [
            'account'      => $payableAccount,
            'debit'        => 0,
            'credit'       => $totalCredit,
            'description'  => "Phải trả NCC (dịch vụ) - {$invoice->code}",
            'partner_type' => 'supplier',
            'partner_id'   => $invoice->supplier_id,
        ];

        $this->accounting->tryPost(
            "Hóa đơn dịch vụ {$invoice->code}",
            Carbon::parse($invoice->invoice_date ?? now()),
            $lines,
            'purchase_invoice',
            $invoice->id,
            'ap'
        );
    }

    /**
     * Post JE per-line từ purchase_invoice_items.
     * Mỗi item = một debit line với project_id riêng.
     * VAT gom thành một dòng Nợ 1331 (nếu > 0).
     * Cr phân nhóm theo credit_account_code của từng item:
     *   - 3311 nếu hàng hóa/vật tư; 3312 nếu dịch vụ/chi phí.
     *   - Mỗi nhóm = một dòng Có riêng.
     */
    private function postFromItems(PurchaseInvoice $invoice): void
    {
        $type       = $invoice->invoice_type;
        $vatAccount = $type ? $type->vatInputAccount() : '1331';

        // Block nếu là inventory/fixed_asset nhưng vẫn có items (không nên xảy ra)
        if ($type && ($type->isInventoryBacked() || $type->isFixedAssetBacked())) {
            return;
        }

        $lines         = [];
        $creditBuckets = []; // credit_account_code => total (item.amount + item.tax_amount)

        foreach ($invoice->items as $item) {
            $amt = (int) round((float) $item->amount);
            $vat = (int) round((float) $item->tax_amount);
            if ($amt <= 0 && $vat <= 0) continue;

            // fallback project_id from invoice header when item.project_id missing
            $projId = $item->project_id ?? $invoice->project_id ?? null;

            if ($amt > 0) {
                $lines[] = [
                    'account'     => $item->account_code,
                    'debit'       => $amt,
                    'credit'      => 0,
                    'description' => $item->description ?: "Chi phí {$invoice->code}",
                    'project_id'  => $projId,
                ];
            }

            // Mỗi dòng item quyết định TK Có cho cả phần tiền + VAT của nó
            $creditAcct = $this->resolveItemCreditAccount($item, $invoice);
            $creditBuckets[$creditAcct] = ($creditBuckets[$creditAcct] ?? 0) + $amt + $vat;
        }

        if (empty($lines) && empty($creditBuckets)) return;

        // Gom VAT thành một dòng Nợ duy nhất
        $totalVat = array_sum(array_map(fn ($item) => (int) round((float) $item->tax_amount), $invoice->items->all()));
        if ($totalVat > 0) {
            $lines[] = [
                'account'     => $vatAccount,
                'debit'       => $totalVat,
                'credit'      => 0,
                'description' => "Thuế GTGT đầu vào - {$invoice->code}",
            ];
        }

        // Tạo dòng Có theo từng nhóm TK
        foreach ($creditBuckets as $creditAcct => $totalCredit) {
            if ($totalCredit <= 0) continue;
            $lines[] = [
                'account'      => $creditAcct,
                'debit'        => 0,
                'credit'       => $totalCredit,
                'description'  => "Phải trả NCC ({$creditAcct}) - {$invoice->code}",
                'partner_type' => 'supplier',
                'partner_id'   => $invoice->supplier_id,
            ];
        }

        if (empty($lines)) return;

        $label = $type ? $type->label() : 'Chi phí';
        $je = $this->accounting->tryPost(
            "{$label} {$invoice->code}",
            Carbon::parse($invoice->invoice_date ?? now()),
            $lines,
            'purchase_invoice',
            $invoice->id,
            'ap'
        );

        // If posted JE exists, create/sync Project WIP entries for TK154 lines
        if ($je) {
            foreach ($invoice->items as $item) {
                $acct = (string) ($item->account_code ?? '');
                if (!str_starts_with($acct, '154')) continue;

                $projId = $item->project_id ?? $invoice->project_id ?? null;
                if (!$projId) continue;

                // Create or sync WIP entry for this invoice item
                try {
                    $this->wipService->createFromPurchaseInvoiceItem($invoice, $item, $je->id, $this->resyncingAfterEdit);
                } catch (\Throwable $e) {
                    // don't break posting flow; log and continue
                    Log::warning("Failed to create WIP entry for PI item {$item->id}: {$e->getMessage()}");
                }
            }
        }
    }

    /**
     * Xác định TK Có cho một dòng item trong postFromItems.
     *
     * Ưu tiên:
     *   1. item.credit_account_code (người dùng chọn rõ)
     *   2. invoice.invoice_type → defaultCreditAccount()
     *   3. Suy ra từ TK Nợ: 152/153/156/211/213 → 3311; 154/641/642/811/241/242 → 3312
     *   4. Fallback về supplier.payable_account_code
     */
    private function resolveItemCreditAccount(\App\Models\PurchaseInvoiceItem $item, PurchaseInvoice $invoice): string
    {
        if ($item->credit_account_code) {
            return $item->credit_account_code;
        }

        if ($invoice->invoice_type) {
            return $invoice->invoice_type->defaultCreditAccount();
        }

        $code = ltrim((string) $item->account_code, '0');
        if (preg_match('/^(152|153|156|211|213)/', $code)) {
            return '3311';
        }
        if (preg_match('/^(154|64[0-9]|81[0-9]|241|242)/', $code)) {
            return '3312';
        }

        // Legacy fallback: dùng TK NCC đã cấu hình
        return $invoice->supplier->getPayableAccount();
    }

    /**
     * Kiểm tra đây là hóa đơn mua hàng hóa (inventory-backed) hay dịch vụ.
     *
     * Nếu invoice_type rõ ràng: trả về isInventoryBacked() trực tiếp.
     * Nếu không có invoice_type (hóa đơn cũ): dùng legacy logic.
     *   - Check 1: PO có items hàng hóa (product_id not null, line_type không phải service/fixed_asset)
     *   - Check 2: PO đã có StockEntry confirmed → hàng đã nhận, JE đã post bởi StockService
     */
    public function isGoodsPurchase(PurchaseInvoice $invoice): bool
    {
        // Explicit invoice_type overrides legacy detection
        if ($invoice->invoice_type !== null) {
            return $invoice->invoice_type->isInventoryBacked();
        }

        if (!$invoice->purchase_order_id) return false;

        // Check 1: PO items với line_type hàng hóa/NVL/CCDC
        if (PurchaseOrderItem::where('purchase_order_id', $invoice->purchase_order_id)
            ->whereNotNull('product_id')
            ->whereNotIn('line_type', ['service', 'fixed_asset'])
            ->exists()) {
            return true;
        }

        // Check 2: đã có NK confirmed (goods received, AP already posted by StockService)
        return StockEntry::where('purchase_order_id', $invoice->purchase_order_id)
            ->where('status', StockEntryStatus::Confirmed)
            ->exists();
    }

    /**
     * Tính phần dịch vụ/chi phí của hóa đơn.
     * - Nếu isGoodsPurchase() → không có phần dịch vụ (StockService xử lý toàn bộ)
     * - Nếu PO có mixed items (goods + service) → tỷ lệ theo giá trị service items
     * - Nếu không có PO hoặc PO chỉ có service items → toàn bộ là dịch vụ
     */
    private function getServicePortion(PurchaseInvoice $invoice): array
    {
        // Nếu toàn bộ là hàng hóa (checked bởi isGoodsPurchase) → không có phần dịch vụ
        if ($this->isGoodsPurchase($invoice)) {
            return ['subtotal' => 0, 'tax' => 0];
        }

        if (!$invoice->purchase_order_id) {
            // Không có PO → toàn bộ là dịch vụ
            return [
                'subtotal' => (float) $invoice->subtotal,
                'tax'      => (float) $invoice->tax_amount,
            ];
        }

        $allItems     = PurchaseOrderItem::where('purchase_order_id', $invoice->purchase_order_id)->get();
        $serviceItems = $allItems->whereIn('line_type', ['service']);

        if ($allItems->isEmpty()) {
            // PO không có items → treat as service (e.g., service PO without product lines)
            return [
                'subtotal' => (float) $invoice->subtotal,
                'tax'      => (float) $invoice->tax_amount,
            ];
        }

        if ($serviceItems->isEmpty()) {
            // Không có service item nào → toàn bộ là hàng hóa (không qua check 1 vì line_type mặc định goods)
            return ['subtotal' => 0, 'tax' => 0];
        }

        if ($allItems->count() === $serviceItems->count()) {
            // Tất cả items đều là service
            return [
                'subtotal' => (float) $invoice->subtotal,
                'tax'      => (float) $invoice->tax_amount,
            ];
        }

        // Mixed: tính tỷ lệ theo unit_price * quantity
        $totalValue   = $allItems->sum(fn ($i) => (float) $i->unit_price * (float) $i->quantity);
        $serviceValue = $serviceItems->sum(fn ($i) => (float) $i->unit_price * (float) $i->quantity);

        if ($totalValue <= 0) return ['subtotal' => 0, 'tax' => 0];

        $ratio = $serviceValue / $totalValue;

        return [
            'subtotal' => (float) $invoice->subtotal * $ratio,
            'tax'      => (float) $invoice->tax_amount * $ratio,
        ];
    }

    private function recalculatePaid(PurchaseInvoice $invoice): void
    {
        $invoice->refresh();
        $paid      = (float) $invoice->payments()->active()->sum('amount');
        $total     = (float) $invoice->total;
        $allocated = (float) $invoice->advance_allocated_amount;
        $totalPaid = $paid + $allocated;

        $status = match(true) {
            $invoice->status === PurchaseInvoiceStatus::Cancelled => $invoice->status,
            $totalPaid <= 0                                         => PurchaseInvoiceStatus::Valid,
            $totalPaid >= $total                                    => PurchaseInvoiceStatus::Paid,
            default                                                 => PurchaseInvoiceStatus::PartialPaid,
        };

        $invoice->update([
            'paid_amount' => $paid,
            'status'      => $status,
        ]);
    }

}


<?php

namespace App\Services;

use App\Enums\AccountingPostingStatus;
use App\Enums\SubcontractCostGroup;
use App\Models\AccountCode;
use App\Models\AccountingPeriod;
use App\Models\AccountingPostingJob;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\ProjectWipEntry;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AccountingService
{
    /**
     * Tạo và post một bút toán kép.
     *
     * $lines = [
     *   ['account' => '131', 'debit' => 5000000, 'credit' => 0, 'description' => '...'],
     *   ['account' => '511', 'debit' => 0, 'credit' => 4545455, 'description' => '...'],
     *   ['account' => '3331', 'debit' => 0, 'credit' => 454545, 'description' => '...'],
     * ]
     */
    public function post(
        string $description,
        CarbonInterface $date,
        array $lines,
        ?string $referenceType = null,
        ?int $referenceId = null,
        bool $isAuto = false,
        ?string $notes = null,
        ?string $journalSourceType = null,
        bool $excludeFromPeriodMovement = false,
        ?string $fiscalPeriod = null,
        bool $skipParentAccountCheck = false,
        bool $isReversal = false,
    ): JournalEntry {
        $this->validateLines($lines, $skipParentAccountCheck);
        // reference_type = null chỉ xảy ra với Phiếu kế toán thủ công (JournalEntryController::store()
        // luôn truyền null) — mọi bút toán tự động từ service khác đều truyền referenceType/sourceType.
        // isReversal=true (gọi từ reverse()) luôn bỏ qua — dòng đảo có thể biến Có154 (không bắt buộc
        // project_id) thành Nợ154, không được validate lại hay tạo WIP mới cho bút toán đảo.
        if ($referenceType === null && ! $isReversal) {
            $this->validateProjectDimensions($lines);
        }
        $this->checkPeriodOpen($date);

        // fiscal_period tự suy ra từ entry_date nếu không truyền
        $resolvedFiscalPeriod = $fiscalPeriod ?? $date->format('Y-m');

        return DB::transaction(function () use (
            $description, $date, $lines, $referenceType, $referenceId, $isAuto, $notes,
            $journalSourceType, $excludeFromPeriodMovement, $resolvedFiscalPeriod, $isReversal
        ) {
            // Bút toán tự động (is_auto=true) tạo ở trạng thái draft để kế toán duyệt trước khi hạch toán
            $status = $isAuto ? 'draft' : 'posted';

            $supplierId = null;
            $purchaseContractId = null;
            $purchaseOrderId = null;
            $supplierPrepaymentId = null;

            if ($referenceType === 'cash_voucher') {
                $voucher = \App\Models\CashVoucher::find($referenceId);
                if ($voucher && $voucher->reference_type === \App\Models\SupplierOpeningAdvance::class) {
                    $advance = \App\Models\SupplierOpeningAdvance::find($voucher->reference_id);
                    if ($advance) {
                        $supplierId = $advance->supplier_id;
                        $purchaseContractId = $advance->purchase_contract_id;
                        $purchaseOrderId = $advance->purchase_order_id;
                        $supplierPrepaymentId = $advance->id;
                    }
                }
            } elseif ($referenceType === \App\Models\SupplierOpeningAdvance::class || $referenceType === 'supplier_opening_advances') {
                $advance = \App\Models\SupplierOpeningAdvance::find($referenceId);
                if ($advance) {
                    $supplierId = $advance->supplier_id;
                    $purchaseContractId = $advance->purchase_contract_id;
                    $purchaseOrderId = $advance->purchase_order_id;
                    $supplierPrepaymentId = $advance->id;
                }
            } elseif ($referenceType === \App\Models\SupplierAdvanceAllocation::class || $referenceType === 'supplier_advance_allocations') {
                $allocation = \App\Models\SupplierAdvanceAllocation::find($referenceId);
                if ($allocation && $allocation->opening_advance_id) {
                    $advance = \App\Models\SupplierOpeningAdvance::find($allocation->opening_advance_id);
                    if ($advance) {
                        $supplierId = $advance->supplier_id;
                        $purchaseContractId = $advance->purchase_contract_id;
                        $purchaseOrderId = $advance->purchase_order_id;
                        $supplierPrepaymentId = $advance->id;
                    }
                }
            }

            $entry = JournalEntry::create([
                'code'                          => JournalEntry::generateCode(),
                'entry_date'                    => $date,
                'description'                   => $description,
                'reference_type'                => $referenceType,
                'reference_id'                  => $referenceId,
                'source_type'                   => $journalSourceType,
                'fiscal_period'                 => $resolvedFiscalPeriod,
                'exclude_from_period_movement'  => $excludeFromPeriodMovement,
                'status'                        => $status,
                'is_auto'                       => $isAuto,
                'created_by'                    => auth()->id() ?? 1,
                'posted_at'                     => $isAuto ? null : now(),
                'notes'                         => $notes,
                'supplier_id'                   => $supplierId,
                'purchase_contract_id'          => $purchaseContractId,
                'purchase_order_id'             => $purchaseOrderId,
                'supplier_prepayment_id'        => $supplierPrepaymentId,
            ]);

            foreach ($lines as $i => $line) {
                JournalEntryLine::create([
                    'journal_entry_id'   => $entry->id,
                    'account_code'       => $line['account'],
                    'description'        => $line['description'] ?? null,
                    'debit'              => (int) ($line['debit'] ?? 0),
                    'credit'             => (int) ($line['credit'] ?? 0),
                    'sort_order'         => $i,
                    'project_id'         => $line['project_id'] ?? null,
                    'cost_group'         => $line['cost_group'] ?? null,
                    'project_cost_note'  => $line['project_cost_note'] ?? null,
                    'partner_type'       => $line['partner_type'] ?? null,
                    'partner_id'         => $line['partner_id'] ?? null,
                ]);
            }

            // Mở kỳ kế toán nếu chưa tồn tại
            AccountingPeriod::findOrCreateForDate($date);

            if ($referenceType === null && $entry->status === 'posted' && ! $isReversal) {
                $this->createWipForManualEntry($entry);
            }

            return $entry;
        });
    }

    /** Duyệt bút toán nháp → posted */
    public function markPosted(JournalEntry $entry): void
    {
        DB::transaction(fn () => $this->markPostedLocked($entry));
    }

    /**
     * Khóa dòng bút toán + đọc lại trạng thái trong DB: thu hồi/hủy phiếu kho (VoucherJournalPostingService::guardReversal)
     * có thể vừa xóa/hủy bút toán nháp này — không được "ghi sổ" lại bản cũ đang nằm trong bộ nhớ.
     */
    private function markPostedLocked(JournalEntry $entry): void
    {
        $current = JournalEntry::whereKey($entry->id)->lockForUpdate()->value('status');
        if ($entry->status !== 'draft' || $current !== 'draft') {
            throw new \RuntimeException('Chỉ có thể duyệt bút toán đang ở trạng thái Nháp.');
        }
        $this->checkPeriodOpen(Carbon::parse($entry->entry_date));

        if ($entry->reference_type === null) {
            $entry->load('lines');
            $this->validateProjectDimensions($entry->lines->map(fn ($l) => [
                'account'    => $l->account_code,
                'debit'      => (float) $l->debit,
                'project_id' => $l->project_id,
                'cost_group' => $l->cost_group,
            ])->all());
        }

        $entry->update(['status' => 'posted', 'posted_at' => now()]);

        if ($entry->reference_type === null) {
            $this->createWipForManualEntry($entry);
        }
    }

    /**
     * Đảo bút toán nếu đã posted, hoặc xóa nếu vẫn còn draft.
     * Dùng trong các nghiệp vụ hủy/thu hồi để xử lý cả 2 trạng thái.
     */
    public function reverseOrDelete(string $refType, int $refId, string $reason): void
    {
        $entry = JournalEntry::where('reference_type', $refType)
            ->where('reference_id', $refId)
            ->whereIn('status', ['posted', 'draft'])
            ->whereRaw("description NOT LIKE 'Đảo:%'")
            ->first();

        if ($entry) {
            if ($entry->status === 'draft' && $entry->wasEverPosted()) {
                // V7-A: bút toán đã từng ghi sổ (bị thu hồi về nháp) → hủy, giữ lại lịch sử thay vì xóa vật lý
                $this->checkPeriodOpen(Carbon::parse($entry->entry_date));
                $entry->update([
                    'status'      => 'voided',
                    'voided_at'   => now(),
                    'voided_by'   => auth()->id(),
                    'void_reason' => $reason,
                ]);
            } elseif ($entry->status === 'draft') {
                $entry->lines()->delete();
                $entry->delete();
            } else {
                $this->reverse($entry, $reason);
            }
        }

        $this->releasePostingJobs($refType, $refId);
    }

    /**
     * Bút toán của chứng từ đã bị đảo/xóa → bỏ "dấu đã hạch toán" trong accounting_posting_jobs,
     * nếu không tryPost() sẽ coi là đã post và bỏ qua JE khi chứng từ được xác nhận lại
     * (lỗi gốc của NK-0054/NK-0065: xác nhận lại sau thu hồi không sinh JE).
     * Chỉ bỏ job mà JE của nó không còn hiệu lực (posted/draft) — job của JE khác cùng chứng từ vẫn giữ nguyên.
     */
    private function releasePostingJobs(string $refType, int $refId): void
    {
        AccountingPostingJob::where('source_type', $refType)
            ->where('source_id', $refId)
            ->where('status', AccountingPostingStatus::Posted)
            ->where(fn ($q) => $q->whereNull('journal_entry_id')
                ->orWhereNotIn('journal_entry_id', JournalEntry::select('id')->whereIn('status', ['posted', 'draft'])))
            ->delete();
    }

    /** Đảo bút toán (tạo bút toán ngược) */
    public function reverse(JournalEntry $entry, ?string $reason = null): JournalEntry
    {
        if ($entry->status !== 'posted') {
            throw new \RuntimeException('Chỉ có thể đảo bút toán đã hạch toán.');
        }

        // Chặn đảo bút toán đảo — tránh chuỗi "Đảo: Đảo: Đảo:..."
        if (str_starts_with($entry->description, 'Đảo:')) {
            throw new \RuntimeException('Không thể đảo một bút toán đảo. Liên hệ kế toán trưởng nếu cần điều chỉnh.');
        }

        $entry->load('lines');
        $reversedLines = $entry->lines->map(fn ($l) => [
            'account'     => $l->account_code,
            'debit'       => (int) $l->credit,
            'credit'      => (int) $l->debit,
            'description' => $l->description,
            'project_id'  => $l->project_id,
            'cost_group'  => $l->cost_group,
            'project_cost_note' => $l->project_cost_note,
            'partner_type' => $l->partner_type,
            'partner_id'  => $l->partner_id,
        ])->all();

        // Bút toán đảo luôn posted ngay (isAuto=false) — đây là bút toán điều chỉnh, không cần duyệt lại
        // skipParentAccountCheck=true: cho phép đảo JE legacy dùng TK tổng hợp (vd 331) mà không bị chặn
        $reversal = $this->post(
            description: 'Đảo: ' . $entry->description,
            date: now(),
            lines: $reversedLines,
            referenceType: $entry->reference_type,
            referenceId: $entry->reference_id,
            isAuto: false,
            notes: $reason,
            skipParentAccountCheck: true,
            isReversal: true,
        );

        $entry->update(['status' => 'reversed', 'reversed_by_id' => $reversal->id]);

        $this->cancelWipForEntry($entry, 'reversed', $reason);

        return $reversal;
    }

    /** Tạo bút toán thủ công ở trạng thái Nháp (không kiểm tra kỳ kế toán). */
    public function createDraft(
        string $description,
        CarbonInterface $date,
        array $lines,
        ?string $notes = null,
    ): JournalEntry {
        $this->validateLines($lines);

        return DB::transaction(function () use ($description, $date, $lines, $notes) {
            $entry = JournalEntry::create([
                'code'          => JournalEntry::generateCode(),
                'entry_date'    => $date,
                'description'   => $description,
                'status'        => 'draft',
                'is_auto'       => false,
                'created_by'    => auth()->id() ?? 1,
                'notes'         => $notes,
                'fiscal_period' => $date->format('Y-m'),
            ]);

            foreach ($lines as $i => $line) {
                JournalEntryLine::create([
                    'journal_entry_id'  => $entry->id,
                    'account_code'      => $line['account'],
                    'description'       => $line['description'] ?? null,
                    'debit'             => (int) ($line['debit'] ?? 0),
                    'credit'            => (int) ($line['credit'] ?? 0),
                    'sort_order'        => $i,
                    'project_id'        => $line['project_id'] ?? null,
                    'cost_group'        => $line['cost_group'] ?? null,
                    'project_cost_note' => $line['project_cost_note'] ?? null,
                    'partner_type'      => $line['partner_type'] ?? null,
                    'partner_id'        => $line['partner_id'] ?? null,
                ]);
            }

            return $entry;
        });
    }

    /**
     * Cập nhật dòng bút toán (chỉ khi draft).
     * Bút toán tự động bị sửa lần đầu: snapshot original_lines.
     */
    public function updateLines(JournalEntry $entry, array $lines, ?string $editReason = null): void
    {
        if ($entry->status !== 'draft') {
            throw new \RuntimeException('Chỉ có thể sửa dòng bút toán khi ở trạng thái Nháp.');
        }
        $this->validateLines($lines);

        DB::transaction(function () use ($entry, $lines, $editReason) {
            if ($entry->is_auto && ! $entry->edited_by_user) {
                $entry->load('lines');
                $snapshot = $entry->lines->map(fn ($l) => [
                    'account_code' => $l->account_code,
                    'debit'        => (int) $l->debit,
                    'credit'       => (int) $l->credit,
                    'description'  => $l->description,
                ])->toArray();
                $entry->update([
                    'original_lines' => $snapshot,
                    'edited_by_user' => true,
                    'edit_reason'    => $editReason,
                ]);
            } elseif ($entry->edited_by_user && $editReason) {
                $entry->update(['edit_reason' => $editReason]);
            }

            $entry->lines()->delete();
            foreach ($lines as $i => $line) {
                JournalEntryLine::create([
                    'journal_entry_id'  => $entry->id,
                    'account_code'      => $line['account'],
                    'description'       => $line['description'] ?? null,
                    'debit'             => (int) ($line['debit'] ?? 0),
                    'credit'            => (int) ($line['credit'] ?? 0),
                    'sort_order'        => $i,
                    'project_id'        => $line['project_id'] ?? null,
                    'cost_group'        => $line['cost_group'] ?? null,
                    'project_cost_note' => $line['project_cost_note'] ?? null,
                    'partner_type'      => $line['partner_type'] ?? null,
                    'partner_id'        => $line['partner_id'] ?? null,
                ]);
            }
        });
    }

    /** Thu hồi hạch toán: posted → draft (chỉ khi kỳ chưa khóa). */
    /**
     * Đổi ngày hạch toán (chỉ khi draft). Chặn nếu kỳ cũ hoặc kỳ mới không còn mở.
     * Đồng bộ fiscal_period + entry_date của WIP thủ công còn active (phiếu đã thu hồi hạch toán).
     */
    public function updateEntryDate(JournalEntry $entry, CarbonInterface $newDate): void
    {
        if ($entry->status !== 'draft') {
            throw new \RuntimeException('Chỉ có thể sửa ngày hạch toán khi bút toán ở trạng thái Nháp.');
        }
        if ($entry->entry_date->isSameDay($newDate)) {
            return;
        }
        $this->checkPeriodOpen(Carbon::parse($entry->entry_date));
        $this->checkPeriodOpen($newDate);

        DB::transaction(function () use ($entry, $newDate) {
            $entry->update([
                'entry_date'    => $newDate,
                'fiscal_period' => $newDate->format('Y-m'),
            ]);

            ProjectWipEntry::where('source_type', 'manual_journal_entry')
                ->where('journal_entry_id', $entry->id)
                ->where('status', 'active')
                ->update(['entry_date' => $newDate]);
        });
    }

    public function unpost(JournalEntry $entry): void
    {
        if ($entry->status !== 'posted') {
            throw new \RuntimeException('Chỉ có thể thu hồi bút toán đã hạch toán.');
        }
        $this->checkPeriodOpen(Carbon::parse($entry->entry_date));
        $entry->update(['status' => 'draft', 'posted_at' => null]);
    }

    /** Khôi phục dòng bút toán về trạng thái gốc (trước khi kế toán sửa). */
    public function restoreOriginalLines(JournalEntry $entry): void
    {
        if (! $entry->edited_by_user || ! $entry->original_lines) {
            throw new \RuntimeException('Không có bản sao bút toán gốc để khôi phục.');
        }
        if ($entry->status !== 'draft') {
            throw new \RuntimeException('Thu hồi hạch toán trước khi khôi phục dòng bút toán.');
        }

        $originalLines = $entry->original_lines;

        DB::transaction(function () use ($entry, $originalLines) {
            $entry->lines()->delete();
            foreach ($originalLines as $i => $line) {
                JournalEntryLine::create([
                    'journal_entry_id' => $entry->id,
                    'account_code'     => $line['account_code'],
                    'debit'            => (int) $line['debit'],
                    'credit'           => (int) $line['credit'],
                    'description'      => $line['description'] ?? null,
                    'sort_order'       => $i,
                ]);
            }
            $entry->update([
                'edited_by_user' => false,
                'edit_reason'    => null,
                'original_lines' => null,
            ]);
        });
    }

    /**
     * Số dư tài khoản trong khoảng thời gian.
     * Trả về: ['debit' => float, 'credit' => float, 'balance' => float]
     */
    public function getAccountBalance(string $accountCode, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $query = JournalEntryLine::where('account_code', $accountCode)
            ->whereHas('entry', fn ($q) => $q->where('status', 'posted'));

        if ($from) {
            $query->whereHas('entry', fn ($q) => $q->where('entry_date', '>=', $from));
        }
        if ($to) {
            $query->whereHas('entry', fn ($q) => $q->where('entry_date', '<=', $to));
        }

        $debit  = (float) $query->sum('debit');
        $credit = (float) $query->sum('credit');

        $account = AccountCode::find($accountCode);
        $balance = $account
            ? ($account->normal_balance === 'debit' ? $debit - $credit : $credit - $debit)
            : $debit - $credit;

        return compact('debit', 'credit', 'balance');
    }

    /**
     * Số dư nhiều tài khoản cùng lúc (tránh N+1).
     * Trả về: ['111' => ['debit'=>..., 'credit'=>..., 'balance'=>...], ...]
     */
    public function getMultipleBalances(array $accountCodes, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $query = JournalEntryLine::whereIn('account_code', $accountCodes)
            ->whereHas('entry', fn ($q) => $q->where('status', 'posted'))
            ->select('account_code', DB::raw('SUM(debit) as total_debit'), DB::raw('SUM(credit) as total_credit'))
            ->groupBy('account_code');

        if ($from) {
            $query->whereHas('entry', fn ($q) => $q->where('entry_date', '>=', $from));
        }
        if ($to) {
            $query->whereHas('entry', fn ($q) => $q->where('entry_date', '<=', $to));
        }

        $accounts = AccountCode::whereIn('code', $accountCodes)->get()->keyBy('code');
        $rows = $query->get()->keyBy('account_code');

        $result = [];
        foreach ($accountCodes as $code) {
            $row    = $rows->get($code);
            $acc    = $accounts->get($code);
            $debit  = (float) ($row?->total_debit ?? 0);
            $credit = (float) ($row?->total_credit ?? 0);
            $balance = $acc
                ? ($acc->normal_balance === 'debit' ? $debit - $credit : $credit - $debit)
                : $debit - $credit;
            $result[$code] = compact('debit', 'credit', 'balance');
        }

        return $result;
    }

    /**
     * Auto-posting với tracking. Không throw exception — ghi status vào accounting_posting_jobs.
     * Idempotent: nếu job đã posted thì return JE cũ, không tạo trùng.
     */
    public function tryPost(
        string $description,
        CarbonInterface $date,
        array $lines,
        string $sourceType,
        int $sourceId,
        string $postingType,
        bool $isAuto = true,
    ): ?JournalEntry {
        $job = AccountingPostingJob::firstOrNew([
            'source_type'  => $sourceType,
            'source_id'    => $sourceId,
            'posting_type' => $postingType,
        ]);

        if ($job->exists && $job->status === AccountingPostingStatus::Posted) {
            // Job cũ trỏ tới JE đã bị đảo/xóa (trước khi có releasePostingJobs) → hạch toán lại, không bỏ qua
            if (in_array($job->journalEntry?->status, ['posted', 'draft'], true)) {
                return $job->journalEntry;
            }
        }

        $job->fill([
            'description' => $description,
            'posting_date' => $date->toDateString(),
            'lines'        => $lines,
            'status'       => AccountingPostingStatus::Pending,
            'created_by'   => auth()->id() ?? 1,
        ]);
        $job->attempts = ($job->attempts ?? 0) + 1;
        $job->last_attempted_at = now();

        try {
            $entry = $this->post($description, $date, $lines, $sourceType, $sourceId, $isAuto);
            $job->status           = AccountingPostingStatus::Posted;
            $job->journal_entry_id = $entry->id;
            $job->error_code       = null;
            $job->error_message    = null;
            $job->posted_at        = now();
            $job->save();
            return $entry;
        } catch (\Throwable $e) {
            $job->status        = AccountingPostingStatus::Failed;
            $job->error_code    = $this->classifyError($e);
            $job->error_message = $e->getMessage();
            $job->save();
            Log::warning("AccountingService::tryPost [{$sourceType}#{$sourceId}/{$postingType}]: {$e->getMessage()}");
            return null;
        }
    }

    /**
     * V7-A (L3): hạch toán BẮT BUỘC cho chứng từ (kho...) — lỗi thì throw để transaction của chứng từ
     * rollback (không bao giờ "xác nhận thành công" mà thiếu bút toán), và idempotent:
     * nếu chứng từ đã có bút toán hiệu lực (draft/posted, không phải bút toán đảo) thì trả về bút toán đó.
     * Vẫn ghi accounting_posting_jobs như tryPost() để các màn theo dõi/audit hiện có dùng được.
     */
    public function postRequired(
        string $description,
        CarbonInterface $date,
        array $lines,
        string $sourceType,
        int $sourceId,
        string $postingType,
        bool $isAuto = true,
    ): JournalEntry {
        $existing = JournalEntry::where('reference_type', $sourceType)
            ->where('reference_id', $sourceId)
            ->whereIn('status', ['posted', 'draft'])
            ->whereRaw("description NOT LIKE 'Đảo:%'")
            ->lockForUpdate()
            ->first();

        $entry = $existing ?? $this->post($description, $date, $lines, $sourceType, $sourceId, $isAuto);

        $job = AccountingPostingJob::firstOrNew([
            'source_type'  => $sourceType,
            'source_id'    => $sourceId,
            'posting_type' => $postingType,
        ]);
        $job->fill([
            'description'      => $description,
            'posting_date'     => $date->toDateString(),
            'lines'            => $lines,
            'status'           => AccountingPostingStatus::Posted,
            'journal_entry_id' => $entry->id,
            'error_code'       => null,
            'error_message'    => null,
            'posted_at'        => now(),
            'created_by'       => $job->created_by ?? auth()->id() ?? 1,
        ]);
        $job->attempts = ($job->attempts ?? 0) + 1;
        $job->last_attempted_at = now();
        $job->save();

        return $entry;
    }

    /** V7-A: chặn nghiệp vụ (kho...) thuộc kỳ kế toán đã đóng/khóa — dùng trước khi tạo biến động. */
    public function assertPeriodOpen(CarbonInterface $date): void
    {
        $this->checkPeriodOpen($date);
    }

    /**
     * Retry một posting job đã failed/pending. Dùng lại description/date/lines đã lưu.
     * Nếu kỳ vẫn đóng → throw exception để controller báo lỗi cho user.
     */
    public function retryJob(AccountingPostingJob $job): JournalEntry
    {
        if ($job->status === AccountingPostingStatus::Posted && $job->journalEntry) {
            return $job->journalEntry;
        }

        $job->attempts++;
        $job->last_attempted_at = now();

        try {
            $entry = $this->post(
                $job->description,
                Carbon::parse($job->posting_date),
                $job->lines,
                $job->source_type,
                $job->source_id,
                true,
            );
            $job->status           = AccountingPostingStatus::Posted;
            $job->journal_entry_id = $entry->id;
            $job->error_code       = null;
            $job->error_message    = null;
            $job->posted_at        = now();
            $job->save();
            return $entry;
        } catch (\Throwable $e) {
            $job->status        = AccountingPostingStatus::Failed;
            $job->error_code    = $this->classifyError($e);
            $job->error_message = $e->getMessage();
            $job->save();
            throw $e;
        }
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    private function classifyError(\Throwable $e): string
    {
        $msg = $e->getMessage();
        if (str_contains($msg, 'đã đóng') || str_contains($msg, 'đã khóa')) {
            return 'PERIOD_CLOSED';
        }
        if ($e instanceof \InvalidArgumentException) {
            return 'INVALID_DATA';
        }
        return 'UNKNOWN';
    }

    private function validateLines(array $lines, bool $skipParentAccountCheck = false): void
    {
        if (count($lines) < 2) {
            throw new \InvalidArgumentException('Bút toán phải có ít nhất 2 dòng.');
        }

        $totalDebit  = array_sum(array_column($lines, 'debit'));
        $totalCredit = array_sum(array_column($lines, 'credit'));

        if (abs($totalDebit - $totalCredit) >= 1) {
            throw new \InvalidArgumentException(
                "Bút toán không cân: Nợ={$totalDebit}, Có={$totalCredit}."
            );
        }

        // Không được ghi bút toán vào tài khoản tổng hợp (is_detail = false)
        // Ngoại lệ: bút toán đảo (reverse) được phép dùng TK cha của JE gốc để cancel đúng entry
        if (! $skipParentAccountCheck) {
            $codes = array_unique(array_column($lines, 'account'));
            $parentCodes = AccountCode::whereIn('code', $codes)
                ->where('is_detail', false)
                ->pluck('code')
                ->toArray();

            if (! empty($parentCodes)) {
                $list = implode(', ', $parentCodes);
                throw new \InvalidArgumentException(
                    "Tài khoản tổng hợp không được ghi bút toán trực tiếp: {$list}. " .
                    "Vui lòng chọn tài khoản chi tiết (cấp cuối cùng)."
                );
            }
        }
    }

    private function checkPeriodOpen(CarbonInterface $date): void
    {
        $period = AccountingPeriod::where('year', $date->year)
            ->where('month', $date->month)
            ->first();

        if ($period && $period->status !== 'open') {
            throw new \RuntimeException(
                "Kỳ kế toán {$period->label()} đã đóng/khóa. Không thể hạch toán."
            );
        }
    }

    /** TK chi phí trực tiếp dự án (621 vật tư / 622 nhân công / 623 máy / 627 chung). */
    private const PROJECT_DIRECT_COST_PREFIXES = ['621', '622', '623', '627'];

    /**
     * Bắt buộc project_id/cost_group cho Phiếu kế toán thủ công (reference_type=null).
     * Chỉ áp dụng khi tạo/duyệt bút toán thủ công — không ảnh hưởng các service auto-posting khác
     * (StockService, ProjectWipService...) vì các nơi đó luôn truyền referenceType/sourceType.
     */
    private function validateProjectDimensions(array $lines): void
    {
        foreach ($lines as $line) {
            $account = (string) ($line['account'] ?? '');
            $debit   = (float) ($line['debit'] ?? 0);

            if ($debit <= 0) {
                continue;
            }

            if (str_starts_with($account, '154')) {
                if (empty($line['project_id'])) {
                    throw new \InvalidArgumentException('Dòng Nợ TK154 phải chọn Dự án.');
                }
                if (empty($line['cost_group'])) {
                    throw new \InvalidArgumentException('Dòng Nợ TK154 phải chọn Nhóm chi phí.');
                }
                continue;
            }

            // 621/622/623/627: chỉ bắt buộc project_id khi dòng đã được đánh dấu là chi phí dự án
            // (đánh dấu = người dùng đã chọn cost_group cho dòng đó).
            if (in_array(substr($account, 0, 3), self::PROJECT_DIRECT_COST_PREFIXES, true)
                && ! empty($line['cost_group']) && empty($line['project_id'])
            ) {
                throw new \InvalidArgumentException(
                    "Dòng Nợ TK{$account} đã chọn Nhóm chi phí (chi phí dự án) nhưng chưa chọn Dự án."
                );
            }
        }
    }

    /**
     * Tạo project_wip_entries cho các dòng Nợ TK154 đủ điều kiện (có project_id + cost_group)
     * khi một Phiếu kế toán thủ công được post. Chống trùng qua exists() + unique index DB.
     */
    public function createWipForManualEntry(JournalEntry $entry): void
    {
        $entry->load('lines');

        foreach ($entry->lines as $line) {
            if (! str_starts_with($line->account_code, '154')
                || (float) $line->debit <= 0
                || ! $line->project_id
                || ! $line->cost_group
            ) {
                continue;
            }

            $exists = ProjectWipEntry::where('source_type', 'manual_journal_entry')
                ->where('journal_entry_line_id', $line->id)
                ->exists();

            if ($exists) {
                continue;
            }

            ProjectWipEntry::create([
                'project_id'             => $line->project_id,
                'source_type'            => 'manual_journal_entry',
                'source_id'              => $entry->id,
                'journal_entry_id'       => $entry->id,
                'journal_entry_line_id'  => $line->id,
                'cost_type'              => SubcontractCostGroup::tryFrom($line->cost_group)?->wipCostType() ?? $line->cost_group,
                'amount'                 => (int) $line->debit,
                'description'            => $line->project_cost_note ?: ($line->description ?: $entry->description),
                'entry_date'             => $entry->entry_date,
                'created_by'             => $entry->created_by,
                'status'                 => 'active',
            ]);
        }
    }

    /** Soft-cancel WIP entries của Phiếu kế toán thủ công khi bút toán bị đảo/hủy — không hard-delete. */
    public function cancelWipForEntry(JournalEntry $entry, string $newStatus, ?string $reason = null): void
    {
        ProjectWipEntry::where('source_type', 'manual_journal_entry')
            ->where('journal_entry_id', $entry->id)
            ->where('status', 'active')
            ->update([
                'status'        => $newStatus,
                'cancel_reason' => $reason,
                'cancelled_by'  => auth()->id(),
                'cancelled_at'  => now(),
            ]);
    }
}

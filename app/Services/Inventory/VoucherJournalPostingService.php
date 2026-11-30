<?php

namespace App\Services\Inventory;

use App\Models\JournalEntry;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * MANUAL_INVENTORY_TRANSACTION_V1 — "Lưu, xác nhận & ghi sổ" + hiển thị bút toán liên quan của phiếu kho.
 * Ghi sổ tái dùng AccountingService::markPosted (cùng logic với nút Duyệt trên màn bút toán).
 * Gọi BÊN TRONG transaction xác nhận phiếu → ghi sổ lỗi thì rollback cả phiếu, kho, giá vốn, bút toán.
 */
class VoucherJournalPostingService
{
    private const STATUS = [
        'draft'    => ['Nháp (chờ ghi sổ)', 'gray'],
        'posted'   => ['Đã ghi sổ', 'green'],
        'reversed' => ['Đã đảo', 'red'],
        'voided'   => ['Đã hủy', 'red'],
    ];

    public function __construct(private AccountingService $accounting) {}

    /** Ghi sổ đòi hỏi đúng quyền như duyệt bút toán ở màn Kế toán (route + controller). */
    public static function canPost(?User $user): bool
    {
        return $user !== null
            && $user->can('accounting.journals.post')
            && $user->can('accounting.manage');
    }

    /**
     * Ghi sổ mọi bút toán nháp còn hiệu lực của chứng từ. Không có bút toán nào → lỗi
     * (để người dùng biết phiếu không phát sinh bút toán, dùng "Lưu & Xác nhận").
     */
    public function postFor(string $refType, int $refId): int
    {
        $drafts = $this->active($refType, $refId)->where('status', 'draft')->lockForUpdate()->get();
        $posted = $this->active($refType, $refId)->where('status', 'posted')->exists();

        if ($drafts->isEmpty() && ! $posted) {
            throw new RuntimeException('Phiếu không phát sinh bút toán (giá trị bằng 0 hoặc nghiệp vụ không hạch toán) — dùng "Lưu & Xác nhận".');
        }
        foreach ($drafts as $entry) {
            $entry->load('lines');
            if ($entry->lines->isEmpty() || ! $entry->isBalanced()) {
                throw new RuntimeException("Bút toán {$entry->code} không cân hoặc không có dòng — không thể ghi sổ.");
            }
            $this->accounting->markPosted($entry);
        }

        return $drafts->count();
    }

    /** Danh sách bút toán liên quan (kể cả đã đảo/hủy) để hiển thị trên trang chi tiết phiếu. */
    public function listFor(string $refType, int $refId): array
    {
        return JournalEntry::where('reference_type', $refType)->where('reference_id', $refId)
            ->withSum('lines', 'debit')->orderBy('id')->get()
            ->map(fn (JournalEntry $e) => [
                'id'           => $e->id,
                'code'         => $e->code,
                'entry_date'   => $e->entry_date?->format('Y-m-d'),
                'description'  => $e->description,
                'status'       => $e->status,
                'status_label' => self::STATUS[$e->status][0] ?? $e->status,
                'status_color' => self::STATUS[$e->status][1] ?? 'gray',
                'total'        => (float) $e->lines_sum_debit,
            ])->all();
    }

    /**
     * Chứng từ có bút toán gốc (không phải bút toán đảo) đang ở trạng thái Đã ghi sổ.
     * $lock = true: khóa FOR UPDATE mọi bút toán của chứng từ (gọi trong transaction) — chờ thao tác
     * ghi sổ đang chạy commit xong rồi mới đọc trạng thái, và chặn ghi sổ chen vào cho tới khi xong.
     */
    public static function hasPostedFor(string $refType, int $refId, bool $lock = false): bool
    {
        $q = JournalEntry::where('reference_type', $refType)->where('reference_id', $refId);
        if (! $lock) {
            return $q->where('status', 'posted')->whereRaw("description NOT LIKE 'Đảo:%'")->exists();
        }

        return $q->orderBy('id')->lockForUpdate()->get(['id', 'status', 'description'])
            ->contains(fn ($e) => $e->status === 'posted' && ! str_starts_with((string) $e->description, 'Đảo:'));
    }

    /**
     * Thu hồi / hủy / sửa ngày chứng từ có bút toán ĐÃ GHI SỔ = đảo/sửa sổ kế toán → cần cùng quyền với ghi sổ.
     * Trả về lý do chặn, hoặc null nếu được phép (chưa ghi sổ thì chỉ cần quyền kho hiện có).
     */
    public static function reverseBlockedReason(?User $user, string $refType, int $refId, bool $lock = false): ?string
    {
        if (self::canPost($user) || ! self::hasPostedFor($refType, $refId, $lock)) {
            return null;
        }

        return 'Bút toán của phiếu đã ghi sổ — cần quyền ghi sổ bút toán và quản lý kế toán '
            . '(accounting.journals.post + accounting.manage) để thu hồi, hủy hoặc sửa ngày phiếu.';
    }

    /**
     * Chạy thao tác thu hồi / hủy / sửa ngày trong MỘT transaction: khóa phiếu → khóa bút toán → kiểm tra quyền
     * → thực hiện. Không còn khe hở giữa bước kiểm tra và bước đảo sổ khi có người ghi sổ đồng thời.
     *
     * @param class-string<\Illuminate\Database\Eloquent\Model> $voucherClass
     * @throws RuntimeException khi bị chặn (rollback, không thay đổi dữ liệu)
     */
    public static function guardReversal(?User $user, string $refType, string $voucherClass, int $voucherId, callable $action): mixed
    {
        return DB::transaction(function () use ($user, $refType, $voucherClass, $voucherId, $action) {
            $voucherClass::whereKey($voucherId)->lockForUpdate()->first();
            if ($blocked = self::reverseBlockedReason($user, $refType, $voucherId, true)) {
                throw new RuntimeException($blocked);
            }

            return $action();
        });
    }

    private function active(string $refType, int $refId)
    {
        return JournalEntry::where('reference_type', $refType)->where('reference_id', $refId)
            ->whereRaw("description NOT LIKE 'Đảo:%'");
    }
}

<?php

namespace App\Services\Help;

use App\Models\HelpAcceptanceApproval as Approval;
use App\Models\HelpAcceptanceResult as Result;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ghi nhận kết quả + phê duyệt nghiệm thu. Chỉ ghi bảng help_acceptance_*, không đụng chứng từ nghiệp vụ.
 * Phê duyệt chỉ xét phần nghiệm thu chức năng; phần ý kiến (V7-B) độc lập, không bị khóa.
 */
class HelpAcceptanceService
{
    public const APPROVE_PERMISSION = 'help.acceptance.approve';

    /** Hiển thị giờ Việt Nam (app chạy UTC) — cùng quy ước màn Nhật ký hoạt động. */
    public static function fmt($dt): ?string
    {
        return $dt ? \Illuminate\Support\Carbon::parse($dt)->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') : null;
    }

    /** @return array<string, Result> */
    public function results(string $guide): array
    {
        return Result::with('checker:id,name')->where('guide_key', $guide)->get()->keyBy('item_code')->all();
    }

    public function approval(string $guide): ?Approval
    {
        return Approval::with('decider:id,name')->where('guide_key', $guide)->first();
    }

    public function isLocked(string $guide): bool
    {
        return in_array($this->approval($guide)?->decision, Approval::LOCKING, true);
    }

    /**
     * Quyền phê duyệt phải được cấp thật (trực tiếp hoặc qua vai trò) — KHÔNG kế thừa toàn quyền admin của Gate::before.
     */
    public function canApprove(User $user): bool
    {
        $c = self::APPROVE_PERMISSION;
        $direct = $user->permissions()->where('code', $c)->get();
        if ($direct->contains(fn ($p) => $p->pivot->effect === 'deny')) {
            return false;
        }

        return $direct->contains(fn ($p) => $p->pivot->effect === 'allow')
            || $user->roles()->whereHas('permissions', fn ($q) => $q->where('code', $c))->exists();
    }

    public function record(string $guide, string $code, string $section, array $data, int $userId): Result
    {
        if ($section === HelpGuideRepository::FUNCTIONAL && $this->isLocked($guide)) {
            throw ValidationException::withMessages(['status' => 'Nghiệm thu đã được phê duyệt — muốn sửa kết quả, Owner cần mở lại nghiệm thu.']);
        }

        return DB::transaction(function () use ($guide, $code, $data, $userId) {
            $result = Result::updateOrCreate(['guide_key' => $guide, 'item_code' => $code], [
                'status' => $data['status'], 'comment' => $data['comment'] ?? null, 'document_refs' => $data['document_refs'] ?? null,
                'checked_by' => $userId, 'checked_at' => now(),
            ]);
            $this->log($guide, $code, 'record', $data['status'], $data['comment'] ?? null, $data['document_refs'] ?? null, $userId);

            return $result;
        });
    }

    /**
     * approved: mọi nội dung chức năng đều Đạt ("Chưa phát sinh" không tính là Đạt);
     * conditional: đã kiểm tra hết + bắt buộc ghi điều kiện còn tồn tại; rejected: luôn được.
     */
    public function approve(string $guide, array $codes, string $decision, ?string $note, int $userId): Approval
    {
        $p = $this->progress($codes, $this->results($guide));
        $note = trim((string) $note) ?: null;
        $error = match (true) {
            $decision !== 'rejected' && $p['pending'] > 0 => "Còn {$p['pending']} nội dung chưa kiểm tra.",
            $decision === 'approved' && $p['failed'] + $p['not_applicable'] > 0 => "Có {$p['failed']} nội dung Không đạt và {$p['not_applicable']} nội dung Chưa phát sinh nghiệp vụ — chỉ có thể nghiệm thu có điều kiện hoặc chưa đồng ý.",
            $decision === 'conditional' && ! $note => 'Ghi rõ các điều kiện còn tồn tại khi nghiệm thu có điều kiện.',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages([$decision === 'conditional' && ! $note && ! $p['pending'] ? 'note' : 'decision' => $error]);
        }

        return DB::transaction(function () use ($guide, $decision, $note, $userId) {
            $this->log($guide, null, 'approve', $decision, $note, null, $userId);

            return Approval::updateOrCreate(['guide_key' => $guide],
                ['decision' => $decision, 'note' => $note, 'decided_by' => $userId, 'decided_at' => now()]);
        });
    }

    /** Owner mở lại nghiệm thu: xóa quyết định hiện hành, lưu lịch sử kèm lý do. */
    public function reopen(string $guide, string $reason, int $userId): void
    {
        $approval = $this->approval($guide);
        if (! $approval) {
            throw ValidationException::withMessages(['reason' => 'Nghiệm thu chưa có quyết định để mở lại.']);
        }
        DB::transaction(function () use ($guide, $approval, $reason, $userId) {
            $this->log($guide, null, 'reopen', $approval->decision, $reason, null, $userId);
            $approval->delete();
        });
    }

    /** Lịch sử phê duyệt / mở lại, mới nhất trước. */
    public function history(string $guide): array
    {
        return DB::table('help_acceptance_logs as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.guide_key', $guide)->whereIn('l.action', ['approve', 'reopen'])
            ->orderByDesc('l.id')->get(['l.action', 'l.status', 'l.comment', 'l.created_at', 'u.name as by'])
            ->map(fn ($r) => ['action' => $r->action, 'decision' => $r->status, 'note' => $r->comment, 'by' => $r->by,
                'at' => self::fmt($r->created_at)])->all();
    }

    /** Đếm theo trạng thái cho danh sách mã (mã chưa có kết quả = pending). done = đã kiểm tra (gồm cả Chưa phát sinh). */
    public function progress(array $codes, array $results, array $statuses = Result::STATUSES): array
    {
        $out = ['total' => count($codes)] + array_fill_keys($statuses, 0);
        foreach ($codes as $c) {
            $s = $results[$c]->status ?? 'pending';
            $out[$s] = ($out[$s] ?? 0) + 1;
        }
        $out['done'] = $out['total'] - $out['pending'];

        return $out;
    }

    private function log(string $guide, ?string $code, string $action, ?string $status, ?string $comment, ?string $refs, int $userId): void
    {
        DB::table('help_acceptance_logs')->insert(['guide_key' => $guide, 'item_code' => $code, 'action' => $action, 'status' => $status,
            'comment' => $comment, 'document_refs' => $refs, 'user_id' => $userId, 'created_at' => now()]);
    }
}

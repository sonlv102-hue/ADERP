<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kết quả một nội dung nghiệm thu (Hướng dẫn sử dụng). Không liên kết chứng từ nghiệp vụ. */
class HelpAcceptanceResult extends Model
{
    /** Nghiệm thu chức năng. "Chưa phát sinh nghiệp vụ" KHÔNG được tính là Đạt. */
    public const STATUSES = ['pending', 'passed', 'failed', 'not_applicable'];

    /** Ý kiến xử lý sai lệch lịch sử — chỉ ghi nhận, không điều chỉnh dữ liệu kế toán. */
    public const OPINION_STATUSES = ['pending', 'agreed', 'disagreed', 'discuss'];

    /** Trạng thái bắt buộc ghi ý kiến. */
    public const COMMENT_REQUIRED = ['failed', 'disagreed', 'discuss'];

    public static function statusesFor(string $section): array
    {
        return $section === 'opinion' ? self::OPINION_STATUSES : self::STATUSES;
    }

    protected $fillable = ['guide_key', 'item_code', 'status', 'comment', 'document_refs', 'checked_by', 'checked_at'];

    protected $casts = ['checked_at' => 'datetime'];

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}

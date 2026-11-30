<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phê duyệt nghiệm thu của Owner cho một hướng dẫn. */
class HelpAcceptanceApproval extends Model
{
    public const DECISIONS = ['approved', 'conditional', 'rejected'];

    /** Các quyết định khóa việc ghi nhận kết quả. */
    public const LOCKING = ['approved', 'conditional'];

    protected $fillable = ['guide_key', 'decision', 'note', 'decided_by', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

<?php

namespace App\Rules;

use App\Services\DocumentCodeRegistry;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** V7-A: mã chứng từ chưa từng được phát hành cho chứng từ khác (kể cả chứng từ đã xóa/hủy). */
class DocumentCodeNotIssued implements ValidationRule
{
    public function __construct(private string $docType, private ?int $documentId = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ! DocumentCodeRegistry::isAvailable($this->docType, $value, $this->documentId)) {
            $fail(DocumentCodeRegistry::takenMessage($value));
        }
    }
}

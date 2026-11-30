<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * V7-A: mã chứng từ đã phát hành không bao giờ được cấp lại (kể cả khi chứng từ bị xóa/hủy),
 * và không trùng khi nhiều người thao tác đồng thời.
 *
 * - document_sequences: số cuối đã phát hành theo key (NK-, XK-, DH-, BT-2026...) — chỉ tăng.
 * - issued_document_codes: UNIQUE(doc_type, code) — chốt chặn cuối cùng ở tầng DB.
 */
class DocumentCodeRegistry
{
    /** Mã gợi ý tiếp theo (KHÔNG tiêu số) — dùng để hiển thị trên form. */
    public static function preview(string $key, int $pad = 4, ?string $codePrefix = null): string
    {
        $codePrefix ??= $key;
        $n = self::currentNumber($key, $codePrefix) + 1;
        $docType = self::docTypeOf($codePrefix);
        while (self::isIssued($docType, self::format($codePrefix, $n, $pad))) {
            $n++;
        }
        return self::format($codePrefix, $n, $pad);
    }

    /** Cấp mã mới (tiêu số, khóa dòng sequence — an toàn đồng thời). */
    public static function next(string $key, int $pad = 4, ?string $codePrefix = null): string
    {
        $codePrefix ??= $key;
        $docType = self::docTypeOf($codePrefix);

        return DB::transaction(function () use ($key, $pad, $codePrefix, $docType) {
            self::ensureSequence($key, $codePrefix);
            $row = DB::table('document_sequences')->where('key', $key)->lockForUpdate()->first();
            $n = (int) $row->last_number + 1;
            while (self::isIssued($docType, self::format($codePrefix, $n, $pad))) {
                $n++;
            }
            DB::table('document_sequences')->where('key', $key)
                ->update(['last_number' => $n, 'updated_at' => now()]);
            return self::format($codePrefix, $n, $pad);
        });
    }

    /**
     * Đăng ký mã cho chứng từ (gọi khi tạo/đổi mã). Mã đã phát hành cho chứng từ khác → ValidationException.
     * Phải chạy trong transaction của thao tác lưu chứng từ để rollback cùng nhau.
     */
    public static function register(string $docType, string $code, ?int $documentId): void
    {
        $existing = DB::table('issued_document_codes')
            ->where('doc_type', $docType)->where('code', $code)->first();

        if ($existing) {
            if ($existing->document_id !== null && (int) $existing->document_id === (int) $documentId) {
                return;
            }
            throw self::takenException($code);
        }

        try {
            DB::table('issued_document_codes')->insert([
                'doc_type' => $docType, 'code' => $code, 'document_id' => $documentId, 'issued_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Vi phạm UNIQUE do request song song vừa đăng ký cùng mã
            throw self::takenException($code);
        }

        self::bumpSequenceFor($docType, $code);
    }

    /** Mã còn dùng được cho chứng từ này không (chưa phát hành, hoặc đã phát hành cho chính nó). */
    public static function isAvailable(string $docType, string $code, ?int $documentId = null): bool
    {
        $row = DB::table('issued_document_codes')->where('doc_type', $docType)->where('code', $code)->first();
        return $row === null || ($documentId !== null && (int) $row->document_id === $documentId);
    }

    public static function takenMessage(string $code): string
    {
        return "Mã {$code} đã được phát hành trước đó (kể cả chứng từ đã hủy/xóa) và không được dùng lại. Vui lòng dùng mã khác.";
    }

    private static function takenException(string $code): ValidationException
    {
        return ValidationException::withMessages(['code' => self::takenMessage($code)]);
    }

    private static function isIssued(string $docType, string $code): bool
    {
        return DB::table('issued_document_codes')->where('doc_type', $docType)->where('code', $code)->exists();
    }

    /** Mã do người dùng nhập đúng mẫu (prefix + số) → nâng sequence để mã tự sinh không quay lại số đó. */
    private static function bumpSequenceFor(string $docType, string $code): void
    {
        if ($docType === 'BT-') {
            if (! preg_match('/^BT-(\d{4})(\d+)$/', $code, $m)) return;
            $key = 'BT-' . $m[1];
            $n   = (int) $m[2];
            $codePrefix = $key;
        } else {
            if (! preg_match('/^' . preg_quote($docType, '/') . '(\d+)$/', $code, $m)) return;
            $key = $docType;
            $n   = (int) $m[1];
            $codePrefix = $docType;
        }

        self::ensureSequence($key, $codePrefix);
        DB::table('document_sequences')->where('key', $key)->where('last_number', '<', $n)
            ->update(['last_number' => $n, 'updated_at' => now()]);
    }

    private static function currentNumber(string $key, string $codePrefix): int
    {
        $last = DB::table('document_sequences')->where('key', $key)->value('last_number');
        return $last !== null ? (int) $last : self::maxIssuedNumber($codePrefix);
    }

    private static function ensureSequence(string $key, string $codePrefix): void
    {
        if (DB::table('document_sequences')->where('key', $key)->exists()) {
            return;
        }
        DB::table('document_sequences')->insertOrIgnore([
            'key' => $key, 'last_number' => self::maxIssuedNumber($codePrefix),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function maxIssuedNumber(string $codePrefix): int
    {
        $max = 0;
        DB::table('issued_document_codes')
            ->where('doc_type', self::docTypeOf($codePrefix))
            ->where('code', 'like', $codePrefix . '%')
            ->pluck('code')
            ->each(function ($code) use ($codePrefix, &$max) {
                $rest = substr($code, strlen($codePrefix));
                if (ctype_digit($rest)) {
                    $max = max($max, (int) $rest);
                }
            });
        return $max;
    }

    /** "BT-2026" → "BT-"; "NK-" → "NK-". */
    private static function docTypeOf(string $codePrefix): string
    {
        return str_starts_with($codePrefix, 'BT-') ? 'BT-' : $codePrefix;
    }

    private static function format(string $codePrefix, int $n, int $pad): string
    {
        return $codePrefix . str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
    }
}

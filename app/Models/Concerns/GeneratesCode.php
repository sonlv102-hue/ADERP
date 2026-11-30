<?php

namespace App\Models\Concerns;

use App\Services\DocumentCodeRegistry;

/**
 * Trait GeneratesCode — mã chứng từ tự động, không bao giờ cấp lại mã đã phát hành (V7-A).
 *
 * Cách dùng trong Model:
 *   use GeneratesCode;
 *   protected static string $codePrefix = 'DH-';
 *   protected static int $codePad = 4;
 *
 * - nextCode(): mã gợi ý để hiển thị trên form (không tiêu số).
 * - claimCode(): cấp mã ngay (tiêu số, an toàn đồng thời) — dùng khi server tự đặt mã.
 * - Khi lưu: mã được đăng ký vào issued_document_codes (UNIQUE) → mã đã phát hành cho chứng từ
 *   khác (kể cả chứng từ đã xóa trước đây) bị từ chối bằng ValidationException trên field "code".
 */
trait GeneratesCode
{
    public static function bootGeneratesCode(): void
    {
        static::creating(function ($model) {
            if (blank($model->code)) {
                $model->code = static::claimCode();
            }
        });

        static::created(function ($model) {
            DocumentCodeRegistry::register(static::$codePrefix, (string) $model->code, (int) $model->getKey());
        });

        static::updated(function ($model) {
            if ($model->wasChanged('code')) {
                DocumentCodeRegistry::register(static::$codePrefix, (string) $model->code, (int) $model->getKey());
            }
        });
    }

    public static function nextCode(): string
    {
        return DocumentCodeRegistry::preview(static::$codePrefix, static::$codePad ?? 4);
    }

    public static function claimCode(): string
    {
        return DocumentCodeRegistry::next(static::$codePrefix, static::$codePad ?? 4);
    }
}

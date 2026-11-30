<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V7-A: mã chứng từ không bao giờ bị cấp lại + đánh dấu bút toán đã từng ghi sổ.
 * - document_sequences: số thứ tự cuối cùng đã phát hành theo prefix (không giảm khi xóa chứng từ).
 * - issued_document_codes: mọi mã đã phát hành (kể cả của chứng từ đã bị xóa trước đây) — UNIQUE.
 * - journal_entries.first_posted_at: không bị xóa khi unpost → biết bút toán đã từng ghi sổ.
 */
return new class extends Migration
{
    /** prefix => [bảng, model class lưu trong activity_log] */
    private const SOURCES = [
        'NK-' => ['stock_entries', 'App\\Models\\StockEntry'],
        'XK-' => ['stock_exits', 'App\\Models\\StockExit'],
        'DH-' => ['orders', 'App\\Models\\Order'],
        'BT-' => ['journal_entries', 'App\\Models\\JournalEntry'],
    ];

    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->string('key', 30)->primary();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::create('issued_document_codes', function (Blueprint $table) {
            $table->id();
            $table->string('doc_type', 10);
            $table->string('code', 60);
            $table->unsignedBigInteger('document_id')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->unique(['doc_type', 'code']);
            $table->index(['doc_type', 'document_id']);
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->timestamp('first_posted_at')->nullable()->after('posted_at');
        });

        DB::table('journal_entries')->whereNotNull('posted_at')->update(['first_posted_at' => DB::raw('posted_at')]);

        $this->backfillFirstPostedFromActivityLog();
        $this->seedIssuedCodes();
        $this->seedSequences();
    }

    public function down(): void
    {
        Schema::table('journal_entries', fn (Blueprint $t) => $t->dropColumn('first_posted_at'));
        Schema::dropIfExists('issued_document_codes');
        Schema::dropIfExists('document_sequences');
    }

    /** JE đã từng posted rồi bị unpost: posted_at = null nhưng activity_log còn ghi lại status=posted. */
    private function backfillFirstPostedFromActivityLog(): void
    {
        if (! Schema::hasTable('activity_log')) {
            return;
        }
        DB::table('activity_log')
            ->where('subject_type', 'App\\Models\\JournalEntry')
            ->whereIn('event', ['created', 'updated'])
            ->orderBy('id')
            ->select(['subject_id', 'properties', 'created_at'])
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    $props = json_decode((string) $row->properties, true) ?: [];
                    if (($props['attributes']['status'] ?? null) !== 'posted') {
                        continue;
                    }
                    DB::table('journal_entries')->where('id', $row->subject_id)
                        ->whereNull('first_posted_at')
                        ->update(['first_posted_at' => $row->created_at]);
                }
            });
    }

    private function seedIssuedCodes(): void
    {
        $now = now();
        foreach (self::SOURCES as $prefix => [$table, $model]) {
            DB::table($table)->select(['id', 'code', 'created_at'])->orderBy('id')
                ->chunk(500, function ($rows) use ($prefix, $now) {
                    $this->insertCodes($rows->map(fn ($r) => [
                        'doc_type' => $prefix, 'code' => $r->code, 'document_id' => $r->id,
                        'issued_at' => $r->created_at ?? $now,
                    ])->all());
                });

            if (! Schema::hasTable('activity_log')) {
                continue;
            }
            // Mã của chứng từ đã bị xóa vật lý trước V7 → vẫn coi là đã phát hành
            DB::table('activity_log')->where('subject_type', $model)->where('event', 'deleted')
                ->select(['properties', 'created_at'])->orderBy('id')
                ->chunk(500, function ($rows) use ($prefix) {
                    $codes = [];
                    foreach ($rows as $r) {
                        $props = json_decode((string) $r->properties, true) ?: [];
                        $code = $props['old']['code'] ?? $props['attributes']['code'] ?? null;
                        if ($code) {
                            $codes[] = ['doc_type' => $prefix, 'code' => $code, 'document_id' => null, 'issued_at' => $r->created_at];
                        }
                    }
                    $this->insertCodes($codes);
                });
        }
    }

    private function insertCodes(array $rows): void
    {
        $rows = array_values(array_filter($rows, fn ($r) => $r['code'] !== null && $r['code'] !== ''));
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('issued_document_codes')->insertOrIgnore($chunk);
        }
    }

    /** Sequence = số lớn nhất đã phát hành theo prefix (BT- theo năm: key "BT-2026"). */
    private function seedSequences(): void
    {
        $max = [];
        DB::table('issued_document_codes')->select(['doc_type', 'code'])->orderBy('id')
            ->chunk(1000, function ($rows) use (&$max) {
                foreach ($rows as $r) {
                    if ($r->doc_type === 'BT-') {
                        if (preg_match('/^BT-(\d{4})(\d+)$/', $r->code, $m)) {
                            $key = 'BT-' . $m[1];
                            $max[$key] = max($max[$key] ?? 0, (int) $m[2]);
                        }
                    } elseif (preg_match('/^' . preg_quote($r->doc_type, '/') . '(\d+)$/', $r->code, $m)) {
                        $max[$r->doc_type] = max($max[$r->doc_type] ?? 0, (int) $m[1]);
                    }
                }
            });

        $now = now();
        foreach ($max as $key => $n) {
            DB::table('document_sequences')->insertOrIgnore([
                'key' => $key, 'last_number' => $n, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
};

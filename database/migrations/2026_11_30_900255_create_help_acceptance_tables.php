<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hướng dẫn sử dụng → nghiệm thu trực tuyến. Chỉ lưu kết quả kiểm tra/phê duyệt,
 * KHÔNG liên kết hay thay đổi chứng từ kho/kế toán. Nội dung hướng dẫn nằm ở file riêng tư (config/help_guides.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_acceptance_results', function (Blueprint $t) {
            $t->id();
            $t->string('guide_key', 50);
            $t->string('item_code', 30);
            $t->string('status', 20)->default('pending'); // pending|passed|failed|not_applicable
            $t->text('comment')->nullable();
            $t->string('document_refs', 255)->nullable();
            $t->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['guide_key', 'item_code']);
        });

        Schema::create('help_acceptance_logs', function (Blueprint $t) {
            $t->id();
            $t->string('guide_key', 50);
            $t->string('item_code', 30)->nullable(); // null = log phê duyệt
            $t->string('action', 20);                // record|approve|reopen
            $t->string('status', 20)->nullable();
            $t->text('comment')->nullable();
            $t->string('document_refs', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->index(['guide_key', 'item_code']);
        });

        Schema::create('help_acceptance_approvals', function (Blueprint $t) {
            $t->id();
            $t->string('guide_key', 50)->unique();
            $t->string('decision', 20); // approved|conditional|rejected
            $t->text('note')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_acceptance_approvals');
        Schema::dropIfExists('help_acceptance_logs');
        Schema::dropIfExists('help_acceptance_results');
    }
};

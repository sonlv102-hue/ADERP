<?php

namespace App\Console\Commands;

use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Bút toán đảo tạo TRƯỚC bản sửa AccountingService::reverse() không mang đối tượng (partner_type/partner_id) của dòng gốc
 * → sổ chi tiết công nợ theo đối tượng thấy dòng gốc nhưng không thấy dòng đảo.
 * Command chỉ chép CHIỀU đối tượng từ dòng gốc sang dòng đảo tương ứng (không đổi TK, không đổi số tiền).
 * Ghép dòng: cùng sort_order + cùng TK + Nợ/Có hoán đổi; không ghép được chắc chắn → bỏ qua, báo cáo.
 * Mặc định dry-run; thêm --apply mới ghi.
 */
class JournalEntryBackfillReversalPartnersCommand extends Command
{
    protected $signature = 'journal-entries:backfill-reversal-partners {--apply : Ghi thật (mặc định chỉ xem trước)}';

    protected $description = 'Chép đối tượng kế toán từ bút toán gốc sang bút toán đảo cũ thiếu đối tượng (dry-run mặc định).';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $originals = JournalEntry::where('status', 'reversed')->whereNotNull('reversed_by_id')->with('lines')->orderBy('id')->get();
        $plan = [];
        $skipped = [];

        foreach ($originals as $orig) {
            $revLines = JournalEntryLine::where('journal_entry_id', $orig->reversed_by_id)->get();
            foreach ($orig->lines->whereNotNull('partner_id') as $ol) {
                $cands = $revLines->filter(fn ($rl) => $rl->account_code === $ol->account_code
                    && (int) $rl->debit === (int) $ol->credit && (int) $rl->credit === (int) $ol->debit);
                $match = $cands->count() === 1 ? $cands->first() : $cands->firstWhere('sort_order', $ol->sort_order);
                if (! $match) {
                    $skipped[] = [$orig->code, $ol->account_code, 'không ghép được dòng đảo'];
                    continue;
                }
                if ($match->partner_id !== null) {
                    if ($match->partner_type !== $ol->partner_type || (int) $match->partner_id !== (int) $ol->partner_id) {
                        $skipped[] = [$orig->code, $ol->account_code, 'dòng đảo đã có đối tượng khác'];
                    }
                    continue;
                }
                $plan[] = [$match, $ol, $orig];
            }
        }

        $this->table(['BT gốc', 'BT đảo (line)', 'TK', 'Nợ', 'Có', 'Đối tượng'], array_map(fn ($p) => [
            $p[2]->code, $p[0]->journal_entry_id . ' (#' . $p[0]->id . ')', $p[0]->account_code,
            number_format((int) $p[0]->debit), number_format((int) $p[0]->credit), $p[1]->partner_type . ':' . $p[1]->partner_id,
        ], $plan));
        foreach ($skipped as $s) {
            $this->warn("Bỏ qua {$s[0]} TK {$s[1]}: {$s[2]}");
        }

        if (! $apply) {
            $this->info(count($plan) . ' dòng sẽ được cập nhật. Dry-run — thêm --apply để ghi.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan) {
            foreach ($plan as [$rl, $ol]) {
                $rl->update(['partner_type' => $ol->partner_type, 'partner_id' => $ol->partner_id]);
            }
        });
        $this->info('Đã cập nhật ' . count($plan) . ' dòng.');

        return self::SUCCESS;
    }
}

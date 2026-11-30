<?php

namespace App\Exports\Help;

use App\Exports\CompanyCashFlow\Concerns\SanitizesFormulaInjection;
use App\Models\HelpAcceptanceApproval;
use App\Services\Help\HelpAcceptanceService as Svc;
use App\Services\Help\HelpGuideRepository as Repo;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Xuất kết quả nghiệm thu (1 sheet): phần A nghiệm thu chức năng (tính phê duyệt), phần B ý kiến sai lệch lịch sử
 * (không tính phê duyệt), lịch sử phê duyệt / mở lại. Cách đếm khớp giao diện.
 */
class HelpAcceptanceExport implements FromArray, WithColumnWidths, WithStyles, WithTitle
{
    use SanitizesFormulaInjection;

    public const STATUS_LABELS = ['pending' => 'Chưa kiểm tra', 'passed' => 'Đạt', 'failed' => 'Không đạt', 'not_applicable' => 'Chưa phát sinh nghiệp vụ',
        'agreed' => 'Đồng ý phương án', 'disagreed' => 'Không đồng ý', 'discuss' => 'Cần trao đổi thêm'];

    public const DECISION_LABELS = ['approved' => 'Đồng ý nghiệm thu', 'conditional' => 'Nghiệm thu có điều kiện', 'rejected' => 'Chưa đồng ý'];

    private const HEADER = ['Mã', 'Nhóm', 'Nội dung', 'Trạng thái', 'Ý kiến kế toán', 'Chứng từ liên quan', 'Người ghi nhận', 'Thời gian'];

    /** @var array<int, string> số dòng cần tô đậm (tiêu đề phần / header) */
    private array $boldRows = [];

    public function __construct(private string $guideTitle, private array $items, private array $results,
        private ?HelpAcceptanceApproval $approval, private array $history = []) {}

    public function array(): array
    {
        $a = $this->approval;
        $rows = [
            ['KẾT QUẢ NGHIỆM THU — ' . mb_strtoupper($this->guideTitle)],
            ['Xuất lúc: ' . Svc::fmt(now())],
            ['Phê duyệt nghiệm thu chức năng: ' . ($a ? self::DECISION_LABELS[$a->decision] . ' — ' . ($a->decider?->name ?? '') . ' — '
                . Svc::fmt($a->decided_at) . ($a->note ? ' — ' . $a->note : '') : 'Chưa phê duyệt')],
        ];
        $this->section($rows, Repo::FUNCTIONAL, 'A. NGHIỆM THU CHỨC NĂNG (tính vào phê duyệt)',
            fn ($c) => "Tổng {$c['total']} · Đã kiểm tra {$c['done']} · Đạt {$c['passed']} · Không đạt {$c['failed']} · Chưa phát sinh nghiệp vụ {$c['not_applicable']} (không tính là Đạt) · Chưa kiểm tra {$c['pending']}");
        $this->section($rows, Repo::OPINION, 'B. Ý KIẾN XỬ LÝ SAI LỆCH LỊCH SỬ (không tính vào phê duyệt, không tự điều chỉnh dữ liệu kế toán)',
            fn ($c) => "Tổng {$c['total']} · Đã có ý kiến {$c['done']} · Đồng ý phương án {$c['agreed']} · Không đồng ý {$c['disagreed']} · Cần trao đổi thêm {$c['discuss']} · Chưa có ý kiến {$c['pending']}");

        $rows[] = [];
        $this->boldRows[] = count($rows) + 1;
        $rows[] = ['LỊCH SỬ PHÊ DUYỆT / MỞ LẠI'];
        foreach ($this->history as $h) {
            $act = $h['action'] === 'reopen' ? 'Mở lại (trước đó: ' . (self::DECISION_LABELS[$h['decision']] ?? $h['decision']) . ')'
                : (self::DECISION_LABELS[$h['decision']] ?? $h['decision']);
            $rows[] = [$h['at'], $h['by'], $act, '', $this->safeText($h['note'])];
        }

        return $rows;
    }

    private function section(array &$rows, string $section, string $title, callable $summary): void
    {
        $items = array_filter($this->items, fn ($i) => $i['section'] === $section);
        if (! $items) {
            return;
        }
        $count = ['total' => count($items), 'pending' => 0, 'passed' => 0, 'failed' => 0, 'not_applicable' => 0, 'agreed' => 0, 'disagreed' => 0, 'discuss' => 0];
        foreach ($items as $code => $i) {
            $count[$this->results[$code]->status ?? 'pending']++;
        }
        $count['done'] = $count['total'] - $count['pending'];

        $rows[] = [];
        $this->boldRows[] = count($rows) + 1;
        $rows[] = [$title];
        $rows[] = [$summary($count)];
        $this->boldRows[] = count($rows) + 1;
        $rows[] = self::HEADER;
        foreach ($items as $code => $i) {
            $r = $this->results[$code] ?? null;
            $rows[] = [$code, $i['group'], $i['title'], self::STATUS_LABELS[$r->status ?? 'pending'] ?? $r->status,
                $this->safeText($r?->comment), $this->safeText($r?->document_refs), $r?->checker?->name, Svc::fmt($r?->checked_at)];
        }
    }

    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 28, 'C' => 50, 'D' => 24, 'E' => 50, 'F' => 24, 'G' => 22, 'H' => 18];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('A1:H' . $sheet->getHighestRow())->getAlignment()->setWrapText(true)->setVertical('top');
        $styles = [1 => ['font' => ['bold' => true, 'size' => 13]]];
        foreach ($this->boldRows as $r) {
            $styles[$r] = ['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'D9E1F2']]];
        }

        return $styles;
    }

    public function title(): string
    {
        return 'Ket qua nghiem thu';
    }
}

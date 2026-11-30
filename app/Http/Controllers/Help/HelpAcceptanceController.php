<?php

namespace App\Http\Controllers\Help;

use App\Exports\Help\HelpAcceptanceExport;
use App\Http\Controllers\Controller;
use App\Models\HelpAcceptanceApproval as Approval;
use App\Models\HelpAcceptanceResult as Result;
use App\Services\Help\HelpAcceptanceService;
use App\Services\Help\HelpGuideRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/** Nghiệm thu trực tuyến: ghi nhận kết quả, phê duyệt, xuất Excel. Không xác nhận/thay đổi chứng từ nghiệp vụ. */
class HelpAcceptanceController extends Controller
{
    public function __construct(private HelpGuideRepository $guides, private HelpAcceptanceService $acceptance) {}

    public function record(Request $request, string $guide, string $code): RedirectResponse
    {
        $items = $this->checklist($request, $guide);
        abort_unless(isset($items[$code]), 404);
        $section = $items[$code]['section'];
        $data = $request->validate([
            'status' => 'required|in:' . implode(',', Result::statusesFor($section)),
            'comment' => 'nullable|required_if:status,' . implode(',', Result::COMMENT_REQUIRED) . '|string|max:2000',
            'document_refs' => 'nullable|string|max:255',
        ], ['comment.required_if' => 'Ghi rõ lý do / ý kiến cho lựa chọn này.']);
        $this->acceptance->record($guide, $code, $section, $data, $request->user()->id);

        return back()->with('success', "Đã lưu kết quả {$code}.");
    }

    /** Phê duyệt chỉ xét phần nghiệm thu chức năng. Ý kiến V7-B không ảnh hưởng. */
    public function approve(Request $request, string $guide): RedirectResponse
    {
        $items = $this->checklist($request, $guide);
        abort_unless($this->acceptance->canApprove($request->user()), 403, 'Tài khoản chưa được cấp quyền phê duyệt nghiệm thu.');
        $data = $request->validate([
            'decision' => 'required|in:' . implode(',', Approval::DECISIONS),
            'note' => 'nullable|string|max:2000',
        ]);
        $this->acceptance->approve($guide, $this->guides->codes($items, HelpGuideRepository::FUNCTIONAL),
            $data['decision'], $data['note'] ?? null, $request->user()->id);

        return back()->with('success', 'Đã lưu quyết định nghiệm thu.');
    }

    public function reopen(Request $request, string $guide): RedirectResponse
    {
        $this->checklist($request, $guide);
        abort_unless($this->acceptance->canApprove($request->user()), 403, 'Tài khoản chưa được cấp quyền phê duyệt nghiệm thu.');
        $data = $request->validate(['reason' => 'required|string|max:2000'], ['reason.required' => 'Ghi rõ lý do mở lại nghiệm thu.']);
        $this->acceptance->reopen($guide, $data['reason'], $request->user()->id);

        return back()->with('success', 'Đã mở lại nghiệm thu.');
    }

    public function export(Request $request, string $guide)
    {
        $items = $this->checklist($request, $guide);

        return Excel::download(
            new HelpAcceptanceExport($this->guides->meta($guide)['title'], $items, $this->acceptance->results($guide),
                $this->acceptance->approval($guide), $this->acceptance->history($guide)),
            'ket-qua-nghiem-thu-' . $guide . '-' . now()->format('Ymd-His') . '.xlsx'
        );
    }

    /** Guide phải có nghiệm thu, người dùng có quyền xem guide và hồ sơ nghiệm thu, và đã có nội dung. */
    private function checklist(Request $request, string $guide): array
    {
        $meta = HelpGuideController::authorizeGuide($request, $guide);
        abort_unless(($meta['acceptance'] ?? false) && $request->user()->can('help.acceptance.view'), 404);
        $items = $this->guides->checklist($this->guides->content($guide));
        abort_if($items === [], 404, 'Chưa có nội dung nghiệm thu.');

        return $items;
    }
}

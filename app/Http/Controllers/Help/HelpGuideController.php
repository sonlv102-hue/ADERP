<?php

namespace App\Http\Controllers\Help;

use App\Http\Controllers\Controller;
use App\Models\HelpAcceptanceResult as Result;
use App\Services\Help\HelpAcceptanceService;
use App\Services\Help\HelpGuideRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Hướng dẫn sử dụng: danh sách, nội dung + bảng nghiệm thu, tải tài liệu riêng tư. Chỉ đọc dữ liệu nghiệp vụ. */
class HelpGuideController extends Controller
{
    public function __construct(private HelpGuideRepository $guides, private HelpAcceptanceService $acceptance) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $list = [];
        foreach ($this->guides->visibleFor($user) as $key => $g) {
            $progress = null;
            if (($g['acceptance'] ?? false) && $user->can('help.acceptance.view')) {
                $codes = $this->guides->codes($this->guides->checklist($this->guides->content($key)), HelpGuideRepository::FUNCTIONAL);
                $progress = $this->acceptance->progress($codes, $this->acceptance->results($key));
            }
            $list[] = ['key' => $key, 'title' => $g['title'], 'module' => $g['module'] ?? null, 'progress' => $progress,
                'decision' => $this->acceptance->approval($key)?->decision];
        }

        return Inertia::render('Help/Index', ['guides' => $list]);
    }

    public function show(Request $request, string $guide): Response
    {
        $meta = self::authorizeGuide($request, $guide);
        $user = $request->user();
        $content = $this->guides->content($guide);
        $hasAcceptance = ($meta['acceptance'] ?? false) && $user->can('help.acceptance.view');

        return Inertia::render('Help/Show', [
            'guide' => ['key' => $guide, 'title' => $meta['title'], 'module' => $meta['module'] ?? null],
            'content' => $content ? $this->guides->withLinks($content, $user) : null,
            'acceptance' => $hasAcceptance && $content ? $this->acceptancePayload($guide, $content) : null,
            'files' => $user->can('help.documents.download') ? collect($meta['files'] ?? [])->map(fn ($f, $k) => [
                'key' => $k, 'label' => $f['label'], 'name' => $f['name'], 'available' => Storage::disk('local')->exists($f['path']),
            ])->values() : [],
            'can' => [
                'record' => $user->can('help.acceptance.record'), 'approve' => $hasAcceptance && $this->acceptance->canApprove($user),
                'export' => $hasAcceptance, 'download' => $user->can('help.documents.download'),
            ],
        ]);
    }

    public function download(Request $request, string $guide, string $file): StreamedResponse
    {
        $meta = self::authorizeGuide($request, $guide);
        $f = $meta['files'][$file] ?? abort(404);
        abort_unless(Storage::disk('local')->exists($f['path']), 404, 'Tài liệu chưa được đặt trên máy chủ.');

        return Storage::disk('local')->download($f['path'], $f['name']);
    }

    /** Kiểm tra guide tồn tại + quyền xem; trả meta. */
    public static function authorizeGuide(Request $request, string $guide): array
    {
        $meta = app(HelpGuideRepository::class)->meta($guide);
        abort_unless($request->user()->can($meta['permission'] ?? 'help.view'), 403);

        return $meta;
    }

    /** functional = nghiệm thu chức năng (tính phê duyệt); opinion = ý kiến V7-B (độc lập, không khóa). */
    private function acceptancePayload(string $guide, array $content): array
    {
        $items = $this->guides->checklist($content);
        $results = $this->acceptance->results($guide);
        $approval = $this->acceptance->approval($guide);
        $sections = [];
        foreach ([HelpGuideRepository::FUNCTIONAL, HelpGuideRepository::OPINION] as $sec) {
            $statuses = Result::statusesFor($sec);
            $groups = [];
            foreach (array_filter($items, fn ($i) => $i['section'] === $sec) as $code => $i) {
                $r = $results[$code] ?? null;
                $groups[$i['group']]['title'] = $i['group'];
                $groups[$i['group']]['items'][] = $i + ['status' => $r->status ?? 'pending', 'comment' => $r?->comment,
                    'document_refs' => $r?->document_refs, 'checked_by' => $r?->checker?->name, 'checked_at' => HelpAcceptanceService::fmt($r?->checked_at)];
            }
            foreach ($groups as &$g) {
                $g['progress'] = $this->acceptance->progress(array_column($g['items'], 'code'), $results, $statuses);
            }
            unset($g);
            $sections[$sec] = ['groups' => array_values($groups), 'statuses' => $statuses,
                'progress' => $this->acceptance->progress($this->guides->codes($items, $sec), $results, $statuses)];
        }

        return [
            'functional' => $sections[HelpGuideRepository::FUNCTIONAL],
            'opinion' => $sections[HelpGuideRepository::OPINION]['progress']['total'] ? $sections[HelpGuideRepository::OPINION]
                + ['description' => $content['decisions']['description'] ?? null] : null,
            'approval' => $approval ? ['decision' => $approval->decision, 'note' => $approval->note,
                'by' => $approval->decider?->name, 'at' => HelpAcceptanceService::fmt($approval->decided_at)] : null,
            'history' => $this->acceptance->history($guide),
            'locked' => $this->acceptance->isLocked($guide),
        ];
    }
}

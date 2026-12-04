<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\ProjectStatus;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseInvoiceType;
use App\Http\Controllers\Controller;
use App\Models\AccountCode;
use App\Models\Fund;
use App\Models\Project;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockEntry;
use App\Models\JournalEntry;
use App\Enums\StockEntryStatus;
use App\Services\PurchaseInvoiceService;
use App\Services\SupplierAdvanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseInvoiceController extends Controller
{
    public function __construct(
        private PurchaseInvoiceService $service,
        private SupplierAdvanceService $advanceService,
    ) {}

    public function index(): Response
    {
        $search = request('search');
        $status = request('status');

        return Inertia::render('Purchasing/PurchaseInvoices/Index', [
            'invoices' => PurchaseInvoice::with(['supplier', 'purchaseOrder', 'creator', 'payments.creator'])
                ->when($search, fn ($q) => $q->where(fn ($q2) =>
                    $q2->where('code', 'ilike', "%{$search}%")
                       ->orWhere('invoice_number', 'ilike', "%{$search}%")
                       ->orWhereHas('supplier', fn ($s) => $s->where('name', 'ilike', "%{$search}%"))
                ))
                ->when($status, fn ($q) => $q->where('status', $status))
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn ($inv) => [
                    'id'             => $inv->id,
                    'code'           => $inv->code,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date'   => $inv->invoice_date?->format('d/m/Y'),
                    'due_date'       => $inv->due_date?->format('d/m/Y'),
                    'status'         => $inv->status->value,
                    'status_label'   => $inv->status->label(),
                    'status_color'   => $inv->status->color(),
                    'supplier'       => $inv->supplier->name,
                    'supplier_id'    => $inv->supplier_id,
                    'purchase_order' => $inv->purchaseOrder?->code,
                    'total'          => $inv->total,
                    'paid_amount'    => $inv->paid_amount,
                    'remaining'      => $inv->remaining,
                    'creator'        => $inv->creator->name,
                    'payments'       => $inv->payments->map(fn ($p) => [
                        'id'           => $p->id,
                        'amount'       => (float) $p->amount,
                        'payment_date' => $p->payment_date->format('d/m/Y'),
                        'method_label' => match($p->method) {
                            'cash'          => 'Tiền mặt',
                            'bank_transfer' => 'Chuyển khoản',
                            default         => 'Khác',
                        },
                        'reference'    => $p->reference,
                        'creator'      => $p->creator->name,
                        'status'       => $p->status,
                    ]),
                ]),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Purchasing/PurchaseInvoices/Form', [
            'nextCode'        => PurchaseInvoice::generateCode(),
            'projects'        => $this->projectList(),
            'creditAccounts'  => $this->creditAccountList(),
            'purchaseOrders'  => PurchaseOrder::with(['supplier', 'items'])
                ->whereIn('status', ['sent', 'received'])
                ->orderByDesc('id')
                ->get()
                ->map(fn ($po) => [
                    'id'          => $po->id,
                    'code'        => $po->code,
                    'supplier_id' => $po->supplier_id,
                    'supplier'    => $po->supplier->name,
                    // unit_price chưa gồm VAT — cộng thêm vat_rate của từng dòng PO để ra tax/total
                    'subtotal'    => $po->items->sum(fn ($i) => $i->quantity * $i->unit_price),
                    'tax_amount'  => $po->items->sum(fn ($i) =>
                        $i->quantity * $i->unit_price * (($i->vat_rate ?? 0) / 100)
                    ),
                    'default_invoice_type' => $this->detectInvoiceType($po->items),
                ]),
            'selectedOrderId'  => $request->input('purchase_order_id'),
            'expenseAccounts'  => $this->expenseAccountList(),
            'invoiceTypes'     => $this->invoiceTypeList(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code'                 => ['required', 'string', 'unique:purchase_invoices,code'],
            'purchase_order_id'    => ['nullable', 'exists:purchase_orders,id'],
            'project_id'           => ['nullable', 'exists:projects,id'],
            'supplier_id'          => ['required', 'exists:suppliers,id'],
            'invoice_number'       => ['nullable', 'string', 'max:100'],
            'invoice_date'         => ['nullable', 'date'],
            'supplier_tax_code'    => ['nullable', 'string', 'max:50'],
            'subtotal'             => ['required', 'numeric', 'min:0'],
            'tax_amount'           => ['required', 'numeric', 'min:0'],
            'total'                => ['required', 'numeric', 'min:0'],
            'due_date'             => ['nullable', 'date'],
            'notes'                => ['nullable', 'string'],
            'expense_account_code' => ['nullable', 'string', 'max:20'],
            'invoice_type'         => ['nullable', 'string', 'in:' . implode(',', array_column(PurchaseInvoiceType::cases(), 'value'))],
            'subcontract_id'            => ['nullable', 'exists:project_subcontracts,id'],
            'subcontract_acceptance_id' => ['nullable', 'exists:project_subcontract_acceptances,id'],
            'cost_group'                => ['nullable', 'in:subcontractor,labor,equipment,transport,other'],
            'items'                             => ['nullable', 'array'],
            'items.*.id'                        => ['nullable', 'integer'],
            'items.*.description'               => ['nullable', 'string', 'max:255'],
            'items.*.account_code'              => ['required_with:items', 'string', 'max:20', 'exists:account_codes,code'],
            'items.*.credit_account_code'       => ['nullable', 'string', 'max:20', 'exists:account_codes,code'],
            'items.*.project_id'                => ['nullable', 'exists:projects,id'],
            'items.*.amount'                    => ['required_with:items', 'numeric', 'min:0'],
            'items.*.vat_rate'                  => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_amount'                => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->validateItemProjectLinks($data['items'] ?? []);
        $data = $this->normalizeAmounts($data);

        if (!empty($data['subcontract_id']) && !empty($data['invoice_number'])) {
            $duplicateAcceptance = \App\Models\ProjectSubcontractAcceptance::where('subcontract_id', $data['subcontract_id'])
                ->where('invoice_no', $data['invoice_number'])
                ->where('status', 'posted')
                ->exists();

            if ($duplicateAcceptance) {
                return back()->withErrors(['invoice_number' => "Hóa đơn số {$data['invoice_number']} đã được nhập ở Nghiệm thu hợp đồng khoán. Không nhập trùng."])->withInput();
            }
        }

        $invoice = DB::transaction(function () use ($data) {
            $inv = PurchaseInvoice::create([
                ...\Arr::except($data, ['items']),
                'paid_amount' => 0,
                'status'      => PurchaseInvoiceStatus::Pending,
                'created_by'  => auth()->id(),
            ]);

            $this->syncItems($inv, $data['items'] ?? []);

            return $inv;
        });

        return redirect()->route('purchasing.purchase-invoices.show', $invoice)
            ->with('success', 'Đã tạo hóa đơn đầu vào.');
    }

    public function show(PurchaseInvoice $purchaseInvoice): Response
    {
        $purchaseInvoice->load([
            'supplier', 'purchaseOrder.items.product', 'purchaseOrder.project',
            'project', 'items.project', 'creator',
            'payments.creator', 'attachments.creator',
            'activeAdvanceAllocations.advance', 'activeAdvanceAllocations.creator',
        ]);

        $pj = \App\Models\AccountingPostingJob::where('source_type', 'purchase_invoice')
            ->where('source_id', $purchaseInvoice->id)
            ->where('posting_type', 'ap')
            ->first();

        // Phân loại: goods nếu PO có items hàng hóa/NVL/CCDC (không phải service/fixed_asset)
        $isGoodsPurchase = $this->service->isGoodsPurchase($purchaseInvoice);

        // Bút toán Dr1561/Dr1331/Cr3311 của hóa đơn hàng hóa được tạo khi StockEntry (NK-) confirm,
        // không qua AccountingPostingJob — cần tra riêng để banner không báo "chưa xác nhận" khi đã xong.
        $goodsStockEntry = $purchaseInvoice->purchase_order_id
            ? StockEntry::where('purchase_order_id', $purchaseInvoice->purchase_order_id)
                ->where('status', StockEntryStatus::Confirmed)
                ->first()
            : null;
        $goodsJournalEntry = $goodsStockEntry
            ? JournalEntry::where('reference_type', 'stock_entry')->where('reference_id', $goodsStockEntry->id)->first()
            : null;

        // PO items để hiển thị loại dòng hàng
        $poItems = $purchaseInvoice->purchaseOrder?->items->map(fn ($item) => [
            'id'         => $item->id,
            'product'    => $item->product?->name ?? '—',
            'product_id' => $item->product_id,
            'quantity'   => $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'vat_rate'   => (float) $item->vat_rate,
            'line_type'  => $item->line_type ?? 'goods',
        ]) ?? collect();

        return Inertia::render('Purchasing/PurchaseInvoices/Show', [
            'invoice' => [
                'id'                => $purchaseInvoice->id,
                'code'              => $purchaseInvoice->code,
                'invoice_number'    => $purchaseInvoice->invoice_number,
                'invoice_date'      => $purchaseInvoice->invoice_date?->format('d/m/Y'),
                'due_date'          => $purchaseInvoice->due_date?->format('d/m/Y'),
                'supplier_tax_code' => $purchaseInvoice->supplier_tax_code,
                'status'            => $purchaseInvoice->status->value,
                'status_label'      => $purchaseInvoice->status->label(),
                'status_color'      => $purchaseInvoice->status->color(),
                'supplier'          => $purchaseInvoice->supplier->name,
                'purchase_order_id' => $purchaseInvoice->purchase_order_id,
                'purchase_order'    => $purchaseInvoice->purchaseOrder?->code,
                // Dự án gắn trực tiếp lên hóa đơn (ưu tiên) hoặc qua PO
                'project'           => ($purchaseInvoice->project ?? $purchaseInvoice->purchaseOrder?->project)
                    ? (function ($pj) { return ['id' => $pj->id, 'code' => $pj->code, 'name' => $pj->name]; })($purchaseInvoice->project ?? $purchaseInvoice->purchaseOrder->project)
                    : null,
                'items'             => $purchaseInvoice->items->map(fn ($item) => [
                    'id'                  => $item->id,
                    'description'         => $item->description,
                    'account_code'        => $item->account_code,
                    'credit_account_code' => $item->credit_account_code,
                    'project_id'          => $item->project_id,
                    'project'             => $item->project ? ['id' => $item->project->id, 'code' => $item->project->code, 'name' => $item->project->name] : null,
                    'amount'              => (float) $item->amount,
                    'vat_rate'            => (float) $item->vat_rate,
                    'tax_amount'          => (float) $item->tax_amount,
                ]),
                'subtotal'          => $purchaseInvoice->subtotal,
                'tax_amount'        => $purchaseInvoice->tax_amount,
                'total'             => $purchaseInvoice->total,
                'paid_amount'              => $purchaseInvoice->paid_amount,
                'advance_allocated_amount' => $purchaseInvoice->advance_allocated_amount,
                'remaining'                => $purchaseInvoice->remaining,
                'notes'                => $purchaseInvoice->notes,
                'expense_account_code' => $purchaseInvoice->expense_account_code,
                'invoice_type'         => $purchaseInvoice->invoice_type?->value,
                'invoice_type_label'   => $purchaseInvoice->invoice_type?->label(),
                'attachments' => $purchaseInvoice->attachments->map(fn ($a) => [
                    'id'        => $a->id,
                    'file_name' => $a->file_name,
                    'file_url'  => Storage::disk('public')->url($a->file_path),
                    'file_size' => $a->file_size,
                    'mime_type' => $a->mime_type,
                    'created_by'=> $a->creator->name,
                ]),
                'creator'           => $purchaseInvoice->creator->name,
                'payments'          => $purchaseInvoice->payments->map(fn ($p) => [
                    'id'           => $p->id,
                    'amount'       => (float) $p->amount,
                    'payment_date' => $p->payment_date->format('d/m/Y'),
                    'method'       => $p->method,
                    'method_label' => match($p->method) {
                        'cash'          => 'Tiền mặt',
                        'bank_transfer' => 'Chuyển khoản',
                        default         => 'Khác',
                    },
                    'reference'   => $p->reference,
                    'notes'       => $p->notes,
                    'creator'     => $p->creator->name,
                    'status'      => $p->status,
                    'void_reason' => $p->void_reason,
                    'voided_at'   => $p->voided_at?->format('d/m/Y H:i'),
                ]),
                'transitions'         => array_values(array_filter($this->allowedTransitions($purchaseInvoice->status),
                    fn ($t) => $this->canTransitionTo(auth()->user(), PurchaseInvoiceStatus::from($t['value'])))),
                'is_goods_purchase'   => $isGoodsPurchase,
                // Giữ is_service_purchase cho backwards-compat (= !isGoods khi có PO)
                'is_service_purchase' => !$isGoodsPurchase && $purchaseInvoice->purchase_order_id !== null,
                // Bút toán hàng hóa (Dr1561/Dr1331/Cr3311) đã tạo khi NK- confirm — banner hướng dẫn không nên hiện lại
                'goods_journal_entry' => $goodsJournalEntry ? [
                    'code'   => $goodsJournalEntry->code,
                    'status' => $goodsJournalEntry->status,
                ] : null,
                'po_items'             => $poItems,
                'advance_allocations'  => $purchaseInvoice->activeAdvanceAllocations->map(fn ($a) => [
                    'id'               => $a->id,
                    'allocation_date'  => $a->allocation_date->format('d/m/Y'),
                    'allocated_amount' => (float) $a->allocated_amount,
                    'reason'           => $a->reason,
                    'creator'          => $a->creator->name,
                    'advance_ref'      => $a->advance->reference_no ?? ('ADV-' . $a->opening_advance_id),
                ]),
                'posting_job'         => $pj ? [
                    'status'        => $pj->status->value,
                    'status_label'  => $pj->status->label(),
                    'error_message' => $pj->error_message,
                    'job_id'        => $pj->id,
                ] : null,
            ],
            'available_advances' => (function () use ($purchaseInvoice) {
                $contractId = null;
                if ($purchaseInvoice->purchase_order_id) {
                    $contract = \App\Models\PurchaseContract::where('purchase_order_id', $purchaseInvoice->purchase_order_id)->first();
                    if ($contract) {
                        $contractId = $contract->id;
                    }
                }
                return $this->advanceService
                    ->getAvailable($purchaseInvoice->supplier_id, $purchaseInvoice->purchase_order_id, $contractId)
                    ->map(fn ($adv) => [
                        'id'               => $adv->id,
                        'reference_no'     => $adv->reference_no,
                        'opening_date'     => $adv->opening_date->format('d/m/Y'),
                        'amount'           => (float) $adv->amount,
                        'remaining_amount' => (float) $adv->remaining_amount,
                        'fiscal_year'      => $adv->fiscal_year,
                        'advance_type'     => $adv->advance_type,
                        'type_label'       => $adv->typeLabel(),
                        'account_code'     => $adv->account_code,
                        'status'           => $adv->status,
                        'status_label'     => $adv->statusLabel(),
                    ]);
            })(),
            'funds' => Fund::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'type']),
        ]);
    }

    public function updateItemLineType(Request $request, PurchaseInvoice $purchaseInvoice, \App\Models\PurchaseOrderItem $item): \Illuminate\Http\JsonResponse
    {
        // Verify item belongs to this invoice's PO
        if ($item->purchase_order_id !== $purchaseInvoice->purchase_order_id) {
            abort(403, 'Item không thuộc đơn mua hàng của hóa đơn này.');
        }

        $data = $request->validate([
            'line_type' => ['required', 'in:goods,material,tool,service,fixed_asset'],
        ]);

        $item->update(['line_type' => $data['line_type']]);

        return response()->json(['ok' => true, 'line_type' => $item->line_type]);
    }

    public function edit(PurchaseInvoice $purchaseInvoice): Response
    {
        $purchaseInvoice->load(['supplier', 'items.project']);

        return Inertia::render('Purchasing/PurchaseInvoices/Form', [
            'invoice'             => array_merge($purchaseInvoice->toArray(), [
                'items' => $purchaseInvoice->items->map(fn ($item) => [
                    'id'                  => $item->id,
                    'description'         => $item->description,
                    'account_code'        => $item->account_code,
                    'credit_account_code' => $item->credit_account_code,
                    'project_id'          => $item->project_id,
                    'project_name'        => $item->project ? "{$item->project->code} — {$item->project->name}" : null,
                    'amount'              => (float) $item->amount,
                    'vat_rate'            => (float) $item->vat_rate,
                    'tax_amount'          => (float) $item->tax_amount,
                    'sort_order'          => $item->sort_order,
                ])->toArray(),
            ]),
            'initialSupplierName' => $purchaseInvoice->supplier?->name ?? '',
            'initialSupplierCode' => $purchaseInvoice->supplier?->code ?? '',
            'projects'        => $this->projectList(),
            'creditAccounts'  => $this->creditAccountList(),
            'purchaseOrders' => PurchaseOrder::with(['supplier', 'items'])
                ->where(fn ($q) => $q->whereIn('status', ['sent', 'received'])
                    ->orWhere('id', $purchaseInvoice->purchase_order_id))
                ->orderByDesc('id')
                ->get()
                ->map(fn ($po) => [
                    'id'                   => $po->id,
                    'code'                 => $po->code,
                    'supplier_id'          => $po->supplier_id,
                    'supplier'             => $po->supplier->name,
                    'default_invoice_type' => $this->detectInvoiceType($po->items),
                ]),
            'expenseAccounts' => $this->expenseAccountList(),
            'invoiceTypes'    => $this->invoiceTypeList(),
        ]);
    }

    public function update(Request $request, PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        $data = $request->validate([
            'project_id'           => ['nullable', 'exists:projects,id'],
            'invoice_number'       => ['nullable', 'string', 'max:100'],
            'invoice_date'         => ['nullable', 'date'],
            'supplier_tax_code'    => ['nullable', 'string', 'max:50'],
            'subtotal'             => ['required', 'numeric', 'min:0'],
            'tax_amount'           => ['required', 'numeric', 'min:0'],
            'total'                => ['required', 'numeric', 'min:0'],
            'due_date'             => ['nullable', 'date'],
            'notes'                => ['nullable', 'string'],
            'expense_account_code' => ['nullable', 'string', 'max:20'],
            'invoice_type'         => ['nullable', 'string', 'in:' . implode(',', array_column(PurchaseInvoiceType::cases(), 'value'))],
            'items'                             => ['nullable', 'array'],
            'items.*.id'                        => ['nullable', 'integer'],
            'items.*.description'               => ['nullable', 'string', 'max:255'],
            'items.*.account_code'              => ['required_with:items', 'string', 'max:20', 'exists:account_codes,code'],
            'items.*.credit_account_code'       => ['nullable', 'string', 'max:20', 'exists:account_codes,code'],
            'items.*.project_id'                => ['nullable', 'exists:projects,id'],
            'items.*.amount'                    => ['required_with:items', 'numeric', 'min:0'],
            'items.*.vat_rate'                  => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_amount'                => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->validateItemProjectLinks($data['items'] ?? []);
        $data = $this->normalizeAmounts($data);

        try {
            DB::transaction(function () use ($purchaseInvoice, $data) {
                $before = $this->journalFingerprint($purchaseInvoice);
                $original = clone $purchaseInvoice;
                $purchaseInvoice->update(Arr::except($data, ['items']));
                $this->syncItems($purchaseInvoice, $data['items'] ?? []);
                // Số tiền/TK/dự án/ngày đổi trên hóa đơn đã hợp lệ → bút toán phải đổi theo (không để sổ cái lệch hóa đơn)
                if ($before !== $this->journalFingerprint($purchaseInvoice->fresh())) {
                    $this->service->resyncJournalAfterEdit($purchaseInvoice->fresh(), $original);
                }
            });
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('purchasing.purchase-invoices.show', $purchaseInvoice)
            ->with('success', 'Đã cập nhật hóa đơn.');
    }

    public function uploadAttachment(Request $request, PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480']]);

        if ($purchaseInvoice->file_path) {
            Storage::disk('public')->delete($purchaseInvoice->file_path);
        }

        $file = $request->file('file');
        $path = $file->store('attachments/purchase-invoices', 'public');
        $purchaseInvoice->update(['file_path' => $path, 'file_name' => $file->getClientOriginalName()]);

        return back()->with('success', 'Đã đính kèm file hóa đơn.');
    }

    public function deleteAttachment(PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        if ($purchaseInvoice->file_path) {
            Storage::disk('public')->delete($purchaseInvoice->file_path);
            $purchaseInvoice->update(['file_path' => null, 'file_name' => null]);
        }

        return back()->with('success', 'Đã xóa file đính kèm.');
    }

    public function destroy(PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        $deletableStatuses = [PurchaseInvoiceStatus::Cancelled, PurchaseInvoiceStatus::Valid];
        if (!in_array($purchaseInvoice->status, $deletableStatuses)) {
            return back()->with('error', 'Chỉ có thể xóa hóa đơn đã hủy hoặc chưa thanh toán. Thu hồi thanh toán trước nếu hóa đơn đã thanh toán.');
        }

        if ($purchaseInvoice->amountPaid() > 0) {
            return back()->with('error', 'Hóa đơn còn thanh toán chưa thu hồi. Vui lòng thu hồi toàn bộ thanh toán trước khi xóa.');
        }

        $attachments = $purchaseInvoice->attachments;
        try {
            DB::transaction(function () use ($purchaseInvoice, $attachments) {
                // Đảo JE dịch vụ (nếu có) trước khi xóa — kỳ khóa thì rollback toàn bộ
                $this->service->cleanupJeForDelete($purchaseInvoice);
                $attachments->each->delete();
                $purchaseInvoice->payments()->delete(); // xóa cả voided records
                $purchaseInvoice->delete();
            });
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        // Xóa file sau khi DB đã commit (file không hoàn tác được)
        foreach ($attachments as $att) {
            Storage::disk('public')->delete($att->file_path);
        }

        return redirect()->route('purchasing.purchase-invoices.index')
            ->with('success', 'Đã xóa hóa đơn đầu vào.');
    }

    public function recallPayments(Request $request, PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        $this->authorize('purchasing.approve');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        try {
            $count = $this->service->recallPayments($purchaseInvoice, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Đã thu hồi {$count} khoản thanh toán của hóa đơn {$purchaseInvoice->code}. Hóa đơn chuyển về trạng thái Hợp lệ.");
    }

    public function transition(Request $request, PurchaseInvoice $purchaseInvoice): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string'],
        ]);

        $target = PurchaseInvoiceStatus::tryFrom($data['status']);
        if ($target === null) {
            return back()->with('error', 'Trạng thái không hợp lệ.');
        }
        // Quyền xem mua hàng KHÔNG đủ để đổi trạng thái: Hợp lệ = ghi sổ, Hủy = hủy, bước kiểm tra = sửa/ghi sổ
        abort_unless($this->canTransitionTo($request->user(), $target), 403, 'Bạn không có quyền chuyển hóa đơn sang trạng thái này.');

        try {
            $newStatus = $target;
            $this->service->transition($purchaseInvoice, $newStatus);
        } catch (\ValueError $e) {
            return back()->with('error', 'Trạng thái không hợp lệ.');
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Đã cập nhật trạng thái hóa đơn.');
    }

    /**
     * Validate: dòng chi phí TK bắt đầu bằng 154 phải có project_id.
     */
    private function validateItemProjectLinks(array $items): void
    {
        foreach ($items as $index => $item) {
            $code = $item['account_code'] ?? '';
            if (str_starts_with((string) $code, '154') && empty($item['project_id'])) {
                throw ValidationException::withMessages([
                    "items.{$index}.project_id" => 'Dòng chi phí hạch toán vào TK 154 phải gắn với dự án.',
                ]);
            }
        }
    }

    /**
     * Các trường quyết định bút toán hóa đơn mua (header + dòng).
     */
    private function journalFingerprint(PurchaseInvoice $invoice): string
    {
        $items = $invoice->items()->orderBy('sort_order')->get(['id', 'account_code', 'credit_account_code', 'project_id', 'amount', 'tax_amount'])
            ->map(fn ($i) => [$i->id, $i->account_code, $i->credit_account_code, $i->project_id, (int) round((float) $i->amount), (int) round((float) $i->tax_amount)])->all();

        return json_encode([(int) round((float) $invoice->subtotal), (int) round((float) $invoice->tax_amount), (int) round((float) $invoice->total),
            $invoice->expense_account_code, $invoice->invoice_type?->value, $invoice->project_id,
            $invoice->invoice_date?->format('Y-m-d'), $items]);
    }

    /**
     * Đồng bộ dòng theo ID (không theo vị trí): dòng có id → cập nhật đúng dòng đó (phải thuộc hóa đơn này),
     * dòng không id → tạo mới, dòng cũ không còn gửi lên → xóa. Dòng đang liên kết vật tư dự án → chặn xóa,
     * không để liên kết âm thầm trỏ sang dòng khác.
     */
    private function syncItems(PurchaseInvoice $invoice, array $items): void
    {
        $existing = $invoice->items()->get()->keyBy('id');
        $keptIds = [];

        foreach (array_values($items) as $index => $item) {
            $attrs = [
                'description'         => $item['description'] ?? null,
                'account_code'        => $item['account_code'],
                'credit_account_code' => $item['credit_account_code'] ?? null,
                'project_id'          => $item['project_id'] ?? null,
                'amount'              => $item['amount'] ?? 0,
                'vat_rate'            => $item['vat_rate'] ?? 0,
                'tax_amount'          => $item['tax_amount'] ?? 0,
                'sort_order'          => $index,
            ];
            $id = isset($item['id']) ? (int) $item['id'] : null;
            if ($id === null) {
                $invoice->items()->create($attrs);
                continue;
            }
            if (! $existing->has($id) || in_array($id, $keptIds, true)) {
                throw ValidationException::withMessages(["items.{$index}.id" => 'Dòng chi tiết không thuộc hóa đơn này hoặc bị gửi trùng. Tải lại trang rồi sửa lại.']);
            }
            $this->guardLinkedLineDimensions($existing[$id], $attrs, $index);
            $existing[$id]->update($attrs);
            $keptIds[] = $id;
        }

        $removedIds = $existing->keys()->diff($keptIds)->values();
        if ($removedIds->isEmpty()) {
            return;
        }
        $linked = \App\Models\ProjectDirectMaterial::whereIn('purchase_invoice_item_id', $removedIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))->first();
        if ($linked) {
            $line = $existing[$linked->purchase_invoice_item_id];
            throw ValidationException::withMessages(['items' => "Dòng \"" . ($line->description ?: "#{$line->id}") . "\" đang liên kết vật tư dự án \"{$linked->product_name}\" — hủy hoặc bỏ liên kết vật tư trước khi xóa dòng này."]);
        }
        $invoice->items()->whereKey($removedIds)->delete();
    }

    /**
     * Dòng đang liên kết vật tư dự án (chưa hủy): không cho đổi dự án hoặc đổi TK Nợ ra khỏi 154 —
     * nếu không, bút toán/WIP chuyển đi còn vật tư vẫn nằm ở dự án cũ.
     */
    private function guardLinkedLineDimensions(\App\Models\PurchaseInvoiceItem $line, array $attrs, int $index): void
    {
        $projectChanged = (int) ($line->project_id ?? 0) !== (int) ($attrs['project_id'] ?? 0);
        $leaves154 = str_starts_with((string) $line->account_code, '154') && ! str_starts_with((string) $attrs['account_code'], '154');
        if (! $projectChanged && ! $leaves154) {
            return;
        }
        $linked = \App\Models\ProjectDirectMaterial::where('purchase_invoice_item_id', $line->id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))->first();
        if ($linked) {
            $field = $projectChanged ? "items.{$index}.project_id" : "items.{$index}.account_code";
            throw ValidationException::withMessages([$field => "Dòng \"" . ($line->description ?: "#{$line->id}") . "\" đang liên kết vật tư dự án \"{$linked->product_name}\" — hủy hoặc bỏ liên kết vật tư trước khi đổi dự án/TK của dòng này."]);
        }
    }

    /**
     * Số tiền hóa đơn phải khớp số bút toán sẽ ghi (bút toán làm tròn từng khoản về đồng):
     * - Có dòng chi tiết: tiền hàng/VAT = tổng các dòng; Tổng = tiền hàng + VAT.
     * - Nhập tổng tiền: Tổng = tiền hàng + VAT.
     * Lệch quá 1đ → từ chối; lệch do làm tròn (≤ 1đ) → chuẩn hóa theo số bút toán.
     */
    private function normalizeAmounts(array $data): array
    {
        $items = $data['items'] ?? [];
        $subtotal = (int) round((float) $data['subtotal']);
        $tax      = (int) round((float) $data['tax_amount']);
        if (! empty($items)) {
            $lineSubtotal = array_sum(array_map(fn ($i) => (int) round((float) ($i['amount'] ?? 0)), $items));
            $lineTax      = array_sum(array_map(fn ($i) => (int) round((float) ($i['tax_amount'] ?? 0)), $items));
            $rawSubtotal  = array_sum(array_map(fn ($i) => (float) ($i['amount'] ?? 0), $items));
            $rawTax       = array_sum(array_map(fn ($i) => (float) ($i['tax_amount'] ?? 0), $items));
            // Chấp nhận cả cách tính cũ của form (cộng số lẻ rồi mới làm tròn) để tab đang mở không bị kẹt,
            // nhưng luôn LƯU theo số làm tròn từng dòng = số bút toán ghi sổ.
            $near = fn ($sent, $perLine, $raw) => abs($sent - $perLine) <= 1 || abs($sent - round($raw)) <= 1;
            if (! $near($subtotal, $lineSubtotal, $rawSubtotal) || ! $near($tax, $lineTax, $rawTax)) {
                throw ValidationException::withMessages(['subtotal' => 'Tiền hàng/thuế VAT không khớp tổng các dòng chi tiết ('
                    . number_format($lineSubtotal, 0, ',', '.') . ' / ' . number_format($lineTax, 0, ',', '.') . ').']);
            }
            if (! $near((float) $data['total'], $lineSubtotal + $lineTax, $rawSubtotal + $rawTax)) {
                throw ValidationException::withMessages(['total' => 'Tổng cộng phải bằng tiền hàng + thuế VAT ('
                    . number_format($lineSubtotal + $lineTax, 0, ',', '.') . ').']);
            }

            return array_merge($data, ['subtotal' => $lineSubtotal, 'tax_amount' => $lineTax, 'total' => $lineSubtotal + $lineTax]);
        }
        if (abs((float) $data['total'] - ($subtotal + $tax)) > 1) {
            throw ValidationException::withMessages(['total' => 'Tổng cộng phải bằng tiền hàng + thuế VAT ('
                . number_format($subtotal + $tax, 0, ',', '.') . ').']);
        }

        return array_merge($data, ['subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => $subtotal + $tax]);
    }

    private function projectList(): array
    {
        return Project::where('status', ProjectStatus::InProgress)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'label' => "{$p->code} — {$p->name}"])
            ->toArray();
    }

    private function creditAccountList(): array
    {
        // TK Có cho dòng chi phí: 3311/3312/3318 (công nợ NCC) + 1111/1121 (trả tiền mặt/ck)
        $codes = ['3311', '3312', '3318', '1111', '1121'];

        return AccountCode::whereIn('code', $codes)
            ->where('is_detail', true)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn ($a) => ['code' => $a->code, 'name' => "{$a->code} — {$a->name}"])
            ->toArray();
    }

    private function expenseAccountList(): array
    {
        return AccountCode::where('is_detail', true)
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->where('code', 'like', '154%')
                ->orWhere('code', 'like', '641%')
                ->orWhere('code', 'like', '642%')
                ->orWhere('code', 'like', '632%')
                ->orWhere('code', 'like', '811%')
            )
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn ($a) => ['code' => $a->code, 'name' => "{$a->code} — {$a->name}"])
            ->toArray();
    }

    private function invoiceTypeList(): array
    {
        return array_map(
            fn ($t) => ['value' => $t->value, 'label' => $t->label()],
            PurchaseInvoiceType::cases()
        );
    }

    private function detectInvoiceType(\Illuminate\Support\Collection $items): ?string
    {
        if ($items->isEmpty()) return null;

        $lineTypes = $items->pluck('line_type')->unique()->values();

        if ($lineTypes->count() !== 1) return null; // mixed → let user choose

        return PurchaseInvoiceType::fromLineType($lineTypes->first())?->value;
    }

    private function canTransitionTo(?\App\Models\User $user, PurchaseInvoiceStatus $target): bool
    {
        if (! $user) {
            return false;
        }

        return match ($target) {
            PurchaseInvoiceStatus::Valid     => $user->can('purchases.invoices.post'),
            PurchaseInvoiceStatus::Cancelled => $user->can('purchases.invoices.cancel'),
            default                          => $user->can('purchases.invoices.update') || $user->can('purchases.invoices.post'),
        };
    }

    private function allowedTransitions(PurchaseInvoiceStatus $status): array
    {
        $map = [
            'pending'         => [
                ['value' => 'received',   'label' => 'Đã nhận HĐ'],
                ['value' => 'cancelled',  'label' => 'Hủy'],
            ],
            'received'        => [
                ['value' => 'reviewing',  'label' => 'Bắt đầu kiểm tra'],
                ['value' => 'cancelled',  'label' => 'Hủy'],
            ],
            'reviewing'       => [
                ['value' => 'valid',          'label' => 'Hợp lệ'],
                ['value' => 'need_supplement','label' => 'Cần bổ sung'],
                ['value' => 'cancelled',      'label' => 'Hủy'],
            ],
            'valid'           => [
                ['value' => 'cancelled', 'label' => 'Hủy'],
            ],
            'need_supplement' => [
                ['value' => 'reviewing', 'label' => 'Kiểm tra lại'],
                ['value' => 'cancelled', 'label' => 'Hủy'],
            ],
            'partial_paid'    => [
                ['value' => 'cancelled', 'label' => 'Hủy'],
            ],
        ];

        return $map[$status->value] ?? [];
    }

    public function exportExcel(\Illuminate\Http\Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\PurchaseInvoicesExport($request->all()),
            'hoa-don-dau-vao_' . now()->format('Y-m-d') . '.xlsx'
        );
    }
}

<?php

/*
 * Danh mục "Hướng dẫn sử dụng". Mở rộng phân hệ khác: thêm 1 phần tử + 1 file nội dung JSON.
 *
 * - content: file JSON trên disk riêng tư 'local' (storage/app/private), KHÔNG đưa vào git
 *   vì có thể chứa số liệu production. Thiếu file → trang báo "chưa có nội dung".
 * - permission: quyền xem nội dung hướng dẫn này.
 * - acceptance: true → có bảng nghiệm thu trực tuyến (quyền help.acceptance.*).
 * - files: chỉ tải được các key liệt kê ở đây (quyền help.documents.download).
 */
return [
    'v7a-inventory' => [
        'title' => 'Nghiệm thu kho và kế toán V7-A',
        'module' => 'Kho và kế toán',
        'content' => 'help/guides/v7a-inventory.json',
        'permission' => 'help.acceptance.view',
        'acceptance' => true,
        'files' => [
            'guide' => ['label' => 'Hướng dẫn nghiệm thu (Word)', 'path' => 'help/files/V7A_huong_dan_nghiem_thu.docx', 'name' => 'V7A_huong_dan_nghiem_thu.docx'],
            'dossier' => ['label' => 'Hồ sơ đối chiếu V7-B (Excel, 8 sheet)', 'path' => 'help/files/V7B_ho_so_doi_chieu.xlsx', 'name' => 'V7B_ho_so_doi_chieu.xlsx'],
        ],
    ],
    // Hướng dẫn thao tác (không nghiệm thu). Nội dung không chứa số liệu production —
    // bản nguồn: plans/261130-manual-inventory-transaction/help-manual-inventory.json
    'manual-inventory' => [
        'title' => 'Nhập kho khác, xuất kho khác và dùng nội bộ',
        'module' => 'Kho và kế toán',
        'content' => 'help/guides/manual-inventory.json',
        'permission' => 'help.view',
        'acceptance' => false,
        'files' => [],
    ],
    // Bản nguồn: plans/261204-purchase-invoice-edit-rules/help-purchase-invoice-edit.json (không chứa số liệu production)
    'purchase-invoice-edit' => [
        'title' => 'Sửa, hủy hóa đơn mua và điều chỉnh chứng từ đã ghi sổ',
        'module' => 'Mua hàng và kế toán',
        'content' => 'help/guides/purchase-invoice-edit.json',
        'permission' => 'help.view',
        'acceptance' => false,
        'files' => [],
    ],
];

# MANUAL_INVENTORY_TRANSACTION_V1 — Khảo sát & thiết kế

Trạng thái: CHỜ OWNER DUYỆT. Chưa sửa code/dữ liệu, chưa deploy.
Tài liệu này không chứa số liệu production.

## 1. Hiện trạng (đã đọc code local)

### 1.1 Nhập kho thủ công — ĐÃ CÓ
- Controller `Warehouse/ManualStockEntryController`, form `StockEntries/ManualForm.vue`, quyền `warehouse.stock_entries.create_manual`.
- Không có đơn mua (`purchase_order_id = null`). Nhận diện: `credit_account_code` khác null.
- 3 loại (`StockEntry::manualKind()`):
  | Loại | Bên Có | VAT | Ghi chú |
  |---|---|---|---|
  | purchase | TK phải trả NCC (331x), lấy từ NCC | Có | ghi công nợ NCC |
  | project_return | 154 + dự án | Không | ghi giảm WIP, chặn vượt WIP còn lại |
  | other | TK do kế toán chọn | Tùy chọn | TK phải chi tiết, đang dùng, không là 331 / 15x (trừ 154) |
- Trên mỗi dòng: sản phẩm, số lượng (nguyên), đơn giá chưa VAT, % VAT, tiền VAT tự nhập (không quá giá trị hàng), serial.
- Bút toán khi xác nhận (`StockService::postEntryJournal`):
  - Nợ TK kho của sản phẩm (mặc định 1561) và Nợ 1331 nếu có VAT.
  - Có TK đã chọn (tổng các dòng Nợ đã làm tròn → luôn cân).
- AVCO: `recordEntry` theo đơn giá nhập.
- Ngày: chỉ có `entry_date`, vừa là ngày chứng từ vừa là ngày hạch toán.
- Sửa: chỉ khi phiếu nháp (`StockEntryItemWriter` giữ id dòng).
- Hủy / thu hồi:
  - Chặn khi kỳ kho đã khóa.
  - Chặn khi hàng đã xuất: lô dự án đã cấp phát, hoặc tồn AVCO không đủ để đảo.
  - Đảo AVCO theo đúng giá nhập gốc.
- V7-A đã có:
  - Mã không dùng lại.
  - Bút toán bắt buộc (`postRequired`): lỗi → rollback toàn bộ.
  - Không xóa vật lý phiếu đã từng xác nhận.

### 1.2 Xuất kho — CHƯA CÓ "xuất khác" thực sự
- Phiếu xuất dùng chung `StockExitController` với `issue_purpose`:
  project_cost (Nợ 154), project_transfer (không bút toán), sale_delivery (Nợ 632), selling_expense (Nợ 6421), admin_expense (Nợ 6422), internal_use.
- Bút toán (`postExitJournal`):
  - Nợ = `cost_account` nếu có, nếu không thì theo mục đích.
  - Có = TK kho của sản phẩm.
  - Giá trị = giá vốn AVCO (hoặc FIFO lô dự án). `unit_price` trên phiếu xuất KHÔNG dùng để hạch toán.
- Cột `cost_account`, `inventory_account` đã có trong DB và validate (`string|max:20`), nhưng:
  - Form Vue không cho chọn → kế toán không tự chọn TK Nợ được.
  - Không kiểm tra TK tồn tại / chi tiết / đang dùng ở bước lưu (chỉ đến khi ghi sổ mới bị chặn TK tổng hợp).
  - Mục đích `internal_use` có trong danh sách nhưng không có chỗ nhập TK → xác nhận sẽ báo lỗi "phải cấu hình cost_account" (suy từ code, chưa chạy thử).
- Ngày: `exit_date`; có chức năng sửa ngày riêng (`StockExitDateService`, bắt buộc lý do).

### 1.3 Chung
- Không có màn xem trước bút toán / biến động kho trước khi xác nhận (chỉ có preview đồng bộ AVCO bên phiếu xuất).
- Không có nút "Lưu & Xác nhận". Hiện phải lưu nháp rồi bấm Xác nhận ở trang chi tiết.
- Danh mục TK (`account_codes`) chỉ có `is_detail`, `is_active`, không có cờ "bắt buộc đối tượng" (NCC / KH / dự án / nhân viên).
- Quyền hiện có:
  - Nhập: `warehouse.stock_entries.{view,create,create_manual,update,confirm,delete}`.
  - Xuất: `warehouse.stock_exits.{view,create,update,confirm,delete}`.
- Không có quyền riêng cho chọn TK hoặc ghi đè giá vốn.

## 2. Đã hỗ trợ / còn thiếu

| Yêu cầu | Nhập khác | Xuất khác |
|---|---|---|
| Ngày chứng từ | Có (`entry_date`) | Có (`exit_date`) |
| Ngày hạch toán riêng | Thiếu | Thiếu |
| Kho, sản phẩm, số lượng | Có | Có |
| Đơn giá / giá trị do kế toán nhập | Có | Không: dùng giá vốn hệ thống (đúng mặc định) |
| Chọn TK đối ứng từ danh mục | Có (bên Có, cấp phiếu) | Thiếu trên giao diện; backend nhận nhưng không kiểm tra |
| TK theo từng dòng | Thiếu | Thiếu |
| Dự án không bắt buộc | Có | Có (bắt buộc với project_cost / project_transfer) |
| Kiểm tra đối tượng theo TK | Chỉ 331 (NCC), 154 (dự án) | Không |
| Xem trước bút toán / biến động kho | Thiếu | Thiếu |
| Lưu nháp / Lưu & Xác nhận | Chỉ lưu nháp | Chỉ lưu nháp |
| Transaction + rollback, không trùng bút toán | Có (V7-A) | Có (V7-A) |
| Khóa kỳ, không xóa phiếu đã xác nhận | Có | Có |

## 3. Phương án nâng cấp (không tạo module mới)

### P1 — Xuất kho khác (ưu tiên cao)
- Thêm mục đích `other` vào phiếu xuất hiện có (thay vai trò cho `internal_use`; giữ `internal_use` để tương thích dữ liệu cũ).
- Form hiện ô "TK Nợ" (`RemoteSearchSelect` + `search.account-codes`, `detail_only`, như ManualForm nhập) khi mục đích = other / internal_use.
  Các mục đích khác hiển thị TK mặc định và cho đổi nếu có quyền (xem mục 6).
- Validate TK Nợ dùng chung một rule với `assertOtherCreditAccount`. Tách thành `App\Rules\ManualCounterAccount`:
  - TK tồn tại, chi tiết, đang dùng.
  - Không phải TK kho 15x (trừ 154).
  - 154 chỉ hợp lệ khi có dự án, hoặc dùng mục đích project_cost.
- Giá trị xuất: vẫn là giá vốn hệ thống (AVCO / FIFO lô).

### P2 — Ngày hạch toán
- Thêm cột nullable `posting_date` cho `stock_entries` và `stock_exits` (migration mới; dữ liệu cũ null = dùng ngày chứng từ).
- Quy tắc:
  - Bút toán và kiểm tra khóa kỳ dùng `posting_date ?? ngày chứng từ`.
  - Biến động kho và AVCO dùng ngày chứng từ.
  - Mặc định ngày hạch toán = ngày chứng từ. Cho phép khác nhưng cảnh báo nếu lệch tháng.
- Rủi ro: AVCO tính theo thứ tự thời gian của ngày kho. Nếu ngày hạch toán khác tháng, sổ kho và sổ cái lệch kỳ → cần kế toán xác nhận (C2).

### P3 — Xem trước & Lưu & Xác nhận
- Endpoint `POST .../preview` (chỉ đọc, không ghi):
  - Trả về các dòng bút toán dự kiến và biến động kho dự kiến: số lượng, đơn giá, giá trị, tồn sau.
  - Với phiếu xuất: giá vốn AVCO hiện hành (dùng logic `avcoCosts` đã có). Ghi rõ "giá vốn thực tế chốt tại thời điểm xác nhận".
- Tách hàm dựng dòng bút toán khỏi hàm ghi sổ trong StockService (`buildEntryLines` / `buildExitLines`) để preview và ghi sổ dùng chung → không lệch.
- Nút "Lưu & Xác nhận":
  - Lưu và confirm trong cùng 1 DB transaction.
  - Confirm lỗi → rollback cả phiếu (không để lại nháp nửa vời).
  - Cần quyền confirm.

### P4 — TK theo từng dòng (tùy chọn, làm sau nếu kế toán cần)
- Thêm cột nullable `counter_account_code` cho `stock_entry_items` / `stock_exit_items`. Null = dùng TK của phiếu.
- Bút toán gom theo TK.
- Chỉ áp dụng cho nhập khác / xuất khác (không áp dụng mua NCC, dự án).

### P5 — Đối tượng kế toán theo TK
- Ngắn hạn (không cần migration): quy tắc cố định trong code.
  - 331x → bắt buộc NCC.
  - 131x → bắt buộc khách hàng.
  - 154 → bắt buộc dự án (nếu muốn ghi WIP).
  - 141 / 334 / 1388 → đối tượng nhân viên (C4).
- Dài hạn: cờ `requires_partner` trên `account_codes`. Đề xuất để sau, vì phải xác định danh sách TK cùng kế toán.

### P6 — Xuất kho theo giá trị nhập thủ công (chỉ đề xuất, chưa làm)
- Phương án A (khuyến nghị): KHÔNG cho ghi đè giá vốn khi xuất.
  - Muốn điều chỉnh giá trị thì dùng chứng từ điều chỉnh riêng (bút toán thủ công Nợ/Có 1561, có duyệt).
  - Lý do: ghi đè giá vốn làm lệch AVCO tồn còn lại và vi phạm guard V7-A (chặn residual / giá trị âm).
- Phương án B: cho phép ghi đè có kiểm soát.
  - Phiếu xuất ghi kho theo giá vốn AVCO (như hiện nay).
  - Phần chênh lệch (giá nhập tay − AVCO) hạch toán vào TK chênh lệch do kế toán chọn (vd 632 / 811 / 711).
  - Như vậy AVCO và tồn kho không đổi, chỉ sổ cái thêm một cặp dòng chênh lệch.
  - Cần quyền riêng và lý do bắt buộc.
- Không cho ghi đè trực tiếp vào AVCO / `inventory_balances` (thuộc V7-C).

## 4. Giao diện đề xuất
- Nhập khác: giữ ManualForm. Thêm:
  - ngày hạch toán (thu gọn, mặc định = ngày chứng từ)
  - TK theo dòng (P4, ẩn sau nút "Tùy chỉnh TK dòng")
  - khung "Bút toán dự kiến"
  - nút Lưu nháp / Lưu & Xác nhận
- Xuất kho: mục đích "Xuất khác" →
  - hiện TK Nợ (bắt buộc), dự án (không bắt buộc), lý do
  - bảng dòng hàng hiển thị đơn giá vốn dự kiến (chỉ đọc) và thành tiền
  - khung "Bút toán dự kiến" + "Biến động tồn kho dự kiến" (SL tồn trước → sau)
- Khung xem trước: bảng Nợ/Có/Số tiền/Dự án/Đối tượng, dòng tổng kiểm tra cân.
  Cảnh báo vàng khi: kỳ đã khóa, TK thiếu đối tượng, tồn không đủ, ngày hạch toán khác tháng.
- Mobile 375px: dòng hàng dạng thẻ (theo pattern form hiện có).

## 5. Quy tắc hạch toán & giá vốn

| Nghiệp vụ | Nợ | Có | Giá trị |
|---|---|---|---|
| Nhập khác (tặng, thừa kiểm kê, góp vốn...) | 1561 (+1331 nếu có VAT) | TK chọn (711 / 3381 / 411 / 1111...) | do kế toán nhập |
| Nhập lại từ dự án | 1561 | 154 (dự án) | do kế toán nhập, ≤ WIP còn lại |
| Xuất khác (biếu tặng, hủy, thiếu kiểm kê...) | TK chọn (6421 / 6422 / 811 / 1381 / 632...) | 1561 | giá vốn AVCO hệ thống |
| Xuất dự án | 154 (dự án) | 1561 | FIFO lô dự án → AVCO |

- Làm tròn: giá trị mỗi dòng làm tròn đồng; bên đối ứng = tổng đã làm tròn (giữ quy tắc hiện tại).
- Xuất hết tồn: giữ guard V7-A, chặn khi residual > 1đ (`recordExit`).
- VAT đầu ra khi biếu tặng / tiêu dùng nội bộ: không tự hạch toán (C5).

## 6. Phân quyền đề xuất (RBAC hiện có)
- Giữ nguyên: `create_manual`, `create`, `update`, `confirm`, `delete` (hủy dùng quyền hiện tại của controller).
- Thêm 2 quyền mới, không gán tự động cho vai trò nào; Owner tự cấp:
  - `warehouse.stock_exits.choose_account` — chọn / đổi TK Nợ khác mặc định trên phiếu xuất.
    Nhập khác đã gắn sẵn với `create_manual`.
  - `warehouse.stock_exits.override_cost` — chỉ cần nếu Owner chọn P6 phương án B.
- "Lưu & Xác nhận" yêu cầu cả quyền tạo và quyền confirm.

## 7. Sửa / hủy chứng từ
- Nháp: sửa tự do, hủy không phát sinh bút toán (giữ nguyên).
- Đã xác nhận: không sửa trực tiếp. Phải thu hồi (nhập) hoặc hủy (xuất), rồi lập phiếu mới hoặc sửa và xác nhận lại. Mỗi lần, trong 1 transaction:
  - đảo biến động kho (void, không xóa)
  - đảo AVCO theo giá gốc
  - đảo bút toán (reverse, không xóa)
  - giữ mã phiếu
- Có nghiệp vụ phát sinh sau:
  - Phiếu nhập: chặn khi hàng đã xuất (đã có guard).
  - Phiếu xuất: hủy sẽ trả hàng về AVCO theo giá xuất gốc → giá vốn các phiếu xuất SAU đó không tự tính lại.
    Đây là sai lệch đã biết, thuộc V7-C, không xử lý ở đây. Chỉ cảnh báo trên màn xem trước khi hủy: "có X phiếu xuất sau ngày này".
- Kỳ đã khóa: chặn xác nhận / hủy / thu hồi theo ngày hạch toán (P2) và ngày chứng từ (kho).
- Sửa ngày phiếu xuất đã xác nhận: giữ chức năng hiện có. Bổ sung kiểm tra kỳ khóa cho cả ngày cũ lẫn ngày mới (chưa kiểm chứng đã có hay chưa).

## 8. Kế toán cần xác nhận
- C1. Có cần "xuất kho theo giá trị nhập tay" không? Chọn P6-A (không cho, điều chỉnh bằng chứng từ riêng) hay P6-B (cho, chênh lệch vào TK chọn — TK nào?).
- C2. Có cần ngày hạch toán khác ngày chứng từ không? Nếu có, được lệch tối đa bao lâu, có được khác tháng không?
- C3. Có cần TK đối ứng theo từng dòng hàng không, hay một TK cho cả phiếu là đủ?
- C4. Danh sách TK bắt buộc đối tượng: 131 (KH), 331 (NCC), 141 / 334 / 1388 (nhân viên?), 154 (dự án), 1381 (tài sản thiếu chờ xử lý — đối tượng?).
- C5. Xuất biếu tặng / tiêu dùng nội bộ có phải xuất hóa đơn và hạch toán VAT đầu ra (3331) không, hay xử lý ở chứng từ khác?
- C6. Danh sách TK được phép làm đối ứng cho nhập khác và xuất khác (whitelist), hay cho mọi TK chi tiết trừ 15x?
- C7. Nhập khác không có hóa đơn (hàng tặng, thừa kiểm kê): đơn giá lấy theo giá thị trường, giá vốn hiện hành, hay kế toán tự nhập? Có cho đơn giá 0 không?
- C8. Mục đích `internal_use` hiện không dùng được. Gộp vào "Xuất khác" được không?

## 9. Thứ tự triển khai đề xuất (sau khi duyệt)
1. P1 + validate TK + quyền `choose_account`.
2. P3: preview + Lưu & Xác nhận, dùng chung builder dòng bút toán.
3. P2 / P4 / P5 / P6 theo kết quả C1–C6.

Mỗi bước có test feature kiểm tra:
- tồn kho = biến động
- AVCO trước / sau
- bút toán cân, không trùng
- rollback khi lỗi
- chặn khi kỳ khóa

Không đụng V7-B, V7-C, XK-0045.

---

# Giai đoạn 1 — ĐÃ TRIỂN KHAI LOCAL (2026-11-30, chờ Owner duyệt)

Đã làm theo DESIGN_APPROVAL mục A, C, D. Mục B (giá trị xuất thủ công) chỉ phân tích, CHƯA kích hoạt.

- Migration `900256`:
  - thêm `posting_date` cho `stock_entries` / `stock_exits`;
  - thêm `counter_account_code` cho dòng nhập và dòng xuất;
  - PG CHECK `chk_stock_exits_issue_purpose` cho phép thêm `other`.
- Mục đích xuất mới `other` (Xuất khác). `internal_use` (Dùng nội bộ) dùng chung cơ chế chọn TK Nợ nhưng diễn giải bút toán riêng.
- Kiểm tra TK đối ứng dùng chung (`CounterAccountRules`):
  - TK phải là TK chi tiết, đang dùng;
  - không dùng 15x (154 thì được);
  - 331 → dùng chứng từ NCC;
  - 131 → bắt buộc chọn khách hàng, dòng bút toán ghi đối tượng khách hàng;
  - 154 không bắt buộc dự án;
  - xuất khác / dùng nội bộ không gắn dự án.
- Bút toán được dựng bởi `InventoryJournalLines`, dùng chung cho cả ghi sổ và xem trước nên hai bên không lệch nhau.
- Xem trước (chỉ đọc):
  - `POST warehouse/stock-entries/manual/preview` và `POST warehouse/stock-exits-preview`;
  - hiển thị cảnh báo: kỳ khóa, sai TK, không đủ tồn, đơn giá bình quân = 0, chênh lệch khi xuất hết tồn, ngày hạch toán khác tháng.
- Lưu & Xác nhận: lưu và xác nhận trong 1 transaction. Lỗi thì rollback cả phiếu. Cần quyền `*.confirm`.
- Thu hồi phiếu xuất để sửa (`recallExit`):
  - chỉ áp dụng cho other / internal_use / selling_expense / admin_expense và phiếu không gắn đơn bán;
  - dùng lại logic hủy, trạng thái đích là Nháp;
  - giữ mã và id dòng (`StockExitItemWriter`).
- Khóa kỳ kiểm tra cả ngày chứng từ lẫn ngày hạch toán khi xác nhận, hủy và thu hồi.
- Phiếu có ngày hạch toán riêng thì chặn "Sửa ngày xuất kho"; muốn đổi phải thu hồi.

## B. Giá trị xuất thủ công — phân tích (CHƯA kích hoạt)

Đề xuất giữ nguyên tắc: **kho và giá bình quân luôn ghi theo giá vốn hệ thống**. Giá trị do kế toán nhập chỉ tác động sổ cái qua dòng chênh lệch:

| Dòng | Nợ | Có | Số tiền |
|---|---|---|---|
| Giá vốn hệ thống | TK Nợ đã chọn | 1561 | SL × giá bình quân |
| Chênh lệch (nhập tay > hệ thống) | TK Nợ đã chọn | TK chênh lệch | nhập tay − hệ thống |
| Chênh lệch (nhập tay < hệ thống) | TK chênh lệch | TK Nợ đã chọn | hệ thống − nhập tay |

**Ảnh hưởng nếu làm theo cách trên:**
- Giá bình quân, giá trị tồn và biến động kho không đổi.
- Các phiếu xuất phát sinh sau không bị ảnh hưởng.
- Hủy hoặc thu hồi phiếu thì đảo nguyên bút toán (gồm cả dòng chênh lệch), kho hoàn lại theo giá vốn hệ thống.

**Không khuyến nghị cho ghi đè thẳng vào kho:**
- Giá trị tồn còn lại bị sai so với số lượng.
- Mọi phiếu xuất sau đó bị đổi giá vốn.
- Thu hồi một phiếu cũ không còn đảo đúng được.
- Đây thuộc phạm vi V7-C.

**Cần kế toán xác nhận trước khi bật:**
- TK chênh lệch dùng TK nào (632 / 811 / 711 / 1381…), có cần tách lãi/lỗ không.
- Có giới hạn tỷ lệ chênh lệch không.
- Ai được duyệt. Quyền dự kiến: `warehouse.stock_exits.override_cost`, bắt buộc ghi lý do.
- Có áp dụng cho phiếu dự án (FIFO lô) không. Đề xuất: không.

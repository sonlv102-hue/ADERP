# Code review — MANUAL_INVENTORY_TRANSACTION_V1 (uncommitted)

Ngày: 2026-11-30 · Read-only · `php artisan test --filter=ManualInventory` → 24 passed (188 assertions, SQLite)

## Critical
Không phát hiện.

## Important
1. **Low-stock job giờ dispatch TRƯỚC commit.** `StockService::confirmExit` dispatch `NotifyLowStockJob` sau transaction nội bộ (StockService.php:769-777, comment "Dispatch AFTER transaction commit"), nhưng giờ confirmExit chạy BÊN TRONG `DB::transaction` của controller (StockExitController store/update) và `after_commit=false` (config/queue.php:44). Driver `sync` (.env local): job chạy trong tx, job lỗi → hủy luôn việc lưu phiếu. Driver redis/async: thông báo vẫn gửi dù `postFor` sau đó lỗi và rollback. Driver queue trên production: Chưa kiểm chứng. Cách sửa: `->afterCommit()` hoặc `DB::afterCommit`.
2. **Thu hồi đảo bút toán đã ghi sổ mà không cần quyền kế toán.** Route `stock-exits/{id}/recall` chỉ cần `warehouse.stock_exits.confirm` (routes/web.php:279). `reverseConfirmedExit → reverseOrDelete → reverse()` tạo bút toán đảo ở trạng thái posted (AccountingService.php:198, 245). Ghi sổ thì đòi `accounting.journals.post` + `accounting.manage`, còn gỡ thì không. Nút hủy cũng như vậy từ trước, nhưng thu hồi là đường mới. Nên áp `canPost()` khi bút toán đang posted.

## Minor
3. `catch (\RuntimeException|...)` trong store/update (ManualStockEntryController, StockExitController) cũng bắt `QueryException` (lớp này kế thừa RuntimeException). Rollback vẫn đúng, nhưng thông báo SQL gốc (vi phạm unique/CHECK trên PG) hiện thẳng ra cho người dùng.
4. Bút toán đảo lấy ngày `now()` (AccountingService.php:247), không phải `posting_date`. Thu hồi phiếu của tháng X khi đang ở tháng Y thì đảo ghi kỳ Y, còn bút toán mới ghi kỳ X. Số dư cuối vẫn đúng nhưng hai kỳ đều có phát sinh. Kỳ của `now()` cũng không được kiểm tra trong `assertVoucherPeriodsOpen` (nếu khóa thì `post()` vẫn chặn và rollback được).
5. `StockExit::isRecallable()` chỉ kiểm tra purpose và `order_id`. Phiếu `selling_expense/admin_expense` có `item_usage_type=project` (có lô FIFO và WIP) vẫn thu hồi được, trái với docblock "không gắn dự án". Luồng đảo xử lý allocation/WIP giống hủy phiếu nên không lệch dữ liệu.
6. `StockExitManualFields::normalize` gán `cost_account=null` cho mục đích không thủ công, và `update()` giờ ghi đè `cost_account` (StockExitController ~842). Phiếu nháp cũ có `cost_account` tùy chỉnh (trước đây store nhận cho mọi purpose) sẽ mất giá trị này mà không báo khi sửa.
7. `normalize` xóa `project_id` trước khi kiểm tra `requiresProject`. Chọn purpose other/internal_use cùng `item_usage_type=project` sẽ báo lỗi "Vui lòng chọn dự án" dù người dùng đã chọn.
8. Phiếu đã thu hồi rồi xác nhận lại luôn có bút toán `reversed`, nên `StockExitDateService` (đoạn `$terminal`) chặn vĩnh viễn chức năng sửa ngày của phiếu đó.
9. `posting_date` chỉ được validate là `date`: không ràng buộc so với ngày chứng từ (có thể trước ngày chứng từ hoặc lệch nhiều năm). Preview chỉ cảnh báo khi khác tháng.

## Đã kiểm chứng OK
- **Double-posting:** `postRequired` idempotent (lock + bỏ qua "Đảo:"). `postFor` chỉ duyệt bản nháp còn hiệu lực, có `lockForUpdate`, và `markPosted` kiểm tra lại status. Thu hồi: bút toán nháp thì xóa, nháp từng ghi sổ thì void, posted thì đảo; `releasePostingJobs` → xác nhận lại sinh đúng 1 bút toán mới.
- **Nguyên tử:** tạo phiếu, ghi dòng, xác nhận và ghi sổ đều nằm trong một `DB::transaction`; exception được bắt ngoài transaction nên rollback trọn vẹn. 403 và ValidationException xảy ra trước transaction.
- **Khóa kỳ:** xác nhận, hủy và thu hồi (nhập/xuất) đều kiểm tra cả ngày chứng từ lẫn `posting_date`. `markPosted` kiểm tra kỳ theo `entry_date` = posting_date.
- **Quyền chế độ ghi sổ:** `wantsConfirm` kiểm tra phía server cả 3 quyền. Cờ `post`/`confirm` không nằm trong `$fillable`, và controller gán thuộc tính tường minh.
- **Kho/AVCO:** thu hồi tạo movement `in` có `source_item_id`, hoàn AVCO qua `resolveAvcoRestore`, void allocation và null cost trên item. `StockExitItemWriter` giữ ID dòng.
- **PostgreSQL:** CHECK `chk_stock_exits_issue_purpose` giữ đủ 6 giá trị cũ và thêm `'other'`. Chuỗi rỗng `''` được middleware chuyển thành null; `is_active` được cast boolean. Không có ILIKE hay cast thô mới.

Chưa kiểm chứng: chạy trên PostgreSQL thật, UI Vue (chỉ grep phần gửi cờ/quyền), driver queue production.

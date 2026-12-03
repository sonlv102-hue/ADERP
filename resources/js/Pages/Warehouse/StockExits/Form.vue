<template>
  <AppLayout>
    <div class="max-w-5xl space-y-5">

      <!-- Page header -->
      <div class="flex items-center gap-3">
        <Link
          :href="route('warehouse.stock-exits.index')"
          class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-gray-400 transition hover:bg-gray-100 hover:text-gray-600"
        >
          <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
          </svg>
        </Link>
        <div>
          <p class="mb-0.5 text-xs font-medium text-gray-400">Kho / Xuất kho</p>
          <h1 class="text-xl font-bold text-gray-900">
            {{ exit ? 'Sửa phiếu xuất ' + exit.code : 'Tạo phiếu xuất kho' }}
          </h1>
        </div>
      </div>

      <form @submit.prevent="submit" class="space-y-5">

        <!-- ─── Section 1: Thông tin phiếu xuất ─── -->
        <div class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
          <div class="flex items-center gap-2.5 border-b border-gray-100 bg-gray-50/60 px-6 py-4">
            <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-100">
              <svg class="h-3.5 w-3.5 text-primary-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                  d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
              </svg>
            </div>
            <h2 class="text-sm font-semibold text-gray-800">Thông tin phiếu xuất</h2>
          </div>

          <div class="p-6 space-y-5">
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">

              <!-- Mã phiếu -->
              <FormField label="Mã phiếu" required :error="form.errors.code">
                <input
                  v-model="form.code"
                  type="text"
                  :readonly="!!exit"
                  placeholder="VD: XK-2024-001"
                  class="w-full rounded-xl border px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow] placeholder:text-gray-300"
                  :class="form.errors.code
                    ? 'border-red-400 bg-red-50/40 focus:border-red-400 focus:ring-2 focus:ring-red-100'
                    : exit
                      ? 'border-gray-200 bg-gray-50 text-gray-500 cursor-default'
                      : 'border-gray-200 bg-white focus:border-primary-500 focus:ring-2 focus:ring-primary-100'"
                />
              </FormField>

              <!-- Ngày xuất -->
              <FormField label="Ngày xuất" required :error="form.errors.exit_date">
                <input
                  v-model="form.exit_date"
                  type="date"
                  class="w-full rounded-xl border px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow]"
                  :class="form.errors.exit_date
                    ? 'border-red-400 bg-red-50/40 focus:border-red-400 focus:ring-2 focus:ring-red-100'
                    : 'border-gray-200 bg-white focus:border-primary-500 focus:ring-2 focus:ring-primary-100'"
                />
              </FormField>

              <!-- Ngày hạch toán (mặc định = ngày xuất) -->
              <FormField label="Ngày hạch toán" required :error="form.errors.posting_date"
                :hint="postingDiffMonth ? '⚠ Khác tháng với ngày xuất' : 'Mặc định bằng ngày xuất (ngày chứng từ)'">
                <input v-model="form.posting_date" type="date" class="erp-input" :class="{ 'erp-input-error': form.errors.posting_date }"
                  @change="postingTouched = true" />
              </FormField>

              <!-- Kho -->
              <FormField label="Kho xuất" required :error="form.errors.warehouse_id">
                <SearchableSelect
                  v-model="form.warehouse_id"
                  :options="warehouseOptions"
                  placeholder="— Chọn kho —"
                  :has-error="!!form.errors.warehouse_id"
                  @change="onWarehouseChange"
                />
              </FormField>

              <!-- Mục đích xuất kho -->
              <FormField label="Mục đích xuất" required :error="form.errors.issue_purpose">
                <select
                  v-model="form.issue_purpose"
                  @change="onIssuePurposeChange"
                  class="w-full rounded-xl border px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow]"
                  :class="form.errors.issue_purpose
                    ? 'border-red-400 bg-red-50/40 focus:border-red-400 focus:ring-2 focus:ring-red-100'
                    : 'border-gray-200 bg-white focus:border-primary-500 focus:ring-2 focus:ring-primary-100'"
                >
                  <option value="">— Chọn mục đích —</option>
                  <option v-for="t in issuePurposes" :key="t.value" :value="t.value">{{ t.label }}</option>
                </select>
              </FormField>

              <!-- TK Nợ do kế toán chọn: Xuất khác / Dùng nội bộ -->
              <FormField v-if="isManualPurpose" label="TK Nợ chung" required :error="form.errors.cost_account"
                hint="VD: 6422 chi phí QLDN, 6421 bán hàng, 811 chi phí khác, 1381 tài sản thiếu chờ xử lý, 632. Có thể chọn TK riêng cho từng dòng.">
                <RemoteSearchSelect v-model="form.cost_account" :display-text="costAccountName" :search-url="route('search.account-codes')"
                  :extra-params="{ detail_only: 1 }" placeholder="Tìm tài khoản..." :has-error="!!form.errors.cost_account"
                  @change="opt => costAccountName = opt ? `${opt.code} - ${opt.label}` : ''" />
              </FormField>

              <!-- Khách hàng -->
              <FormField label="Khách hàng" optional :error="form.errors.customer_id">
                <RemoteSearchSelect
                  v-model="form.customer_id"
                  :search-url="route('search.customers')"
                  :display-text="initialCustomerDisplay"
                  placeholder="— Tìm khách hàng —"
                  @change="onCustomerChange"
                />
              </FormField>

              <!-- Đơn hàng liên kết (sale_delivery hoặc project_cost) -->
              <template v-if="form.issue_purpose !== 'project_cost'">
                <FormField label="Đơn hàng liên kết" optional :error="form.errors.order_id">
                  <select
                    v-model="form.order_id"
                    @change="onOrderChange"
                    class="w-full rounded-xl border border-gray-200 bg-white px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow] focus:border-primary-500 focus:ring-2 focus:ring-primary-100"
                  >
                    <option :value="null">— Không liên kết —</option>
                    <option v-for="o in customerOrders" :key="o.id" :value="o.id">
                      {{ o.code }} ({{ o.status_label }})
                    </option>
                  </select>
                  <div v-if="selectedOrderItems.length" class="mt-2 rounded-xl border border-blue-100 bg-blue-50 p-3">
                    <p class="mb-1.5 text-xs font-semibold text-blue-700">Số lượng còn cần giao:</p>
                    <div v-for="i in selectedOrderItems" :key="i.product_id" class="flex justify-between text-xs">
                      <span class="text-gray-600">{{ i.product_name }}</span>
                      <span :class="i.remaining <= 0 ? 'font-semibold text-green-600' : 'font-semibold text-blue-700'">
                        {{ i.remaining <= 0 ? 'Đã giao đủ' : `còn ${i.remaining}` }}
                      </span>
                    </div>
                  </div>
                </FormField>
              </template>
              <!-- Đơn hàng liên kết (read-only) khi xuất cho dự án -->
              <template v-else-if="form.order_id && selectedOrder">
                <FormField label="Đơn hàng liên kết" optional>
                  <div class="w-full rounded-xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm text-gray-600 select-none">
                    {{ selectedOrder.code }} — {{ selectedOrder.status_label }}
                  </div>
                  <p class="mt-1 text-xs text-gray-400">Xuất cho dự án từ đơn hàng này. Số lượng xuất sẽ cập nhật đơn hàng.</p>
                </FormField>
              </template>

              <!-- Dự án (project_cost hoặc project_transfer) -->
              <FormField v-if="isProjectPurpose" label="Dự án" required :error="form.errors.project_id">
                <RemoteSearchSelect
                  v-model="form.project_id"
                  :search-url="route('search.projects')"
                  :display-text="initialProjectDisplay"
                  placeholder="— Tìm dự án —"
                  :has-error="!!form.errors.project_id"
                />
              </FormField>

              <!-- Dự án tùy chọn cho Xuất khác / Dùng nội bộ: chỉ là chiều theo dõi trên dòng Nợ chi phí -->
              <FormField v-if="isManualPurpose" label="Dự án" optional :error="form.errors.project_id"
                hint="Ghi mã dự án trên dòng Nợ chi phí để theo dõi. Không đổi TK, không tạo chi phí dở dang (154) — xuất vào 154 dùng mục đích &quot;Xuất dùng cho dự án&quot;.">
                <RemoteSearchSelect v-model="form.project_id" :search-url="route('search.projects')"
                  :display-text="initialProjectDisplay" placeholder="— Không gắn dự án —" :has-error="!!form.errors.project_id" />
              </FormField>

              <!-- Kho đích (project_transfer only) -->
              <FormField v-if="form.issue_purpose === 'project_transfer'" label="Kho đích (kho dự án)" required :error="form.errors.to_warehouse_id">
                <SearchableSelect
                  v-model="form.to_warehouse_id"
                  :options="toWarehouseOptions"
                  placeholder="— Chọn kho đích —"
                  :has-error="!!form.errors.to_warehouse_id"
                />
              </FormField>

              <!-- Available lots panel (project_cost) với filter PO + nạp hàng -->
              <template v-if="form.issue_purpose === 'project_cost' && form.project_id && form.warehouse_id">
                <div class="sm:col-span-2">
                  <div v-if="lotsLoading" class="text-xs italic text-gray-400">Đang tải lô hàng...</div>
                  <div v-else-if="availableLots.length" class="space-y-3 rounded-xl border border-emerald-100 bg-emerald-50/50 p-3">

                    <!-- Lọc theo đơn mua -->
                    <div v-if="availablePurchaseOrders.length > 1">
                      <p class="mb-1.5 text-xs font-semibold text-emerald-700">Lọc theo đơn mua:</p>
                      <div class="flex flex-wrap gap-1.5">
                        <label
                          v-for="po in availablePurchaseOrders" :key="po.id"
                          class="flex cursor-pointer items-center gap-1 rounded-lg border px-2 py-1 text-xs font-medium transition select-none"
                          :class="selectedPoIds.length === 0 || selectedPoIds.includes(po.id)
                            ? 'border-blue-500 bg-blue-500 text-white'
                            : 'border-gray-200 bg-white text-gray-500 hover:border-blue-300'"
                        >
                          <input type="checkbox" :value="po.id" v-model="selectedPoIds" class="hidden" />
                          {{ po.code }}
                        </label>
                        <button v-if="selectedPoIds.length" type="button"
                          @click="selectedPoIds = []"
                          class="rounded-lg border border-gray-200 bg-white px-2 py-1 text-xs text-gray-500 hover:border-red-300 hover:text-red-500">
                          Tất cả
                        </button>
                      </div>
                    </div>

                    <!-- Danh sách lô theo sản phẩm (đã lọc) -->
                    <div>
                      <p class="mb-1.5 text-xs font-semibold text-emerald-700">Lô hàng sẵn có (FIFO):</p>
                      <div v-for="lot in filteredLots" :key="lot.product_id" class="mb-2 last:mb-0">
                        <div class="flex items-center justify-between text-xs">
                          <span class="font-medium text-gray-700">{{ lot.product_code }} — {{ lot.product_name }}</span>
                          <span class="font-semibold text-emerald-700">Sẵn có: {{ lot.available_qty }} {{ lot.unit }}</span>
                        </div>
                        <div class="mt-1 flex flex-wrap gap-1">
                          <span v-for="l in lot.lots" :key="l.id"
                            class="rounded-md border border-emerald-200 bg-white px-1.5 py-0.5 text-xs text-gray-600">
                            <span v-if="l.purchase_order_code" class="font-medium text-blue-700">{{ l.purchase_order_code }}</span>
                            <span v-if="l.purchase_order_code"> / </span>
                            {{ l.stock_entry_code }}: {{ l.available_qty }}
                          </span>
                        </div>
                      </div>
                    </div>

                    <!-- Nút nạp hàng -->
                    <div class="border-t border-emerald-100 pt-2.5">
                      <button
                        type="button"
                        @click="loadItemsFromLots"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-emerald-700 active:scale-95"
                      >
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                        </svg>
                        Nạp hàng từ lô{{ selectedPoIds.length ? ` (${availablePurchaseOrders.filter(p => selectedPoIds.includes(p.id)).map(p => p.code).join(', ')})` : '' }}
                      </button>
                      <p class="mt-1 text-xs text-gray-400">Tự động điền danh sách hàng xuất từ lô FIFO sẵn có.</p>
                    </div>
                  </div>
                  <div v-else class="rounded-xl border border-blue-100 bg-blue-50 px-4 py-2.5 text-xs text-blue-700">
                    Kho này không có lô FIFO cho dự án — hệ thống sẽ xuất theo AVCO tồn kho chung. Bấm "Thêm dòng" để thêm sản phẩm. Lưu ý: dự án chỉ là nơi nhận chi phí, kho xuất phải là kho đang có hàng thực tế (thường là kho công ty, không phải kho dự án).
                  </div>
                </div>
              </template>

              <!-- Lý do xuất -->
              <FormField label="Lý do xuất" optional :error="form.errors.reason"
                :wrapClass="form.issue_purpose === 'project_cost' ? '' : 'sm:col-span-2'">
                <input
                  v-model="form.reason"
                  type="text"
                  placeholder="Mô tả lý do xuất hàng..."
                  class="w-full rounded-xl border border-gray-200 bg-white px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow] placeholder:text-gray-300 focus:border-primary-500 focus:ring-2 focus:ring-primary-100"
                />
              </FormField>
            </div>

            <FormField label="Ghi chú" optional>
              <textarea
                v-model="form.notes"
                rows="2"
                placeholder="Ghi chú thêm..."
                class="w-full resize-none rounded-xl border border-gray-200 bg-white px-3.5 py-2.5 text-sm outline-none transition-[border-color,box-shadow] placeholder:text-gray-300 focus:border-primary-500 focus:ring-2 focus:ring-primary-100"
              />
            </FormField>
          </div>
        </div>

        <!-- No contract warning -->
        <div v-if="form.order_id && !hasOrderContract"
          class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4">
          <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-100">
            <svg class="h-4 w-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
          </div>
          <div>
            <p class="text-sm font-semibold text-amber-900">Đơn hàng chưa có hợp đồng bán</p>
            <p class="mt-0.5 text-xs text-amber-700">
              Đề nghị tạo hợp đồng bán trước khi xuất kho để đảm bảo đầy đủ chứng từ pháp lý.
              <Link :href="route('sales.contracts.create')" class="ml-1 font-medium underline">Tạo hợp đồng →</Link>
            </p>
          </div>
        </div>

        <!-- Cảnh báo khi đổi kho sau khi đã có items -->
        <div v-if="warehouseChangedWithItems && form.items.some(i => i.product_id)"
          class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4">
          <svg class="mt-0.5 h-4 w-4 shrink-0 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
          </svg>
          <p class="text-sm text-amber-800">
            Kho xuất đã thay đổi. Vui lòng chọn lại sản phẩm để kiểm tra tồn kho tại kho mới.
          </p>
        </div>

        <!-- ─── Section 2: Chi tiết hàng hóa ─── -->
        <div class="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
          <div class="flex items-center justify-between border-b border-gray-100 bg-gray-50/60 px-6 py-4">
            <div class="flex items-center gap-2.5">
              <div class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-100">
                <svg class="h-3.5 w-3.5 text-primary-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                </svg>
              </div>
              <h2 class="text-sm font-semibold text-gray-800">Chi tiết hàng hóa</h2>
              <span v-if="form.items.length"
                class="rounded-full bg-gray-200 px-2 py-0.5 text-xs font-semibold text-gray-600">
                {{ form.items.length }}
              </span>
            </div>
            <button
              type="button"
              @click="addRow"
              class="inline-flex items-center gap-1.5 rounded-lg border border-primary-200 bg-primary-50 px-3 py-1.5 text-xs font-semibold text-primary-700 transition hover:bg-primary-100"
            >
              <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4" />
              </svg>
              Thêm dòng
            </button>
          </div>

          <!-- Empty state -->
          <div v-if="!form.items.length" class="flex flex-col items-center gap-2.5 px-6 py-14 text-center">
            <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-gray-100">
              <svg class="h-7 w-7 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                  d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
              </svg>
            </div>
            <div>
              <p class="text-sm font-medium text-gray-600">Chưa có hàng hóa nào</p>
              <p class="mt-0.5 text-xs text-gray-400">
                {{ form.warehouse_id ? 'Nhấn "+ Thêm dòng" để thêm sản phẩm cần xuất.' : 'Vui lòng chọn kho xuất trước.' }}
              </p>
            </div>
          </div>

          <!-- Table -->
          <div v-else class="overflow-x-auto">
            <table class="min-w-full text-sm">
              <thead class="border-b border-gray-100">
                <tr class="bg-gray-50/60">
                  <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-400">Sản phẩm</th>
                  <th class="w-16 px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-400">ĐVT</th>
                  <th class="w-20 px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-400">SL</th>
                  <th class="w-32 px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-400" title="Giá trị hạch toán lấy theo giá vốn bình quân tại thời điểm xác nhận">Giá vốn dự kiến</th>
                  <th class="min-w-[220px] px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-400" title="TK Có = TK hàng tồn kho thực tế của sản phẩm — chỉ đọc">TK Nợ / TK Có</th>
                  <th class="w-32 px-3 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-400">Thành tiền</th>
                  <th class="w-8 px-3 py-3" />
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-50">
                <template v-for="(item, index) in form.items" :key="index">
                  <tr class="transition-colors hover:bg-blue-50/20">
                    <td class="px-5 py-2.5">
                      <ProductSearch
                        v-model="item.product_id"
                        :display-text="item._productDisplay"
                        :search-url="productSearchUrl"
                        :extra-params="productSearchParams"
                        :disabled="!form.warehouse_id"
                        :placeholder="!form.warehouse_id ? 'Chọn kho xuất trước' : '-- Tìm sản phẩm --'"
                        @select="opt => onProductSelect(index, opt)"
                        :has-error="!!form.errors[`items.${index}.product_id`]"
                      />
                    </td>
                    <td class="px-3 py-2.5">
                      <input
                        :value="item._unit"
                        type="text"
                        readonly
                        tabindex="-1"
                        class="w-full rounded-lg border border-gray-100 bg-gray-50 px-2.5 py-1.5 text-xs text-gray-500 outline-none"
                      />
                    </td>
                    <td class="px-3 py-2.5">
                      <input
                        v-model.number="item.quantity"
                        type="number"
                        min="1"
                        @change="onQuantityChange(index)"
                        class="w-full rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs text-right outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-100"
                        :class="[
                          form.errors[`items.${index}.quantity`] && 'border-red-400 bg-red-50/40',
                          !form.errors[`items.${index}.quantity`] && item._qtyOnHand !== null && item.quantity > item._qtyOnHand && 'border-amber-400 bg-amber-50/40',
                        ]"
                      />
                      <p v-if="item._qtyOnHand !== null"
                         class="mt-0.5 text-right text-xs"
                         :class="item.quantity > item._qtyOnHand ? 'font-semibold text-red-500' : 'text-gray-400'">
                        Tồn: {{ item._qtyOnHand }}
                      </p>
                    </td>
                    <td class="px-3 py-2.5">
                      <input
                        v-model.number="item.unit_price"
                        type="number"
                        min="0"
                        step="any"
                        readonly
                        tabindex="-1"
                        title="Giá vốn bình quân hệ thống — không sửa tay; giá trị hạch toán chốt khi xác nhận phiếu"
                        class="w-full cursor-default rounded-lg border bg-gray-50 px-2.5 py-1.5 text-xs text-right outline-none transition focus:ring-2"
                        :class="form.errors[`items.${index}.unit_price`]
                          ? 'border-red-400 bg-red-50/40 focus:border-red-400 focus:ring-red-100'
                          : item._stockSource === 'movement_fallback' && item.unit_price === 0
                            ? 'border-amber-400 bg-amber-50/40 focus:border-amber-400 focus:ring-amber-100'
                            : 'border-gray-200 focus:border-primary-500 focus:ring-primary-100'"
                      />
                      <p v-if="item._stockSource === 'movement_fallback' && item.unit_price === 0"
                         class="mt-0.5 text-right text-xs font-semibold text-amber-600">
                        Chưa xác định giá vốn
                      </p>
                    </td>
                    <td class="px-3 py-2.5 text-xs">
                      <template v-if="showLineAccounts">
                        <RemoteSearchSelect v-model="item.counter_account_code" :display-text="item._accountName ?? ''" :search-url="route('search.account-codes')"
                          :extra-params="{ detail_only: 1 }" :placeholder="`Nợ: theo TK chung${form.cost_account ? ' (' + form.cost_account + ')' : ''}`" :has-error="!!form.errors[`items.${index}.counter_account_code`]"
                          @change="opt => item._accountName = opt ? `${opt.code} - ${opt.label}` : ''" />
                        <p v-if="form.errors[`items.${index}.counter_account_code`]" class="mt-1 text-xs text-red-600">{{ form.errors[`items.${index}.counter_account_code`] }}</p>
                      </template>
                      <p v-else class="text-gray-700"><span class="text-gray-400">Nợ:</span> {{ lineAcc[index]?.debit_name ?? '—' }}</p>
                      <p class="mt-0.5 text-gray-500" title="TK hàng tồn kho thực tế của sản phẩm — không sửa trên phiếu"><span class="text-gray-400">Có:</span> {{ lineAcc[index]?.credit_name ?? '—' }}</p>
                      <LinePartnerPicker v-if="isManualPurpose" class="mt-1.5"
                        :rule="lineAcc[index]?.partner_type ? { type: lineAcc[index].partner_type, required: lineAcc[index].partner_required } : null"
                        v-model:type="item.partner_type" v-model:id="item.partner_id" v-model:name="item._partnerName"
                        :error="form.errors[`items.${index}.partner_id`] || form.errors[`items.${index}.partner_type`] || ''" />
                    </td>
                    <td class="px-3 py-2.5 text-right">
                      <p class="text-sm font-semibold text-gray-800">
                        {{ formatVnd(item.quantity * item.unit_price) }}
                      </p>
                    </td>
                    <td class="px-3 py-2.5 text-center">
                      <button
                        type="button"
                        @click="removeRow(index)"
                        class="rounded-lg p-1.5 text-gray-300 transition hover:bg-red-50 hover:text-red-500 focus:outline-none"
                        title="Xóa dòng"
                      >
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                      </button>
                    </td>
                  </tr>

                  <!-- Serial picker: chỉ hiển thị khi product.has_serial = true -->
                  <tr v-if="item._hasSerial && form.warehouse_id" class="bg-blue-50/40">
                    <td colspan="7" class="px-5 py-3">
                      <div class="flex items-start gap-3">
                        <span class="mt-0.5 shrink-0 text-xs font-semibold text-blue-700">
                          Serial <span class="font-normal text-gray-400">({{ item.serial_ids.length }}/{{ item.quantity }})</span>
                        </span>
                        <div v-if="availableSerials(index).length === 0" class="text-xs italic text-orange-600">
                          Sản phẩm quản lý serial nhưng chưa có serial khả dụng tại kho này
                        </div>
                        <div v-else class="flex flex-wrap gap-1.5">
                          <label
                            v-for="s in availableSerials(index)"
                            :key="s.id"
                            class="flex cursor-pointer select-none items-center gap-1.5 rounded-lg border px-2 py-1 text-xs transition"
                            :class="item.serial_ids.includes(s.id)
                              ? 'border-blue-600 bg-blue-600 text-white'
                              : 'border-gray-200 bg-white text-gray-700 hover:border-blue-400'"
                          >
                            <input
                              type="checkbox"
                              :value="s.id"
                              :checked="item.serial_ids.includes(s.id)"
                              @change="toggleSerial(index, s.id)"
                              class="hidden"
                            />
                            {{ s.serial_number }}
                          </label>
                        </div>
                      </div>
                      <p v-if="form.errors[`items.${index}.serial_ids`]" class="mt-1 text-xs text-red-600">
                        {{ form.errors[`items.${index}.serial_ids`] }}
                      </p>
                    </td>
                  </tr>
                </template>
              </tbody>
              <tfoot class="border-t-2 border-gray-100 bg-gray-50/40">
                <tr>
                  <td colspan="5" class="px-5 py-3.5 text-right text-sm font-bold text-gray-700">Tổng cộng</td>
                  <td class="px-3 py-3.5 text-right text-lg font-bold text-primary-700">{{ formatVnd(grandTotal) }}</td>
                  <td />
                </tr>
              </tfoot>
            </table>
          </div>

          <p v-if="form.errors.items"
            class="border-t border-red-100 bg-red-50 px-5 py-2.5 text-xs text-red-600">
            {{ form.errors.items }}
          </p>
          <div v-if="isManualPurpose" class="border-t border-gray-100 px-5 py-3">
            <label class="flex items-center gap-2 text-sm text-gray-700">
              <input type="checkbox" v-model="lineAccounts" /> Tùy chỉnh TK Nợ theo từng dòng hàng
            </label>
          </div>
        </div>

        <VoucherPreviewPanel :url="route('warehouse.stock-exits.preview')" :payload="previewPayload" />

        <div v-if="form.errors.confirm" class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
          Chưa xác nhận được, phiếu chưa được lưu: {{ form.errors.confirm }}
        </div>

        <!-- AVCO sync warning -->
        <div v-if="hasFallbackItems"
             class="flex flex-wrap items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3">
          <svg class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
          </svg>
          <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-amber-800">Cần đồng bộ tồn kho/AVCO trước khi xuất</p>
            <p class="mt-0.5 text-xs text-amber-700">
              Một số sản phẩm có tồn kho thực tế nhưng chưa có bản ghi AVCO tại kho này.
              Bấm nút bên cạnh để xem chi tiết và đồng bộ ngay.
            </p>
          </div>
          <button
            type="button"
            @click="openAvcoSyncModal"
            :disabled="avcoPreviewLoading"
            class="shrink-0 inline-flex items-center gap-1.5 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-amber-700 disabled:opacity-60"
          >
            <svg v-if="avcoPreviewLoading" class="h-3.5 w-3.5 animate-spin" fill="none" viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
            </svg>
            <svg v-else class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
            </svg>
            Đồng bộ AVCO cho kho này
          </button>
        </div>

        <!-- Action bar -->
        <div class="flex items-center gap-3 pb-2 flex-wrap">
          <button
            v-if="canConfirm"
            type="button"
            :disabled="form.processing || hasFallbackItems"
            class="erp-btn-secondary"
            @click="submit(true)"
          >
            Lưu &amp; Xác nhận
          </button>
          <button
            v-if="canPost"
            type="button"
            :disabled="form.processing || hasFallbackItems"
            class="erp-btn-success"
            @click="submit(true, true)"
          >
            Lưu, xác nhận &amp; ghi sổ
          </button>
          <button
            type="submit"
            :disabled="form.processing || hasFallbackItems"
            class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60"
          >
            <svg v-if="form.processing" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
            </svg>
            {{ form.processing ? 'Đang lưu...' : 'Lưu nháp' }}
          </button>
          <Link
            :href="route('warehouse.stock-exits.index')"
            class="rounded-xl border border-gray-200 px-5 py-2.5 text-sm font-medium text-gray-600 transition hover:bg-gray-50"
          >
            Hủy
          </Link>
        </div>
      </form>
    </div>

    <!-- AVCO Sync Modal -->
    <Modal :show="showAvcoModal" max-width="2xl" @close="showAvcoModal = false">
      <template #title>
        Đồng bộ AVCO — {{ avcoPreview?.warehouse ?? '...' }}
      </template>

      <!-- Loading -->
      <div v-if="avcoPreviewLoading" class="flex items-center justify-center py-10 text-sm text-gray-500">
        <svg class="mr-2 h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
        </svg>
        Đang kiểm tra tồn kho...
      </div>

      <!-- Preview table -->
      <template v-else-if="avcoPreview?.items?.length">
        <p class="mb-3 text-sm text-gray-600">
          Hệ thống sẽ rebuild <strong>inventory_balances</strong> cho {{ avcoPreview.items.length }} sản phẩm bên dưới.
          Nguồn giá vốn theo thứ tự: phiếu nhập kho → tồn đầu kỳ → giá vốn sản phẩm. Không sửa chứng từ gốc.
        </p>
        <!-- Amber warning nếu có sản phẩm dùng giá vốn từ danh mục -->
        <div v-if="avcoPreview.needs_confirm" class="mb-3 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <svg class="mt-0.5 h-3.5 w-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
            <path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd" />
          </svg>
          <span>Một số sản phẩm dùng <strong>giá vốn từ danh mục sản phẩm (cost_price)</strong> — đây là giá đã gồm VAT, không phải từ chứng từ nhập kho thực tế. Kiểm tra lại giá vốn đề xuất trước khi áp dụng.</span>
        </div>

        <div class="overflow-x-auto rounded-xl border border-gray-200">
          <table class="min-w-full text-xs">
            <thead class="bg-gray-50 border-b border-gray-200">
              <tr>
                <th class="text-left px-3 py-2 font-semibold text-gray-600">Mã SP</th>
                <th class="text-left px-3 py-2 font-semibold text-gray-600">Tên SP</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">SL movement</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">SL AVCO hiện tại</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Giá vốn đề xuất</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Giá trị đề xuất</th>
                <th class="text-left px-3 py-2 font-semibold text-gray-600">Nguồn giá vốn</th>
                <th class="text-center px-3 py-2 font-semibold text-gray-600">Trạng thái</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="item in avcoPreview.items" :key="item.product_id"
                  :class="item.can_apply ? 'bg-white' : 'bg-red-50'">
                <td class="px-3 py-2 font-mono text-primary-700">{{ item.product_code }}</td>
                <td class="px-3 py-2 text-gray-800">{{ item.product_name }}</td>
                <td class="px-3 py-2 text-right">{{ item.movement_qty.toLocaleString('vi-VN') }}</td>
                <td class="px-3 py-2 text-right text-gray-400">{{ item.balance_qty_before.toLocaleString('vi-VN') }}</td>
                <td class="px-3 py-2 text-right font-medium">
                  {{ item.can_apply ? new Intl.NumberFormat('vi-VN').format(item.suggested_avg_cost) + ' ₫' : '—' }}
                </td>
                <td class="px-3 py-2 text-right font-medium">
                  {{ item.can_apply ? new Intl.NumberFormat('vi-VN').format(item.suggested_value) + ' ₫' : '—' }}
                </td>
                <td class="px-3 py-2">
                  <span v-if="item.source_type === 'stock_entry'"
                    class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700">
                    Phiếu nhập kho
                  </span>
                  <span v-else-if="item.source_type === 'opening_balance'"
                    class="inline-flex items-center rounded-full bg-purple-50 px-2 py-0.5 text-xs font-medium text-purple-700">
                    Tồn đầu kỳ
                  </span>
                  <span v-else-if="item.source_type === 'product_cost'"
                    class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">
                    Giá vốn SP
                  </span>
                  <span v-else class="text-gray-400">—</span>
                </td>
                <td class="px-3 py-2 text-center">
                  <span v-if="item.can_apply && !item.needs_confirm"
                    class="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700">
                    Có thể áp dụng
                  </span>
                  <span v-else-if="item.can_apply && item.needs_confirm"
                    class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700"
                    :title="item.warnings.join('; ')">
                    Cần xác nhận
                  </span>
                  <span v-else
                    class="inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700"
                    :title="item.warnings.join('; ')">
                    Không áp dụng được
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Warnings -->
        <div v-if="avcoPreview.items.some(i => i.warnings.length)" class="mt-3 space-y-1">
          <template v-for="item in avcoPreview.items.filter(i => i.warnings.length)" :key="item.product_id">
            <p :class="item.needs_confirm ? 'text-xs text-amber-700' : 'text-xs text-red-600'">
              <strong>{{ item.product_code }}:</strong> {{ item.warnings.join('; ') }}
            </p>
          </template>
        </div>

        <!-- Apply result -->
        <div v-if="avcoApplyResult" class="mt-3 rounded-lg border px-4 py-3 text-sm"
             :class="avcoApplyResult.success ? 'border-green-200 bg-green-50 text-green-800' : 'border-red-200 bg-red-50 text-red-800'">
          <span v-if="avcoApplyResult.success">
            ✓ Đã rebuild {{ avcoApplyResult.rebuilt }} sản phẩm thành công.
            <span v-if="avcoApplyResult.failed"> {{ avcoApplyResult.failed }} sản phẩm bỏ qua.</span>
          </span>
          <span v-else>Đồng bộ thất bại — kiểm tra log để biết chi tiết.</span>
        </div>
      </template>

      <!-- No items -->
      <div v-else-if="avcoPreview && !avcoPreview.items?.length" class="py-8 text-center text-sm text-gray-400">
        Không có sản phẩm nào cần đồng bộ.
      </div>

      <template #footer>
        <button type="button" @click="showAvcoModal = false" class="erp-btn-secondary">Đóng</button>
        <button
          v-if="avcoPreview?.can_apply && !avcoApplyResult?.success"
          type="button"
          @click="applyAvcoSync"
          :disabled="avcoApplyLoading"
          :class="avcoPreview?.needs_confirm
            ? 'inline-flex items-center rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-700 disabled:opacity-60'
            : 'erp-btn-primary'"
        >
          <svg v-if="avcoApplyLoading" class="mr-1.5 h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
          </svg>
          {{ avcoApplyLoading ? 'Đang áp dụng...' : (avcoPreview?.needs_confirm ? 'Áp dụng (xác nhận dùng giá vốn SP)' : 'Áp dụng đồng bộ') }}
        </button>
      </template>
    </Modal>
  </AppLayout>
</template>

<script setup>
import { computed, ref, watch, onMounted } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Components/Layout/AppLayout.vue';
import FormField from '@/Components/Shared/FormField.vue';
import ProductSearch from '@/Components/Shared/ProductSearch.vue';
import SearchableSelect from '@/Components/Shared/SearchableSelect.vue';
import RemoteSearchSelect from '@/Components/Shared/RemoteSearchSelect.vue';
import { useCurrency } from '@/composables/useCurrency';
import Modal from '@/Components/Shared/Modal.vue';
import VoucherPreviewPanel from '@/Components/Shared/VoucherPreviewPanel.vue';
import LinePartnerPicker from '@/Components/Shared/LinePartnerPicker.vue';

const props = defineProps({
  nextCode: String,
  warehouses: Array,
  serials: Array,
  orders: { type: Array, default: () => [] },
  usageTypes: { type: Array, default: () => [] },
  issuePurposes: { type: Array, default: () => [] },
  exit: { type: Object, default: null },
  prefillOrderId: { type: Number, default: null },
  prefillWarehouseId: { type: Number, default: null },
  prefillProjectId: { type: Number, default: null },
  prefillIssuePurpose: { type: String, default: null },
  canConfirm: { type: Boolean, default: false },
  canPost: { type: Boolean, default: false },
});

// Kho đích cho project_transfer (lọc bỏ kho nguồn)
const toWarehouseOptions = computed(() =>
  (props.warehouses ?? [])
    .filter(w => w.id !== form.warehouse_id)
    .map(w => ({ value: w.id, code: w.code ?? '', label: w.name }))
);

// Các issue_purpose gắn với dự án
const isProjectPurpose = computed(() =>
  form.issue_purpose === 'project_cost' || form.issue_purpose === 'project_transfer'
);

const { formatVnd } = useCurrency();

const warehouseOptions = computed(() =>
  (props.warehouses ?? []).map(w => ({ value: w.id, code: w.code ?? '', label: w.name }))
);

// Populated dynamically when order is prefilled from backend API
const selectedCustomerDisplay = ref('');

const initialCustomerDisplay = computed(() =>
  selectedCustomerDisplay.value
  || (props.exit?.customer_code && props.exit?.customer_name
    ? `${props.exit.customer_code} - ${props.exit.customer_name}`
    : (props.exit?.customer_name ?? ''))
);

// Populated when project is auto-filled from order or prefillProjectId
const selectedProjectDisplay = ref('');

const initialProjectDisplay = computed(() =>
  selectedProjectDisplay.value
  || (props.exit?.project_code && props.exit?.project_name
    ? `${props.exit.project_code} - ${props.exit.project_name}`
    : (props.exit?.project_name ?? ''))
);

const today = new Date().toISOString().slice(0, 10);

const form = useForm({
  code:                props.exit?.code              ?? props.nextCode ?? '',
  exit_date:           props.exit?.exit_date         ?? today,
  posting_date:        props.exit?.posting_date      ?? props.exit?.exit_date ?? today,
  cost_account:        props.exit?.cost_account      ?? null,
  warehouse_id:        props.exit?.warehouse_id      ?? '',
  to_warehouse_id:     props.exit?.to_warehouse_id   ?? null,
  customer_id:         props.exit?.customer_id       ?? null,
  order_id:            props.exit?.order_id          ?? null,
  purchase_order_ids:  props.exit?.purchase_order_ids ?? [],
  item_usage_type:     props.exit?.item_usage_type   ?? 'commercial',
  issue_purpose:       props.exit?.issue_purpose     ?? (props.exit?.item_usage_type === 'project' ? 'project_cost' : ''),
  project_id:          props.exit?.project_id        ?? null,
  reason:              props.exit?.reason            ?? '',
  notes:               props.exit?.notes             ?? '',
  items: props.exit?.items?.map(item => ({
    product_id:      item.product_id,
    order_item_id:   item.order_item_id ?? null,
    quantity:        item.quantity,
    unit_price:      item.unit_price,
    serial_ids:      item.serial_ids ?? [],
    counter_account_code: item.counter_account_code ?? null,
    _accountName:    item.counter_account_name ?? '',
    partner_type:    item.partner_type ?? null,
    partner_id:      item.partner_id ?? null,
    _partnerName:    item.partner_name ?? '',
    _productDisplay: item.product_code ? `${item.product_code} - ${item.product_name}` : (item.product_name ?? ''),
    _unit:           item.product_unit ?? '',
    _qtyOnHand:      null,
    _hasSerial:      item.has_serial ?? false,
    _stockSource:    null,
  })) ?? [],
});

// URL search sản phẩm: dùng warehouse-products nếu đã chọn kho, fallback về search.products
const productSearchUrl = computed(() =>
  form.warehouse_id
    ? window.route('search.warehouse-products')
    : window.route('search.products')
);

// PO IDs được chọn để lọc lô hàng (multi-PO filter)
const selectedPoIds = ref(Array.isArray(props.exit?.purchase_order_ids) ? [...props.exit.purchase_order_ids] : []);

// Extra params cho ProductSearch: luôn gửi warehouse_id khi có
// Gửi project_id cho project_cost (để merge lots + AVCO); không gửi cho project_transfer
const productSearchParams = computed(() => {
  const params = {};
  if (form.warehouse_id) params.warehouse_id = form.warehouse_id;
  if (form.issue_purpose === 'project_cost' && form.project_id) params.project_id = form.project_id;
  return params;
});

// Flag cảnh báo khi user đổi kho sau khi đã có items
const warehouseChangedWithItems = ref(false);

const customerOrders = computed(() =>
  form.customer_id
    ? props.orders.filter(o => o.customer_id === form.customer_id)
    : props.orders
);

const selectedOrder = computed(() =>
  form.order_id ? props.orders.find(o => o.id === form.order_id) : null
);

const selectedOrderItems = computed(() => selectedOrder.value?.items ?? []);

const hasOrderContract = computed(() =>
  !form.order_id || (selectedOrder.value?.has_contract ?? true)
);

// Items được prefill từ movement fallback (AVCO chưa init tại kho này)
const hasFallbackItems = computed(() =>
  form.items.some(i => i._stockSource === 'movement_fallback')
);

// Product IDs cần đồng bộ AVCO (movement_fallback, chưa có giá vốn)
const fallbackProductIds = computed(() => {
  const ids = form.items
    .filter(i => i._stockSource === 'movement_fallback' && i.product_id)
    .map(i => i.product_id);
  return [...new Set(ids)];
});

// AVCO sync modal state
const showAvcoModal      = ref(false);
const avcoPreview        = ref(null);
const avcoPreviewLoading = ref(false);
const avcoApplyLoading   = ref(false);
const avcoApplyResult    = ref(null);

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const openAvcoSyncModal = async () => {
  if (!form.warehouse_id || fallbackProductIds.value.length === 0) return;
  showAvcoModal.value      = true;
  avcoPreviewLoading.value = true;
  avcoPreview.value        = null;
  avcoApplyResult.value    = null;
  try {
    const res = await fetch(route('warehouse.stock-exits.reconcile-avco-preview'), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify({ warehouse_id: form.warehouse_id, product_ids: fallbackProductIds.value }),
    });
    avcoPreview.value = await res.json();
  } catch {
    avcoPreview.value = { success: false, items: [], can_apply: false };
  } finally {
    avcoPreviewLoading.value = false;
  }
};

const applyAvcoSync = async () => {
  if (!avcoPreview.value?.can_apply) return;
  avcoApplyLoading.value = true;
  avcoApplyResult.value  = null;
  try {
    const res = await fetch(route('warehouse.stock-exits.reconcile-avco-apply'), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify({ warehouse_id: form.warehouse_id, product_ids: fallbackProductIds.value }),
    });
    const data = await res.json();
    avcoApplyResult.value = data;

    if (data.success) {
      // Reload AVCO costs → cập nhật unit_price + _hasSerial cho tất cả items
      const pIds = form.items.map(i => i.product_id).filter(Boolean);
      await fetchAndApplyAvcoCosts(pIds, true);

      // Cập nhật _stockSource cho sản phẩm đã rebuild thành công
      const rebuilt = data.results ?? {};
      form.items.forEach(item => {
        if (item._stockSource === 'movement_fallback' && rebuilt[item.product_id]?.success) {
          item._stockSource = 'avco';
        }
      });

      // Đóng modal nếu không còn lỗi
      if (data.failed === 0) showAvcoModal.value = false;
    }
  } catch {
    avcoApplyResult.value = { success: false, rebuilt: 0, failed: 1 };
  } finally {
    avcoApplyLoading.value = false;
  }
};

// POs duy nhất có sẵn trong các lô dự án (dùng để hiển thị bộ lọc)
const availablePurchaseOrders = computed(() => {
  const seen = new Set();
  const result = [];
  for (const lotGroup of availableLots.value) {
    for (const l of lotGroup.lots) {
      if (l.purchase_order_id && !seen.has(l.purchase_order_id)) {
        seen.add(l.purchase_order_id);
        result.push({ id: l.purchase_order_id, code: l.purchase_order_code });
      }
    }
  }
  return result;
});

// Lô hàng sau khi lọc theo PO được chọn
const filteredLots = computed(() => {
  if (!selectedPoIds.value.length) return availableLots.value;
  return availableLots.value
    .map(lot => {
      const lots = lot.lots.filter(l => !l.purchase_order_id || selectedPoIds.value.includes(l.purchase_order_id));
      const available_qty = lots.reduce((s, l) => s + l.available_qty, 0);
      return { ...lot, lots, available_qty };
    })
    .filter(lot => lot.available_qty > 0);
});

// Nạp hàng từ lô FIFO vào bảng hàng xuất
const loadItemsFromLots = () => {
  const poIds = selectedPoIds.value.length > 0
    ? selectedPoIds.value
    : availablePurchaseOrders.value.map(po => po.id);
  form.purchase_order_ids = poIds;

  const newItems = filteredLots.value.map(lot => {
    // Tính giá vốn bình quân gia quyền từ các lô sẵn có (FIFO weighted avg)
    const totalAvailQty  = lot.lots.reduce((s, l) => s + l.available_qty, 0);
    const totalCostValue = lot.lots.reduce((s, l) => s + l.available_qty * (l.unit_cost ?? 0), 0);
    const avgUnitCost    = totalAvailQty > 0 ? totalCostValue / totalAvailQty : 0;

    return {
      product_id:      lot.product_id,
      order_item_id:   null,
      quantity:        Math.max(1, Math.floor(lot.available_qty)),
      unit_price:      avgUnitCost,
      serial_ids:      [],
      _productDisplay: lot.product_code ? `${lot.product_code} - ${lot.product_name}` : (lot.product_name ?? ''),
      _unit:           lot.unit ?? '',
      _qtyOnHand:      lot.available_qty,
    };
  });
  if (newItems.length) form.items = newItems;
};

const onUsageTypeChange = () => {
  if (form.item_usage_type !== 'project') {
    form.project_id = null;
  }
};

const availableLots = ref([]);
const lotsLoading = ref(false);

const fetchAvailableLots = async () => {
  if (form.issue_purpose !== 'project_cost' || !form.project_id || !form.warehouse_id) {
    availableLots.value = [];
    return;  // Không load lots cho project_transfer (dùng AVCO kho chung)
  }
  lotsLoading.value = true;
  try {
    const url = route('warehouse.stock-exits.available-lots') + `?project_id=${form.project_id}&warehouse_id=${form.warehouse_id}`;
    const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    const data = await res.json();
    availableLots.value = data.lots ?? [];
  } catch {
    availableLots.value = [];
  } finally {
    lotsLoading.value = false;
  }
};

watch([() => form.project_id, () => form.warehouse_id], fetchAvailableLots);

// Khi lots load xong, cập nhật _qtyOnHand cho các dòng hiện có (edit mode)
watch(availableLots, (lots) => {
  if (!lots.length) return;
  form.items.forEach(item => {
    const lot = lots.find(l => l.product_id === item.product_id);
    if (lot) item._qtyOnHand = lot.available_qty;
  });
});

const onIssuePurposeChange = () => {
  const isProject = form.issue_purpose === 'project_cost' || form.issue_purpose === 'project_transfer';
  form.item_usage_type = isProject ? 'project' : 'commercial';
  if (!isProject) {
    form.project_id = null;
    selectedProjectDisplay.value = '';
    form.to_warehouse_id = null;
    form.purchase_order_ids = [];
    selectedPoIds.value = [];
    availableLots.value = [];
  } else {
    form.order_id = null;
    if (form.issue_purpose !== 'project_transfer') {
      form.to_warehouse_id = null;
    }
  }
  form.items.forEach(item => { item._qtyOnHand = null; });
};

const onCustomerChange = () => {
  if (form.order_id) {
    const valid = customerOrders.value.some(o => o.id === form.order_id);
    if (!valid) { form.order_id = null; form.items = []; }
  }
};

const onOrderChange = async () => {
  if (!form.order_id) return;
  const order = props.orders.find(o => o.id === form.order_id);
  if (!order) return;
  form.customer_id = order.customer_id;
  if (order.project_id) {
    form.project_id = order.project_id;
    form.issue_purpose = 'project_cost';
    form.item_usage_type = 'project';
    selectedProjectDisplay.value = order.project_code
      ? `${order.project_code} - ${order.project_name}`
      : (order.project_name ?? '');
  }
  const filled = order.items
    .filter(i => i.remaining > 0)
    .map(i => ({
      product_id:      i.product_id,
      order_item_id:   i.id,
      quantity:        i.remaining,
      unit_price:      0, // sẽ được điền từ AVCO bên dưới
      serial_ids:      [],
      _productDisplay: i.product_name ?? '',
      _unit:           i.unit ?? '',
      _qtyOnHand:      null,
    }));
  if (filled.length) {
    form.items = filled;
    // Lấy giá vốn AVCO từ server để điền vào unit_price
    if (form.warehouse_id) {
      await fetchAndApplyAvcoCosts(filled.map(i => i.product_id));
    }
  }
};

// Gọi API lấy giá vốn AVCO cho danh sách sản phẩm tại kho đã chọn
// forceQty=true: luôn cập nhật _qtyOnHand (dùng khi đổi kho)
const fetchAndApplyAvcoCosts = async (productIds, forceQty = false) => {
  if (!form.warehouse_id || !productIds.length) return;
  try {
    const params = new URLSearchParams({ warehouse_id: form.warehouse_id });
    productIds.forEach(id => params.append('product_ids[]', id));
    const url = route('warehouse.stock-exits.avco-costs') + '?' + params.toString();
    const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) return;
    const data = await res.json();
    const costs = data.data ?? {};
    form.items.forEach(item => {
      const info = costs[item.product_id];
      if (info) {
        item.unit_price = info.avg_cost;
        if (forceQty || item._qtyOnHand === null) item._qtyOnHand = info.qty_on_hand ?? 0;
        if (info.has_serial !== undefined) item._hasSerial = info.has_serial;
      }
    });
  } catch {
    // silent fail — backend resolves at confirm time via AVCO
  }
};

/**
 * Gọi backend API để lấy dữ liệu prefill cho phiếu xuất từ đơn hàng + kho cụ thể.
 * Dùng cùng logic AVCO + movement fallback như Order Show để đảm bảo tồn kho khớp.
 */
const fetchPrefillFromOrder = async () => {
  try {
    const params = new URLSearchParams({
      order_id:     props.prefillOrderId,
      warehouse_id: props.prefillWarehouseId,
    });
    if (props.prefillProjectId) params.set('project_id', props.prefillProjectId);
    if (props.prefillIssuePurpose) params.set('issue_purpose', props.prefillIssuePurpose);
    const url = route('warehouse.stock-exits.prefill-from-order') + '?' + params.toString();
    const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) return;
    const data = await res.json();

    // Điền header từ response
    form.order_id        = data.order_id;
    form.customer_id     = data.customer_id;
    form.project_id      = data.project_id ?? null;
    form.issue_purpose   = data.issue_purpose ?? 'sale_delivery';
    form.item_usage_type = (data.issue_purpose === 'project_cost' || data.issue_purpose === 'project_transfer')
      ? 'project'
      : 'commercial';

    // Display text cho RemoteSearchSelect
    selectedCustomerDisplay.value = data.customer_code
      ? `${data.customer_code} - ${data.customer_name}`
      : (data.customer_name ?? '');
    if (data.project_id) {
      selectedProjectDisplay.value = data.project_code
        ? `${data.project_code} - ${data.project_name}`
        : (data.project_name ?? '');
    }

    // Điền items — service đã tính suggested_exit_qty = min(remaining, available_at_warehouse)
    if (data.items?.length) {
      form.items = data.items.map(i => ({
        product_id:      i.product_id,
        order_item_id:   i.sales_order_item_id,
        quantity:        i.suggested_exit_qty,
        unit_price:      i.unit_cost,
        serial_ids:      [],
        _productDisplay: i.product_code ? `${i.product_code} - ${i.product_name}` : (i.product_name ?? ''),
        _unit:           i.unit ?? '',
        _qtyOnHand:      i.available_qty_at_selected_warehouse,
        _stockSource:    i.stock_source,
        _hasSerial:      i.has_serial ?? false,
      }));
    }
  } catch {
    // silent fail — user can add items manually
  }
};

// Auto-select kho/đơn hàng/dự án khi mở tạo phiếu từ gợi ý giao hàng
// URL params: ?order_id=X&warehouse_id=Y&project_id=P&issue_purpose=project_cost
onMounted(async () => {
  if (props.prefillWarehouseId && !props.exit) {
    form.warehouse_id = props.prefillWarehouseId;
  }
  if (props.prefillProjectId && !props.exit && !props.prefillOrderId) {
    // Prefill project trực tiếp (không qua order) — đặt mục đích project_cost
    form.project_id = props.prefillProjectId;
    form.issue_purpose = 'project_cost';
    form.item_usage_type = 'project';
  }
  if (props.prefillOrderId && !props.exit) {
    if (props.prefillWarehouseId) {
      // Kho nguồn đã xác định → dùng backend API (cùng logic tồn kho với Order Show)
      await fetchPrefillFromOrder();
    } else {
      // Chỉ prefill order (không rõ kho) → dùng client-side onOrderChange
      const order = props.orders.find(o => o.id === props.prefillOrderId);
      if (order) {
        form.order_id = order.id;
        if (!order.project_id) {
          form.item_usage_type = 'commercial';
          form.issue_purpose   = 'sale_delivery';
        }
        await onOrderChange();
      }
    }
  }
});

const addRow = () => {
  form.items.push({ product_id: null, order_item_id: null, quantity: 1, unit_price: 0, serial_ids: [], _productDisplay: '', _unit: '', _qtyOnHand: null, _hasSerial: false, _stockSource: null });
};

const removeRow = (index) => {
  form.items.splice(index, 1);
};

const onWarehouseChange = async () => {
  if (form.items.some(i => i.product_id)) {
    warehouseChangedWithItems.value = true;
  }
  form.items.forEach(item => {
    item.serial_ids = [];
    item._qtyOnHand = null;
  });
  availableLots.value = [];
  // Reload tồn kho tại kho mới cho các dòng đã có sản phẩm
  const pIds = form.items.filter(i => i.product_id).map(i => i.product_id);
  if (pIds.length) await fetchAndApplyAvcoCosts(pIds, true);
};

const onProductSelect = (index, opt) => {
  if (!opt) {
    form.items[index]._qtyOnHand = null;
    return;
  }
  form.items[index]._productDisplay = opt.code ? `${opt.code} - ${opt.label}` : opt.label;
  form.items[index]._unit = opt.unit ?? '';
  form.items[index]._qtyOnHand = opt.qty ?? null;
  // Giá vốn bình quân (AVCO hoặc tính từ lô dự án) — không dùng giá bán
  form.items[index].unit_price = Number(opt.avg_cost ?? 0);
  form.items[index].serial_ids = [];
  form.items[index]._hasSerial = opt.has_serial ?? false;
};

const onQuantityChange = (index) => {
  const item = form.items[index];
  if (item.serial_ids.length > item.quantity) {
    item.serial_ids.splice(item.quantity);
  }
};

const availableSerials = (index) => {
  const item = form.items[index];
  if (!item.product_id || !form.warehouse_id) return [];
  const usedElsewhere = new Set(
    form.items.filter((_, i) => i !== index).flatMap(r => r.serial_ids)
  );
  return (props.serials ?? []).filter(
    s => s.product_id === item.product_id &&
         s.warehouse_id === form.warehouse_id &&
         !usedElsewhere.has(s.id)
  );
};

const toggleSerial = (index, serialId) => {
  const item = form.items[index];
  const pos = item.serial_ids.indexOf(serialId);
  if (pos >= 0) {
    item.serial_ids.splice(pos, 1);
  } else {
    item.serial_ids.push(serialId);
  }
};


const grandTotal = computed(() =>
  form.items.reduce((sum, item) => sum + (item.quantity * item.unit_price), 0)
);

// ── MANUAL_INVENTORY_TRANSACTION_V1: TK Nợ tự chọn, ngày hạch toán, xem trước, Lưu & Xác nhận ──
const MANUAL_PURPOSES = ['other', 'internal_use'];
const isManualPurpose = computed(() => MANUAL_PURPOSES.includes(form.issue_purpose));
const costAccountName = ref(props.exit?.cost_account_name ?? '');
const lineAccounts = ref(!!props.exit?.items?.some(i => i.counter_account_code));
const showLineAccounts = computed(() => isManualPurpose.value && lineAccounts.value);

const postingTouched = ref(!!props.exit && props.exit.posting_date !== props.exit.exit_date);
watch(() => form.exit_date, d => { if (!postingTouched.value) form.posting_date = d; });
const postingDiffMonth = computed(() => (form.posting_date || '').slice(0, 7) !== (form.exit_date || '').slice(0, 7));

function payload(d) {
  const manual = MANUAL_PURPOSES.includes(d.issue_purpose);
  return {
    ...d,
    cost_account: manual ? d.cost_account : null,
    items: d.items.map(it => ({
      ...it,
      counter_account_code: manual && lineAccounts.value ? (it.counter_account_code ?? null) : null,
      partner_type: manual ? (it.partner_type ?? null) : null,
      partner_id: manual ? (it.partner_id ?? null) : null,
    })),
  };
}

// UAT_PHASE_2: TK Nợ/Có từng dòng (backend tính, cùng logic bút toán) + đối tượng kế toán theo cấu hình TK Nợ
const lineAcc = ref([]);
let lineAccTimer = null;
async function loadLineAccounts() {
  const d = payload(form.data());
  try {
    const res = await window.axios.post(route('warehouse.stock-exits.line-accounts'), {
      issue_purpose: d.issue_purpose || null, item_usage_type: d.item_usage_type, cost_account: d.cost_account,
      warehouse_id: d.warehouse_id || null,
      items: d.items.map(it => ({ product_id: it.product_id, counter_account_code: it.counter_account_code })),
    });
    lineAcc.value = res.data.lines ?? [];
  } catch { lineAcc.value = []; }
}
watch(() => JSON.stringify([form.issue_purpose, form.cost_account, lineAccounts.value,
  form.items.map(i => [i.product_id, i.counter_account_code])]), () => {
  clearTimeout(lineAccTimer);
  lineAccTimer = setTimeout(loadLineAccounts, 300);
}, { immediate: true });

const previewPayload = () => payload(form.data());

const submit = (confirm = false, post = false) => {
  const msg = post
    ? 'Lưu, xác nhận và GHI SỔ phiếu xuất? Hệ thống trừ tồn kho, tính giá vốn và ghi sổ bút toán ngay (không qua bước duyệt bút toán).'
    : 'Lưu và xác nhận phiếu xuất? Hệ thống sẽ trừ tồn kho, tính giá vốn và tạo bút toán nháp chờ kế toán ghi sổ.';
  if (confirm === true && !window.confirm(msg)) return;
  form.transform(d => ({ ...payload(d), confirm: confirm === true, post: post === true }));
  if (props.exit) {
    form.put(route('warehouse.stock-exits.update', props.exit.id));
  } else {
    form.post(route('warehouse.stock-exits.store'));
  }
};
</script>

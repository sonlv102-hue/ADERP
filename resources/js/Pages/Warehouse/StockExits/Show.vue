<template>
  <AppLayout>
    <div class="space-y-6">
      <div class="flex items-center justify-between flex-wrap gap-y-3">
        <div class="flex items-center gap-3">
          <Link :href="route('warehouse.stock-exits.index')" class="text-gray-500 hover:text-gray-700">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
            </svg>
          </Link>
          <h1 class="text-2xl font-bold text-gray-900">{{ exit.code }}</h1>
          <StatusBadge :color="exit.status_color">{{ exit.status_label }}</StatusBadge>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
          <a :href="route('warehouse.stock-exits.pdf', exit.id)" target="_blank"
            class="flex items-center gap-1.5 px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
            </svg>
            In phiếu
          </a>
          <Link v-if="exit.status === 'draft'" :href="route('warehouse.stock-exits.edit', exit.id)"
            class="flex items-center gap-1.5 px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
            </svg>
            Sửa
          </Link>
          <button v-if="exit.status === 'draft'" @click="confirmExit"
            class="bg-primary-600 hover:bg-primary-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
            Xác nhận
          </button>
          <button v-if="exit.status === 'draft' || (exit.status === 'confirmed' && !postedLocked)" @click="cancelExit"
            class="px-4 py-2 border border-orange-300 text-orange-700 rounded-lg text-sm font-medium hover:bg-orange-50">
            Hủy phiếu
          </button>
          <button v-if="exit.status === 'confirmed' && exit.can_recall && !postedLocked" @click="recallExit" class="erp-btn-secondary"
            title="Đảo kho, giá vốn và bút toán, đưa phiếu về nháp để sửa (giữ nguyên mã phiếu)">
            Thu hồi để sửa
          </button>
          <span v-if="exit.status === 'confirmed' && postedLocked" class="self-center text-xs text-gray-500"
            title="Thu hồi, hủy hoặc sửa ngày phiếu đã ghi sổ cần quyền ghi sổ bút toán và quản lý kế toán">
            Bút toán đã ghi sổ — cần quyền kế toán để thu hồi/hủy
          </span>
          <button v-if="isAdmin && exit.status === 'confirmed' && !postedLocked" @click="openEditDateModal"
            class="flex items-center gap-1.5 px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
            Sửa ngày xuất kho
          </button>
          <button v-if="['draft','cancelled'].includes(exit.status) && !exit.was_ever_confirmed" @click="showDeleteModal = true"
            class="px-4 py-2 border border-red-400 text-red-600 rounded-lg text-sm font-medium hover:bg-red-50">
            Xóa
          </button>
        </div>
      </div>

      <Teleport to="body">
        <div v-if="showDeleteModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
          <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6">
            <h3 class="text-base font-semibold text-gray-900 mb-2">Xóa phiếu xuất kho</h3>
            <p class="text-sm text-gray-600 mb-5">
              Bạn có chắc muốn <strong class="text-red-600">xóa vĩnh viễn</strong> phiếu
              <strong>{{ exit.code }}</strong>? Thao tác này không thể hoàn tác.
            </p>
            <div class="flex justify-end gap-2">
              <button @click="showDeleteModal = false"
                class="px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">Hủy</button>
              <button @click="doDelete"
                class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-sm font-medium">Xóa phiếu</button>
            </div>
          </div>
        </div>

        <div v-if="showConfirmModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
          <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6">
            <div class="flex items-start gap-3 mb-4">
              <div class="flex-shrink-0 w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center">
                <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                </svg>
              </div>
              <div>
                <h3 class="text-base font-semibold text-gray-900">Đơn hàng chưa có hợp đồng</h3>
                <p class="text-sm text-gray-600 mt-1">
                  Đơn hàng <strong>{{ exit.order?.code }}</strong> chưa có hợp đồng bán hiệu lực.
                  Xuất kho khi chưa có hợp đồng có thể gây rủi ro về chứng từ pháp lý và thu hồi công nợ.
                </p>
              </div>
            </div>
            <p class="text-sm font-medium text-gray-800 mb-4">Bạn có chắc muốn tiếp tục xác nhận xuất kho?</p>
            <div class="flex justify-end gap-2">
              <button @click="showConfirmModal = false"
                class="px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">Quay lại</button>
              <button @click="doConfirmExit"
                class="px-4 py-2 bg-primary-600 hover:bg-primary-700 text-white rounded-lg text-sm font-medium">Vẫn xác nhận</button>
            </div>
          </div>
        </div>

        <div v-if="showEditDateModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
          <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6">
            <h3 class="text-base font-semibold text-gray-900 mb-2">Sửa ngày xuất kho</h3>
            <p class="text-sm text-gray-600 mb-4">
              Phiếu <strong>{{ exit.code }}</strong> hiện tại: <strong>{{ exit.exit_date }}</strong>.
              Thao tác này sẽ đồng bộ ngày trên bút toán kế toán và chi phí dự án liên quan (nếu có).
            </p>
            <div class="space-y-3">
              <div>
                <label class="block text-sm text-gray-600 mb-1">Ngày mới <span class="text-red-500">*</span></label>
                <input v-model="editDateForm.new_date" type="date" class="erp-input" />
              </div>
              <div>
                <label class="block text-sm text-gray-600 mb-1">Lý do sửa <span class="text-red-500">*</span></label>
                <textarea v-model="editDateForm.reason" rows="2" maxlength="255" class="erp-input"
                  placeholder="VD: Sửa lại đúng ngày giao hàng thực tế"></textarea>
              </div>
              <p v-if="editDateError" class="text-xs text-red-600">{{ editDateError }}</p>
            </div>
            <div class="flex justify-end gap-2 mt-5">
              <button @click="showEditDateModal = false"
                class="px-4 py-2 border border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-50">Hủy</button>
              <button @click="submitEditDate" :disabled="editDateSubmitting"
                class="px-4 py-2 bg-primary-600 hover:bg-primary-700 text-white rounded-lg text-sm font-medium disabled:opacity-50">
                Lưu
              </button>
            </div>
          </div>
        </div>
      </Teleport>

      <div v-if="exit.status === 'draft' && exit.order && !hasOrderContract"
        class="flex items-start gap-3 bg-amber-50 border border-amber-300 rounded-xl px-5 py-4">
        <svg class="w-5 h-5 text-amber-500 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
            d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
        </svg>
        <div class="flex-1">
          <p class="text-sm font-semibold text-amber-800">Đơn hàng chưa có hợp đồng bán</p>
          <p class="text-xs text-amber-700 mt-0.5">
            Đơn hàng <strong>{{ exit.order.code }}</strong> chưa có hợp đồng bán hiệu lực.
            Xác nhận xuất kho sẽ yêu cầu xác nhận thêm.
            <Link :href="route('sales.contracts.create')" class="underline font-medium ml-1">Tạo hợp đồng →</Link>
          </p>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-gray-200 p-6">
        <h2 class="text-base font-semibold text-gray-800 mb-4">Thông tin phiếu xuất</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-y-4 gap-x-8 text-sm">
          <div>
            <span class="text-gray-500">Ngày xuất</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.exit_date }}</p>
          </div>
          <div>
            <span class="text-gray-500">Ngày hạch toán</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.posting_date }}</p>
          </div>
          <div v-if="exit.debit_account">
            <span class="text-gray-500">TK Nợ chung</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.debit_account }}</p>
          </div>
          <div v-if="exit.project">
            <span class="text-gray-500">Dự án</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.project.code }} - {{ exit.project.name }}</p>
            <p v-if="['other', 'internal_use'].includes(exit.issue_purpose)" class="text-xs text-gray-400">Chỉ theo dõi trên dòng Nợ chi phí — không ghi chi phí dở dang (154)</p>
          </div>
          <div>
            <span class="text-gray-500">Kho</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.warehouse?.name ?? '—' }}</p>
          </div>
          <div>
            <span class="text-gray-500">Khách hàng</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.customer?.name ?? '—' }}</p>
          </div>
          <div>
            <span class="text-gray-500">Đơn hàng</span>
            <div class="mt-0.5">
              <template v-if="exit.order">
                <Link :href="route('sales.orders.show', exit.order.id)"
                  class="font-medium text-primary-600 hover:underline">{{ exit.order.code }}</Link>
                <StatusBadge :color="exit.order.status_color" class="ml-2 text-xs">{{ exit.order.status_label }}</StatusBadge>
              </template>
              <span v-else class="font-medium text-gray-900">—</span>
            </div>
          </div>
          <div v-if="exit.purchase_orders?.length || exit.project">
            <span class="text-gray-500">Đơn mua liên kết</span>
            <div class="mt-0.5">
              <template v-if="exit.purchase_orders?.length">
                <div class="flex flex-wrap gap-1.5">
                  <Link
                    v-for="po in exit.purchase_orders" :key="po.id"
                    :href="route('purchasing.purchase-orders.show', po.id)"
                    class="rounded-md border border-blue-200 bg-blue-50 px-2 py-0.5 text-xs font-medium text-primary-600 hover:underline"
                  >{{ po.code }}</Link>
                </div>
              </template>
              <span v-else class="text-xs text-gray-400 italic">— Không liên kết —</span>
            </div>
          </div>
          <div>
            <span class="text-gray-500">Lý do</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.reason ?? '—' }}</p>
          </div>
          <div>
            <span class="text-gray-500">Người tạo</span>
            <p class="font-medium text-gray-900 mt-0.5">{{ exit.creator?.name ?? '—' }}</p>
          </div>
          <div class="sm:col-span-2">
            <span class="text-gray-500">Ghi chú</span>
            <p class="font-medium text-gray-900 mt-0.5 whitespace-pre-line">{{ exit.notes ?? '—' }}</p>
          </div>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-gray-200 overflow-x-auto">
        <div class="px-5 py-4 border-b border-gray-200">
          <h2 class="text-base font-semibold text-gray-800">Chi tiết hàng hóa</h2>
        </div>
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 border-b border-gray-200">
            <tr>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">Mã SP</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">Tên sản phẩm</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">Đơn vị</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">SL</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">Giá vốn</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600 min-w-[160px]">TK Nợ</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600 min-w-[140px]" title="TK hàng tồn kho đã/ sẽ hạch toán — chỉ đọc">TK Có</th>
              <th class="text-left px-5 py-3 font-semibold text-gray-600">Thành tiền</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <template v-for="item in exit.items" :key="item.id">
              <tr class="hover:bg-gray-50">
                <td class="px-5 py-3 font-mono text-xs text-gray-700">{{ item.product_code }}</td>
                <td class="px-5 py-3 font-medium text-gray-900">{{ item.product_name }}</td>
                <td class="px-5 py-3 text-gray-600">{{ item.unit }}</td>
                <td class="px-5 py-3 text-gray-600">{{ item.quantity.toLocaleString('vi-VN') }}</td>
                <td class="px-5 py-3 text-gray-600">
                  {{ formatVnd(item.source_cost ?? item.unit_price) }}
                  <span v-if="item.cost_source" class="ml-1 text-xs text-gray-400 uppercase">({{ item.cost_source }})</span>
                </td>
                <td class="px-5 py-3 text-gray-700">
                  <span v-if="item.accounts_unresolved" class="text-xs text-amber-700">Chưa đủ căn cứ xác định theo dòng — xem bút toán của phiếu</span>
                  <template v-else>{{ item.debit_account ?? '—' }}</template>
                  <p v-if="item.partner" class="text-xs text-gray-500 mt-0.5">Đối tượng: {{ item.partner }}</p>
                </td>
                <td class="px-5 py-3 text-gray-700">{{ item.accounts_unresolved ? '' : (item.credit_account ?? '—') }}</td>
                <td class="px-5 py-3 font-medium text-gray-900">{{ formatVnd(item.total) }}</td>
              </tr>
              <tr v-if="item.serials?.length" class="bg-blue-50">
                <td colspan="8" class="px-5 py-2">
                  <div class="flex flex-wrap gap-2">
                    <span
                      v-for="s in item.serials" :key="s.id"
                      class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium border"
                      :class="{
                        'bg-green-50 border-green-200 text-green-700': s.status === 'in_stock',
                        'bg-blue-50 border-blue-200 text-blue-700': s.status === 'sold',
                        'bg-yellow-50 border-yellow-200 text-yellow-700': s.status === 'in_service',
                        'bg-gray-50 border-gray-200 text-gray-600': s.status === 'retired',
                      }">
                      {{ s.serial_number }}
                      <span class="opacity-70">· {{ s.status_label }}</span>
                    </span>
                  </div>
                </td>
              </tr>
            </template>
            <tr v-if="!exit.items?.length">
              <td colspan="8" class="px-5 py-10 text-center text-gray-400">Không có hàng hóa</td>
            </tr>
          </tbody>
          <tfoot v-if="exit.items?.length" class="bg-gray-50 border-t border-gray-200">
            <tr>
              <td colspan="7" class="px-5 py-3 text-right font-semibold text-gray-700">Tổng cộng:</td>
              <td class="px-5 py-3 font-bold text-gray-900">{{ formatVnd(grandTotal) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>

      <VoucherJournalPanel :entries="journalEntries" />
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Components/Layout/AppLayout.vue';
import StatusBadge from '@/Components/Shared/StatusBadge.vue';
import VoucherJournalPanel from '@/Components/Shared/VoucherJournalPanel.vue';
import { useCurrency } from '@/composables/useCurrency';

const props = defineProps({
  exit: Object,
  hasOrderContract: { type: Boolean, default: true },
  journalEntries: { type: Array, default: () => [] },
  postedLocked: { type: Boolean, default: false },
});

const { formatVnd } = useCurrency();
const page    = usePage();
const isAdmin = computed(() => page.props.auth?.roles?.includes('admin') ?? false);
const showDeleteModal  = ref(false);
const showConfirmModal = ref(false);
const showEditDateModal = ref(false);
const editDateForm = ref({ new_date: '', reason: '' });
const editDateError = ref('');
const editDateSubmitting = ref(false);

const grandTotal = computed(() =>
  (props.exit.items ?? []).reduce((sum, item) => sum + item.total, 0)
);

const confirmExit = () => {
  if (props.exit.order && !props.hasOrderContract) {
    showConfirmModal.value = true;
  } else {
    doConfirmExit();
  }
};

const doConfirmExit = () => {
  showConfirmModal.value = false;
  router.post(route('warehouse.stock-exits.confirm', props.exit.id));
};

const cancelExit = () => {
  const msg = props.exit.status === 'confirmed'
    ? 'Hủy phiếu đã xác nhận sẽ đảo ngược tồn kho và bút toán giá vốn. Xác nhận?'
    : 'Xác nhận hủy phiếu xuất kho?';
  if (confirm(msg)) router.post(route('warehouse.stock-exits.cancel', props.exit.id));
};
const recallExit = () => {
  if (confirm('Thu hồi phiếu về nháp để sửa? Hệ thống sẽ đảo tồn kho, giá vốn và bút toán của phiếu (giữ nguyên mã). Sau khi sửa cần xác nhận lại.')) {
    router.post(route('warehouse.stock-exits.recall', props.exit.id));
  }
};
const doDelete   = () => {
  showDeleteModal.value = false;
  router.delete(route('warehouse.stock-exits.destroy', props.exit.id));
};

const openEditDateModal = () => {
  editDateForm.value = { new_date: props.exit.exit_date_raw ?? '', reason: '' };
  editDateError.value = '';
  showEditDateModal.value = true;
};

const submitEditDate = () => {
  if (!editDateForm.value.new_date || !editDateForm.value.reason.trim()) {
    editDateError.value = 'Vui lòng nhập đầy đủ ngày mới và lý do sửa.';
    return;
  }
  editDateSubmitting.value = true;
  router.post(route('warehouse.stock-exits.edit-date', props.exit.id), editDateForm.value, {
    preserveScroll: true,
    onSuccess: () => { showEditDateModal.value = false; },
    onError: (errors) => { editDateError.value = Object.values(errors)[0] ?? 'Có lỗi xảy ra.'; },
    onFinish: () => { editDateSubmitting.value = false; },
  });
};
</script>

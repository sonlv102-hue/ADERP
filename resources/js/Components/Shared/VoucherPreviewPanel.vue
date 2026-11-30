<template>
  <div class="bg-white rounded-xl border border-gray-200">
    <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between flex-wrap gap-y-2">
      <div>
        <h2 class="text-base font-semibold text-gray-800">Bút toán và biến động tồn kho dự kiến</h2>
        <p class="text-xs text-gray-500 mt-0.5">{{ hint }}</p>
      </div>
      <button type="button" class="erp-btn-secondary" :disabled="loading" @click="load">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" />
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
        </svg>
        {{ loading ? 'Đang tính...' : (data ? 'Tính lại' : 'Xem trước') }}
      </button>
    </div>

    <div v-if="error" class="px-5 py-3 text-sm text-red-600">{{ error }}</div>

    <div v-if="data" class="p-5 space-y-4">
      <div v-if="data.warnings.length" class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 space-y-1">
        <div v-for="(w, i) in data.warnings" :key="i">⚠ {{ w }}</div>
      </div>

      <div>
        <div class="text-sm font-medium text-gray-700 mb-2">
          Bút toán — ngày hạch toán {{ data.journal.date }}
          <span v-if="data.journal.description" class="font-normal text-gray-500">· {{ data.journal.description }}</span>
        </div>
        <p v-if="data.journal.note" class="text-sm text-gray-500">{{ data.journal.note }}</p>
        <DataTableWrapper v-else class="rounded-lg border border-gray-200">
          <table class="min-w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200">
              <tr>
                <th class="text-left px-3 py-2 font-semibold text-gray-600">TK</th>
                <th class="text-left px-3 py-2 font-semibold text-gray-600 min-w-[200px]">Diễn giải</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Nợ</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Có</th>
                <th class="text-left px-3 py-2 font-semibold text-gray-600">Dự án / Đối tượng</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(l, i) in data.journal.lines" :key="i">
                <td class="px-3 py-2 font-mono whitespace-nowrap" :title="l.account_name">{{ l.account }}<span class="ml-1 font-sans text-xs text-gray-500">{{ l.account_name }}</span></td>
                <td class="px-3 py-2 text-gray-700">{{ l.description }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ l.debit ? formatVnd(l.debit) : '' }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ l.credit ? formatVnd(l.credit) : '' }}</td>
                <td class="px-3 py-2 text-gray-600">{{ [l.project, l.partner].filter(Boolean).join(' · ') }}</td>
              </tr>
              <tr v-if="!data.journal.lines.length">
                <td colspan="5" class="px-3 py-6 text-center text-gray-400">Chưa đủ dữ liệu để dựng bút toán</td>
              </tr>
            </tbody>
            <tfoot v-if="data.journal.lines.length" class="bg-gray-50 border-t border-gray-200 font-semibold">
              <tr>
                <td colspan="2" class="px-3 py-2 text-right">Tổng
                  <StatusBadge :status="data.journal.balanced ? 'confirmed' : 'error'" class="ml-2">{{ data.journal.balanced ? 'Cân' : 'Lệch' }}</StatusBadge>
                </td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatVnd(data.journal.total_debit) }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatVnd(data.journal.total_credit) }}</td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </DataTableWrapper>
      </div>

      <div>
        <div class="text-sm font-medium text-gray-700 mb-2">Biến động tồn kho (kho chung, theo giá bình quân)</div>
        <DataTableWrapper class="rounded-lg border border-gray-200">
          <table class="min-w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200">
              <tr>
                <th class="text-left px-3 py-2 font-semibold text-gray-600 min-w-[200px]">Sản phẩm</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">SL nhập/xuất</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Đơn giá</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Giá trị</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Tồn trước</th>
                <th class="text-right px-3 py-2 font-semibold text-gray-600">Tồn sau</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-for="(m, i) in data.movements" :key="i">
                <td class="px-3 py-2 text-gray-900">{{ m.product }}</td>
                <td class="px-3 py-2 text-right" :class="m.quantity < 0 ? 'text-red-600' : 'text-green-700'">{{ m.quantity > 0 ? '+' : '' }}{{ m.quantity }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatVnd(m.unit_cost) }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatVnd(m.value) }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap text-gray-600">{{ m.qty_before }} · {{ formatVnd(m.value_before) }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap" :class="m.qty_after < 0 ? 'text-red-600 font-medium' : 'text-gray-900'">{{ m.qty_after }} · {{ formatVnd(m.value_after) }}</td>
              </tr>
            </tbody>
          </table>
        </DataTableWrapper>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import DataTableWrapper from '@/Components/Shared/DataTableWrapper.vue';
import StatusBadge from '@/Components/Shared/StatusBadge.vue';
import { useCurrency } from '@/composables/useCurrency';

const props = defineProps({
  url: { type: String, required: true },
  payload: { type: Function, required: true },
  hint: { type: String, default: 'Chỉ xem trước, chưa ghi sổ. Giá vốn xuất là ước tính theo giá bình quân hiện hành, chốt khi xác nhận.' },
});

const { formatVnd } = useCurrency();
const data = ref(null);
const error = ref('');
const loading = ref(false);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    data.value = (await window.axios.post(props.url, props.payload())).data;
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : 'Không xem trước được — kiểm tra kho, ngày và dòng hàng.';
  } finally {
    loading.value = false;
  }
}

defineExpose({ load });
</script>

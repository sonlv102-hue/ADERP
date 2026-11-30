<template>
  <div class="bg-white rounded-xl border border-gray-200">
    <div class="px-5 py-3 border-b border-gray-100 flex items-center justify-between flex-wrap gap-2">
      <h2 class="text-base font-semibold text-gray-800">Bút toán kế toán liên quan</h2>
      <StatusBadge :color="summary.color">{{ summary.label }}</StatusBadge>
    </div>
    <DataTableWrapper>
      <table class="min-w-full text-sm">
        <thead class="bg-gray-50 border-b border-gray-200">
          <tr>
            <th class="text-left px-5 py-2.5 font-semibold text-gray-600">Số bút toán</th>
            <th class="text-left px-3 py-2.5 font-semibold text-gray-600">Ngày hạch toán</th>
            <th class="text-left px-3 py-2.5 font-semibold text-gray-600 min-w-[220px]">Diễn giải</th>
            <th class="text-right px-3 py-2.5 font-semibold text-gray-600">Số tiền</th>
            <th class="text-left px-5 py-2.5 font-semibold text-gray-600">Trạng thái</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="je in entries" :key="je.id" class="hover:bg-gray-50">
            <td class="px-5 py-2.5 whitespace-nowrap">
              <Link v-if="can('accounting.journals.view')" :href="route('accounting.journal-entries.show', je.id)"
                class="font-mono font-medium text-primary-700 hover:underline">{{ je.code }}</Link>
              <span v-else class="font-mono font-medium text-gray-700">{{ je.code }}</span>
            </td>
            <td class="px-3 py-2.5 text-gray-600 whitespace-nowrap">{{ fmtDate(je.entry_date) }}</td>
            <td class="px-3 py-2.5 text-gray-700">{{ je.description }}</td>
            <td class="px-3 py-2.5 text-right font-medium text-gray-900 whitespace-nowrap">{{ formatVnd(je.total) }}</td>
            <td class="px-5 py-2.5"><StatusBadge :color="je.status_color">{{ je.status_label }}</StatusBadge></td>
          </tr>
          <tr v-if="!entries.length">
            <td colspan="5" class="px-5 py-6 text-center text-gray-400">Chưa phát sinh bút toán (phiếu chưa xác nhận hoặc không hạch toán).</td>
          </tr>
        </tbody>
      </table>
    </DataTableWrapper>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/Components/Shared/StatusBadge.vue';
import DataTableWrapper from '@/Components/Shared/DataTableWrapper.vue';
import { usePermission } from '@/composables/usePermission';

const props = defineProps({ entries: { type: Array, default: () => [] } });
const { can } = usePermission();

// Trạng thái tổng hợp: chỉ xét bút toán gốc còn hiệu lực (không tính bút toán "Đảo:")
const summary = computed(() => {
  const live = props.entries.filter(e => ['draft', 'posted'].includes(e.status) && !e.description?.startsWith('Đảo:'));
  if (!live.length) return { label: 'Chưa có bút toán hiệu lực', color: 'gray' };
  if (live.every(e => e.status === 'posted')) return { label: 'Kế toán: Đã ghi sổ', color: 'green' };
  return { label: 'Kế toán: Chờ ghi sổ', color: 'yellow' };
});

const fmtDate = d => (d ? d.split('-').reverse().join('/') : '');
const formatVnd = v => new Intl.NumberFormat('vi-VN').format(Math.round(v || 0)) + ' ₫';
</script>

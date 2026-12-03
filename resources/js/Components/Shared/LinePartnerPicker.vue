<template>
  <div v-if="rule?.type" class="space-y-1">
    <select v-if="rule.type === 'any'" :value="type ?? ''" class="erp-input !min-h-0 py-1 text-xs"
      @change="pickType($event.target.value || null)">
      <option value="">— Loại đối tượng{{ rule.required ? ' (bắt buộc)' : '' }} —</option>
      <option v-for="(label, key) in LABELS" :key="key" :value="key">{{ label }}</option>
    </select>
    <RemoteSearchSelect v-if="effectiveType" :key="effectiveType" :model-value="id" :display-text="name ?? ''"
      :search-url="route(SEARCH[effectiveType])" :has-error="!!error"
      :placeholder="`${LABELS[effectiveType]}${rule.required ? ' (bắt buộc)' : ''}`"
      @update:model-value="v => emit('update:id', v)"
      @change="opt => { emit('update:name', opt ? `${opt.code ? opt.code + ' - ' : ''}${opt.label}` : ''); emit('update:type', opt ? effectiveType : (rule.type === 'any' ? type : null)) }" />
    <p v-if="error" class="text-xs text-red-600">{{ error }}</p>
  </div>
</template>

<script setup>
// Đối tượng kế toán của dòng phiếu nhập/xuất thủ công — loại theo cấu hình TK (Danh mục TK). 'any' = tự chọn loại.
import { computed } from 'vue';
import RemoteSearchSelect from '@/Components/Shared/RemoteSearchSelect.vue';

const props = defineProps({
  rule: { type: Object, default: null }, // { type: customer|supplier|employee|any, required: bool }
  type: { type: String, default: null },
  id: { type: [Number, String], default: null },
  name: { type: String, default: '' },
  error: { type: String, default: '' },
});
const emit = defineEmits(['update:type', 'update:id', 'update:name']);

const LABELS = { customer: 'Khách hàng', supplier: 'Nhà cung cấp', employee: 'Nhân viên' };
const SEARCH = { customer: 'search.customers', supplier: 'search.suppliers', employee: 'search.employees' };
const effectiveType = computed(() => (props.rule?.type === 'any' ? props.type : props.rule?.type) || null);

function pickType(t) {
  emit('update:type', t);
  emit('update:id', null);
  emit('update:name', '');
}
</script>

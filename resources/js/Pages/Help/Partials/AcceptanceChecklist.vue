<template>
  <div class="space-y-5">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
      <div v-for="s in section.statuses" :key="s" class="rounded-lg border border-gray-200 px-4 py-3">
        <div class="text-gray-500 text-xs">{{ STATUS_LABELS[s] }}</div>
        <div class="text-xl font-semibold text-gray-900">{{ section.progress[s] }}</div>
      </div>
    </div>
    <p v-if="!opinion" class="text-xs text-gray-500">"Chưa phát sinh nghiệp vụ" được tính là đã kiểm tra nhưng KHÔNG tính là Đạt.</p>
    <p v-if="locked" class="text-sm text-gray-600">Nghiệm thu đã được phê duyệt — kết quả chỉ xem. Muốn sửa, Owner cần mở lại nghiệm thu.</p>

    <section v-for="g in section.groups" :key="g.title">
      <div class="flex items-center justify-between gap-3 mb-2 flex-wrap">
        <h3 class="font-semibold text-gray-900">{{ g.title }}</h3>
        <span class="text-xs text-gray-600">{{ opinion ? 'Đã có ý kiến' : 'Đã kiểm tra' }} {{ g.progress.done }}/{{ g.progress.total }}
          <template v-if="!opinion"> · Đạt {{ g.progress.passed }}</template>
          <template v-if="g.progress.failed || g.progress.disagreed"> · <span class="text-red-600">{{ g.progress.failed || g.progress.disagreed }} {{ opinion ? 'không đồng ý' : 'không đạt' }}</span></template></span>
      </div>
      <div class="h-1.5 bg-gray-100 rounded-full overflow-hidden mb-2">
        <div class="h-full bg-primary-500" :style="{ width: percent(g.progress) + '%' }"></div>
      </div>
      <DataTableWrapper class="border border-gray-200 rounded-lg">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 border-b border-gray-200">
            <tr>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Mã</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600 min-w-[220px]">{{ opinion ? 'Nội dung sai lệch' : 'Nội dung kiểm tra' }}</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">{{ opinion ? 'Ý kiến' : 'Trạng thái' }}</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600 min-w-[200px]">Ý kiến kế toán</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Chứng từ liên quan</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Người / thời gian ghi nhận</th>
              <th class="px-4 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="i in g.items" :key="i.code" class="hover:bg-gray-50 align-top">
              <td class="px-4 py-2 font-mono font-medium text-primary-700">{{ i.code }}</td>
              <td class="px-4 py-2 text-gray-900">{{ i.title }}</td>
              <td class="px-4 py-2 whitespace-nowrap"><StatusBadge :color="STATUS_COLORS[i.status]">{{ STATUS_LABELS[i.status] }}</StatusBadge></td>
              <td class="px-4 py-2 text-gray-700 whitespace-pre-line">{{ i.comment }}</td>
              <td class="px-4 py-2 text-gray-700">{{ i.document_refs }}</td>
              <td class="px-4 py-2 text-gray-600 whitespace-nowrap">
                <template v-if="i.checked_by">{{ i.checked_by }}<br><span class="text-xs">{{ i.checked_at }}</span></template>
              </td>
              <td class="px-4 py-2 text-right whitespace-nowrap">
                <button v-if="canRecord && !locked" type="button" class="text-primary-600 hover:text-primary-800 text-xs font-medium" @click="open(i)">Ghi nhận</button>
              </td>
            </tr>
          </tbody>
        </table>
      </DataTableWrapper>
    </section>

    <Modal :show="!!editing" max-width="lg" @close="editing = null">
      <template #title>Ghi nhận {{ editing?.code }}</template>
      <div v-if="editing" class="space-y-4">
        <p class="text-sm text-gray-700">{{ editing.title }}</p>
        <FormField :label="opinion ? 'Ý kiến' : 'Kết quả'" required :error="form.errors.status">
          <select v-model="form.status" class="erp-input">
            <option v-for="s in section.statuses" :key="s" :value="s">{{ STATUS_LABELS[s] }}</option>
          </select>
        </FormField>
        <p v-if="opinion" class="text-xs text-gray-500">Chỉ ghi nhận ý kiến — không tự động điều chỉnh dữ liệu kế toán.</p>
        <FormField label="Ý kiến kế toán" :required="COMMENT_REQUIRED.includes(form.status)" :error="form.errors.comment"
          :hint="opinion ? 'Bắt buộc khi chọn Không đồng ý hoặc Cần trao đổi thêm.' : 'Bắt buộc ghi rõ lý do khi chọn Không đạt.'">
          <textarea v-model="form.comment" rows="4" class="erp-input" maxlength="2000"></textarea>
        </FormField>
        <FormField label="Mã chứng từ liên quan" :error="form.errors.document_refs" hint="Ví dụ: NK-xxxx, XK-xxxx, BT-xxxxxxxx">
          <input v-model="form.document_refs" class="erp-input" maxlength="255" />
        </FormField>
      </div>
      <template #footer>
        <button type="button" class="erp-btn-secondary" @click="editing = null">Hủy</button>
        <button type="button" class="erp-btn-primary" :disabled="form.processing" @click="save">Lưu</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import DataTableWrapper from '@/Components/Shared/DataTableWrapper.vue'
import StatusBadge from '@/Components/Shared/StatusBadge.vue'
import Modal from '@/Components/Shared/Modal.vue'
import FormField from '@/Components/Shared/FormField.vue'
import { STATUS_LABELS, STATUS_COLORS, COMMENT_REQUIRED, percent } from '../labels'

const props = defineProps({
  guideKey: String,
  section: Object, // { groups, statuses, progress }
  locked: Boolean,
  canRecord: Boolean,
  opinion: Boolean, // true = ý kiến sai lệch lịch sử (không tính phê duyệt)
})

const editing = ref(null)
const form = useForm({ status: 'pending', comment: '', document_refs: '' })

function open(item) {
  editing.value = item
  form.clearErrors()
  form.status = item.status === 'pending' ? props.section.statuses[1] : item.status
  form.comment = item.comment ?? ''
  form.document_refs = item.document_refs ?? ''
}

function save() {
  form.put(route('help.acceptance.record', [props.guideKey, editing.value.code]), {
    preserveScroll: true,
    onSuccess: () => { editing.value = null },
  })
}
</script>

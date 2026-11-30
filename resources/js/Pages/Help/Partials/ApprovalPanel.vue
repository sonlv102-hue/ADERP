<template>
  <div class="rounded-lg border border-gray-200 p-4 space-y-3">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <div>
        <div class="font-semibold text-gray-900">
          Nghiệm thu chức năng: đã kiểm tra {{ p.done }}/{{ p.total }} ({{ percent(p) }}%) · Đạt {{ p.passed }}
          · Không đạt {{ p.failed }} · Chưa phát sinh {{ p.not_applicable }}
        </div>
        <div class="text-sm text-gray-600 mt-0.5">
          <template v-if="acceptance.approval">
            <StatusBadge :color="DECISION_COLORS[acceptance.approval.decision]">{{ DECISION_LABELS[acceptance.approval.decision] }}</StatusBadge>
            <span class="ml-2">{{ acceptance.approval.by }} · {{ acceptance.approval.at }}</span>
            <div v-if="acceptance.approval.note" class="mt-1 whitespace-pre-line">
              <span v-if="acceptance.approval.decision === 'conditional'" class="font-medium">Điều kiện còn tồn tại: </span>{{ acceptance.approval.note }}
            </div>
          </template>
          <template v-else>Chưa phê duyệt.</template>
        </div>
      </div>
      <div v-if="canApprove" class="flex gap-2 flex-wrap">
        <button v-if="acceptance.approval" type="button" class="erp-btn-secondary" @click="showReopen = true">Mở lại nghiệm thu</button>
        <button type="button" class="erp-btn-primary" @click="show = true">Phê duyệt nghiệm thu</button>
      </div>
    </div>
    <div class="h-2 bg-gray-100 rounded-full overflow-hidden">
      <div class="h-full bg-primary-500" :style="{ width: percent(p) + '%' }"></div>
    </div>
    <details v-if="acceptance.history?.length" class="text-sm">
      <summary class="cursor-pointer text-gray-600">Lịch sử phê duyệt / mở lại ({{ acceptance.history.length }})</summary>
      <ul class="mt-2 space-y-1 text-gray-700">
        <li v-for="(h, i) in acceptance.history" :key="i">
          <span class="text-gray-500">{{ h.at }}</span> · {{ h.by }} ·
          <template v-if="h.action === 'reopen'">Mở lại (trước đó: {{ DECISION_LABELS[h.decision] }})</template>
          <template v-else>{{ DECISION_LABELS[h.decision] }}</template>
          <span v-if="h.note" class="text-gray-600"> — {{ h.note }}</span>
        </li>
      </ul>
    </details>

    <Modal :show="show" max-width="lg" @close="show = false">
      <template #title>Phê duyệt nghiệm thu chức năng</template>
      <div class="space-y-4">
        <p class="text-sm text-gray-600">
          Chỉ xét {{ p.total }} nội dung nghiệm thu chức năng; ý kiến sai lệch lịch sử không ảnh hưởng.
          "Đồng ý nghiệm thu" yêu cầu mọi nội dung đều Đạt ("Chưa phát sinh nghiệp vụ" không tính là Đạt).
          "Nghiệm thu có điều kiện" yêu cầu đã kiểm tra hết và phải ghi rõ điều kiện còn tồn tại.
          Sau khi đồng ý (kể cả có điều kiện), kết quả bị khóa cho tới khi mở lại.
        </p>
        <FormField label="Quyết định" required :error="form.errors.decision">
          <select v-model="form.decision" class="erp-input">
            <option v-for="(l, k) in DECISION_LABELS" :key="k" :value="k">{{ l }}</option>
          </select>
        </FormField>
        <FormField :label="form.decision === 'conditional' ? 'Điều kiện còn tồn tại' : 'Ghi chú'"
          :required="form.decision === 'conditional'" :error="form.errors.note">
          <textarea v-model="form.note" rows="3" class="erp-input" maxlength="2000"></textarea>
        </FormField>
      </div>
      <template #footer>
        <button type="button" class="erp-btn-secondary" @click="show = false">Hủy</button>
        <button type="button" class="erp-btn-primary" :disabled="form.processing" @click="save">Lưu quyết định</button>
      </template>
    </Modal>

    <Modal :show="showReopen" max-width="md" @close="showReopen = false">
      <template #title>Mở lại nghiệm thu</template>
      <div class="space-y-4">
        <p class="text-sm text-gray-600">Quyết định hiện tại sẽ được gỡ (vẫn lưu trong lịch sử) và kế toán ghi nhận lại được.</p>
        <FormField label="Lý do mở lại" required :error="reopenForm.errors.reason">
          <textarea v-model="reopenForm.reason" rows="3" class="erp-input" maxlength="2000"></textarea>
        </FormField>
      </div>
      <template #footer>
        <button type="button" class="erp-btn-secondary" @click="showReopen = false">Hủy</button>
        <button type="button" class="erp-btn-primary" :disabled="reopenForm.processing" @click="reopen">Mở lại</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import StatusBadge from '@/Components/Shared/StatusBadge.vue'
import Modal from '@/Components/Shared/Modal.vue'
import FormField from '@/Components/Shared/FormField.vue'
import { DECISION_LABELS, DECISION_COLORS, percent } from '../labels'

const props = defineProps({ guideKey: String, acceptance: Object, canApprove: Boolean })

const p = computed(() => props.acceptance.functional.progress)
const show = ref(false)
const showReopen = ref(false)
const form = useForm({ decision: props.acceptance.approval?.decision ?? 'approved', note: props.acceptance.approval?.note ?? '' })
const reopenForm = useForm({ reason: '' })

function save() {
  form.post(route('help.acceptance.approve', props.guideKey), { preserveScroll: true, onSuccess: () => { show.value = false } })
}

function reopen() {
  reopenForm.post(route('help.acceptance.reopen', props.guideKey), {
    preserveScroll: true, onSuccess: () => { showReopen.value = false; reopenForm.reset() },
  })
}
</script>

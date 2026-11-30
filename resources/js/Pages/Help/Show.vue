<template>
  <AppLayout>
    <div class="space-y-5">
      <div class="flex items-start justify-between flex-wrap gap-y-3">
        <div class="flex items-center gap-3">
          <Link :href="route('help.index')" class="text-gray-500 hover:text-gray-700" aria-label="Quay lại">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
          </Link>
          <div>
            <h1 class="text-2xl font-bold text-gray-900">{{ guide.title }}</h1>
            <p class="text-sm text-gray-500 mt-0.5">
              {{ guide.module }}<template v-if="content?.deployed_at"> · Triển khai {{ content.deployed_at }}</template>
            </p>
          </div>
        </div>
        <a v-if="can.export && acceptance" :href="route('help.acceptance.export', guide.key)" class="erp-btn-secondary">Xuất kết quả nghiệm thu</a>
      </div>

      <div v-if="!content" class="bg-white rounded-xl border border-gray-200 px-5 py-10 text-center text-gray-400">
        Chưa có nội dung hướng dẫn trên máy chủ. Liên hệ quản trị hệ thống.
      </div>

      <div v-else class="bg-white rounded-xl border border-gray-200">
        <div class="flex border-b border-gray-200 overflow-x-auto">
          <button v-for="t in tabs" :key="t.key" type="button" @click="tab = t.key"
            :class="['px-5 py-3 text-sm font-medium whitespace-nowrap border-b-2 -mb-px',
              tab === t.key ? 'border-primary-600 text-primary-700' : 'border-transparent text-gray-500 hover:text-gray-700']">
            {{ t.label }}
          </button>
        </div>
        <div class="p-5">
          <GuideContent v-if="tab === 'guide'" :content="content" />
          <template v-else-if="tab === 'acceptance' && acceptance">
            <ApprovalPanel :guide-key="guide.key" :acceptance="acceptance" :can-approve="can.approve" class="mb-5" />
            <AcceptanceChecklist :guide-key="guide.key" :section="acceptance.functional" :locked="acceptance.locked" :can-record="can.record" />
          </template>
          <template v-else-if="tab === 'opinion' && acceptance?.opinion">
            <div class="rounded-lg border border-yellow-200 bg-yellow-50 px-4 py-3 text-sm text-yellow-800 mb-5">
              Phần này chỉ ghi nhận ý kiến của kế toán về các khoản sai lệch lịch sử. Không tính vào tiến độ và phê duyệt nghiệm thu chức năng.
              Việc ghi ý kiến KHÔNG tự động điều chỉnh bút toán, giá vốn hay số liệu kho.
              <div v-if="acceptance.opinion.description" class="mt-1 text-yellow-700">{{ acceptance.opinion.description }}</div>
            </div>
            <AcceptanceChecklist :guide-key="guide.key" :section="acceptance.opinion" :locked="false" :can-record="can.record" opinion />
          </template>
          <div v-else-if="tab === 'files'" class="space-y-3">
            <p class="text-sm text-gray-600">Tài liệu chỉ dành cho người được cấp quyền. Không chia sẻ ra ngoài công ty.</p>
            <div v-for="f in files" :key="f.key" class="flex items-center justify-between gap-3 border border-gray-200 rounded-lg px-4 py-3">
              <div>
                <div class="font-medium text-gray-900">{{ f.label }}</div>
                <div class="text-xs text-gray-500">{{ f.name }}</div>
              </div>
              <a v-if="f.available" :href="route('help.download', [guide.key, f.key])" class="erp-btn-secondary">Tải về</a>
              <span v-else class="text-xs text-gray-400">Chưa đặt file trên máy chủ</span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/Layout/AppLayout.vue'
import GuideContent from './Partials/GuideContent.vue'
import AcceptanceChecklist from './Partials/AcceptanceChecklist.vue'
import ApprovalPanel from './Partials/ApprovalPanel.vue'

const props = defineProps({
  guide: Object,
  content: { type: Object, default: null },
  acceptance: { type: Object, default: null },
  files: { type: Array, default: () => [] },
  can: { type: Object, default: () => ({}) },
})

const tabs = computed(() => [
  { key: 'guide', label: 'Hướng dẫn' },
  ...(props.acceptance ? [{ key: 'acceptance', label: `Nghiệm thu chức năng (${props.acceptance.functional.progress.done}/${props.acceptance.functional.progress.total})` }] : []),
  ...(props.acceptance?.opinion ? [{ key: 'opinion', label: `Ý kiến sai lệch lịch sử (${props.acceptance.opinion.progress.done}/${props.acceptance.opinion.progress.total})` }] : []),
  ...(props.files.length ? [{ key: 'files', label: 'Tài liệu' }] : []),
])

const tab = ref(new URLSearchParams(window.location.search).get('tab') || 'guide')
</script>

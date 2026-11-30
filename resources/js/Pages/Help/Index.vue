<template>
  <AppLayout>
    <div class="space-y-5">
      <div class="erp-page-header">
        <div>
          <h1 class="text-2xl font-bold text-gray-900">Hướng dẫn sử dụng</h1>
          <p class="text-sm text-gray-500 mt-0.5">Hướng dẫn thao tác và nghiệm thu theo từng phân hệ. Chỉ hiển thị mục tài khoản được cấp quyền.</p>
        </div>
      </div>

      <div v-if="guides.length" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <Link v-for="g in guides" :key="g.key" :href="route('help.show', g.key)"
          class="bg-white rounded-xl border border-gray-200 p-5 hover:border-primary-300 hover:shadow-sm space-y-3 block">
          <div class="text-xs text-gray-500">{{ g.module }}</div>
          <div class="font-semibold text-gray-900">{{ g.title }}</div>
          <template v-if="g.progress">
            <div class="h-2 bg-gray-100 rounded-full overflow-hidden">
              <div class="h-full bg-primary-500" :style="{ width: percent(g.progress) + '%' }"></div>
            </div>
            <div class="flex items-center justify-between text-xs text-gray-600">
              <span>Nghiệm thu chức năng: đã kiểm tra {{ g.progress.done }}/{{ g.progress.total }} · Đạt {{ g.progress.passed }}</span>
              <StatusBadge v-if="g.decision" :color="DECISION_COLORS[g.decision]">{{ DECISION_LABELS[g.decision] }}</StatusBadge>
              <StatusBadge v-else status="pending">Chưa phê duyệt</StatusBadge>
            </div>
          </template>
        </Link>
      </div>
      <div v-else class="bg-white rounded-xl border border-gray-200 px-5 py-10 text-center text-gray-400">
        Chưa có hướng dẫn nào dành cho tài khoản của bạn.
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { Link } from '@inertiajs/vue3'
import AppLayout from '@/Components/Layout/AppLayout.vue'
import StatusBadge from '@/Components/Shared/StatusBadge.vue'
import { DECISION_LABELS, DECISION_COLORS, percent } from './labels'

defineProps({ guides: { type: Array, default: () => [] } })
</script>

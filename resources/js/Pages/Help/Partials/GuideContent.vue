<template>
  <div class="space-y-6 text-sm text-gray-800">
    <p v-if="content.summary" class="text-gray-700">{{ content.summary }}</p>

    <section v-if="content.notes?.length" class="rounded-lg border border-yellow-200 bg-yellow-50 p-4">
      <h2 class="font-semibold text-gray-900 mb-2">Lưu ý chung trước khi kiểm tra</h2>
      <ul class="list-disc pl-5 space-y-1">
        <li v-for="(n, i) in content.notes" :key="i">{{ n }}</li>
      </ul>
    </section>

    <section v-if="content.changes?.length">
      <h2 class="font-semibold text-gray-900 mb-2">Những thay đổi</h2>
      <div class="overflow-x-auto border border-gray-200 rounded-lg">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 border-b border-gray-200">
            <tr><th class="text-left px-4 py-2 font-semibold text-gray-600">Trước đây</th><th class="text-left px-4 py-2 font-semibold text-gray-600">Từ nay</th></tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="(c, i) in content.changes" :key="i">
              <td class="px-4 py-2 text-gray-600 align-top min-w-[240px]">{{ c.before }}</td>
              <td class="px-4 py-2 align-top min-w-[240px]">{{ c.after }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-for="g in content.groups" :key="g.key">
      <h2 class="font-semibold text-gray-900 mb-2">{{ g.title }}</h2>
      <div class="space-y-3">
        <div v-for="item in g.items" :key="item.code" class="border border-gray-200 rounded-lg p-4 space-y-2">
          <div class="flex items-start justify-between gap-3 flex-wrap">
            <div class="font-medium text-gray-900"><span class="font-mono text-primary-700 mr-2">{{ item.code }}</span>{{ item.title }}</div>
            <div class="flex gap-2 flex-wrap">
              <template v-for="l in item.links" :key="l.label">
                <a v-if="l.url" :href="l.url" target="_blank" rel="noopener" class="erp-btn-secondary">{{ l.label }} ↗</a>
                <span v-else class="text-xs text-gray-400 self-center">{{ l.label }}: tài khoản chưa được cấp quyền</span>
              </template>
            </div>
          </div>
          <div v-if="item.path" class="text-gray-600"><span class="font-medium">Đường dẫn:</span> {{ item.path }}</div>
          <ol v-if="item.steps?.length" class="list-decimal pl-5 space-y-0.5">
            <li v-for="(s, i) in item.steps" :key="i">{{ s }}</li>
          </ol>
          <div v-if="item.expected"><span class="font-medium text-green-700">Kết quả mong đợi:</span> {{ item.expected }}</div>
          <div v-if="item.note" class="text-gray-600"><span class="font-medium">Lưu ý:</span> {{ item.note }}</div>
        </div>
      </div>
    </section>

    <section v-if="content.decisions?.items?.length">
      <h2 class="font-semibold text-gray-900 mb-1">{{ content.decisions.title }}</h2>
      <p v-if="content.decisions.description" class="text-gray-600 mb-2">{{ content.decisions.description }}</p>
      <div class="overflow-x-auto border border-gray-200 rounded-lg">
        <table class="min-w-full text-sm">
          <thead class="bg-gray-50 border-b border-gray-200">
            <tr>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Mã</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Nội dung</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Mô tả</th>
              <th class="text-left px-4 py-2 font-semibold text-gray-600">Hồ sơ</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="d in content.decisions.items" :key="d.code">
              <td class="px-4 py-2 font-mono text-primary-700 align-top">{{ d.code }}</td>
              <td class="px-4 py-2 font-medium align-top min-w-[180px]">{{ d.title }}</td>
              <td class="px-4 py-2 text-gray-700 align-top min-w-[320px]">{{ d.description }}</td>
              <td class="px-4 py-2 text-gray-600 align-top whitespace-nowrap">{{ d.sheet }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<script setup>
defineProps({ content: { type: Object, required: true } })
</script>

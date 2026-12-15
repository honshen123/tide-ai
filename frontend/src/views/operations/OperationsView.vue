<template>
  <div class="space-y-5">
    <!-- 账号管理 -->
    <div v-if="section === 'accounts'" class="tide-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <div>
          <h2 class="text-base font-semibold">商家团队与账号管理</h2>
          <p class="text-xs text-[#9096A5]">当前租户：{{ authStore.tenant?.name }}（编码：{{ authStore.tenant?.tenant_code }}）</p>
        </div>
        <el-tag type="primary" effect="plain">最大成员配额：{{ authStore.tenant?.max_members || 5 }} 人</el-tag>
      </div>
      <el-table :data="members" stripe size="small">
        <el-table-column prop="username" label="账号" width="150" />
        <el-table-column prop="nickname" label="昵称" width="150" />
        <el-table-column prop="email" label="邮箱" />
        <el-table-column prop="member_role" label="租户角色" width="120" />
        <el-table-column prop="last_login_at" label="最近登录时间" width="170" />
        <el-table-column prop="last_login_ip" label="最近登录 IP" width="130" />
      </el-table>
    </div>

    <!-- 设备管理 -->
    <div v-else-if="section === 'devices'" class="tide-card p-5 space-y-4">
      <div>
        <h2 class="text-base font-semibold">登录设备与安全记录</h2>
        <p class="text-xs text-[#9096A5]">实时追踪本商家租户下的所有登录终端与安全审计记录</p>
      </div>
      <el-table :data="devices" stripe size="small">
        <el-table-column prop="username" label="账号" width="130" />
        <el-table-column prop="device_info" label="设备终端" width="140" />
        <el-table-column prop="ip" label="登录 IP" width="130" />
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag size="small" :type="row.login_status === 'success' ? 'success' : 'danger'">{{ row.login_status }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="message" label="说明" width="150" />
        <el-table-column prop="created_at" label="时间" width="170" />
      </el-table>
    </div>

    <!-- 爆款趋势 -->
    <div v-else class="space-y-4">
      <div class="tide-card p-5">
        <h2 class="text-base font-semibold">跨平台爆款视觉趋势与热门创作模板</h2>
        <p class="text-xs text-[#9096A5] mt-1">结合各平台高点击视觉风格，一键跳转至 AI 创作工作台复刻</p>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div v-for="tpl in trends" :key="tpl.id" class="tide-card p-4 flex flex-col justify-between">
          <div>
            <div class="flex items-center justify-between mb-2">
              <span class="font-semibold text-sm">{{ tpl.title }}</span>
              <el-tag size="small">{{ tpl.platform_tag || '全平台' }}</el-tag>
            </div>
            <p class="text-xs text-[#666E80] leading-relaxed">{{ tpl.description }}</p>
            <div class="text-xs text-[#9096A5] mt-2 bg-[#F8F9FC] p-2.5 rounded-lg line-clamp-3">{{ tpl.prompt_content }}</div>
          </div>
          <div class="flex items-center justify-between mt-3 pt-2 border-t border-[#F0F2F7] text-xs">
            <span class="text-[#9096A5]">热度引用 {{ tpl.usage_count }} 次</span>
            <el-button text type="primary" size="small" @click="router.push('/ai-image')">立即使用 →</el-button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { authApi, generationApi } from '@/api'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const section = computed(() => {
  if (route.path.includes('devices')) return 'devices'
  if (route.path.includes('trends')) return 'trends'
  return 'accounts'
})

const members = ref<any[]>([])
const devices = ref<any[]>([])
const trends = ref<any[]>([])

async function loadData() {
  if (section.value === 'accounts') members.value = await authApi.team()
  else if (section.value === 'devices') devices.value = await authApi.devices()
  else trends.value = await generationApi.templates()
}

watch(section, loadData)
onMounted(loadData)
</script>

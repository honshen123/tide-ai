<template>
  <div class="min-h-screen flex bg-[#F4F5F9] text-[#20232B]">
    <!-- 左侧固定导航栏（还原 TIDE 参考截图：柔和灰底 + 实心品牌蓝选中胶囊 + 底部账号积分栏） -->
    <aside class="w-[216px] shrink-0 bg-[#F4F5F9] flex flex-col fixed inset-y-0 left-0 z-30 select-none">
      <!-- TIDE 品牌 Logo -->
      <div class="h-16 px-5 flex items-center cursor-pointer" @click="router.push('/home')">
        <span class="text-[24px] font-black tracking-tight text-[#3E5BFF]">TIDE</span>
      </div>

      <!-- 导航分组 -->
      <nav class="flex-1 overflow-y-auto px-3 py-1 space-y-5">
        <div>
          <div class="px-3 mb-2 text-[11px] font-medium text-[#A0A6B5]">工作台</div>
          <router-link
            v-for="item in workspaceNav"
            :key="item.path"
            :to="item.path"
            class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-[14px] font-medium transition mb-1"
            :class="
              isActive(item.path)
                ? 'bg-[#3E5BFF] text-white shadow-[0_4px_12px_rgba(62,91,255,0.28)]'
                : 'text-[#2C313D] hover:bg-white/70'
            "
          >
            <el-icon :size="17"><component :is="item.icon" /></el-icon>
            <span>{{ item.label }}</span>
          </router-link>
        </div>

        <div>
          <div class="px-3 mb-2 text-[11px] font-medium text-[#A0A6B5]">运营</div>
          <router-link
            v-for="item in opsNav"
            :key="item.path"
            :to="item.path"
            class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-[14px] font-medium transition mb-1"
            :class="
              isActive(item.path)
                ? 'bg-[#3E5BFF] text-white shadow-[0_4px_12px_rgba(62,91,255,0.28)]'
                : 'text-[#2C313D] hover:bg-white/70'
            "
          >
            <el-icon :size="17"><component :is="item.icon" /></el-icon>
            <span>{{ item.label }}</span>
          </router-link>
        </div>

        <div>
          <div class="px-3 mb-2 text-[11px] font-medium text-[#A0A6B5]">空间</div>
          <router-link
            v-for="item in spaceNav"
            :key="item.path"
            :to="item.path"
            class="flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-[14px] font-medium transition mb-1"
            :class="
              isActive(item.path)
                ? 'bg-[#3E5BFF] text-white shadow-[0_4px_12px_rgba(62,91,255,0.28)]'
                : 'text-[#2C313D] hover:bg-white/70'
            "
          >
            <el-icon :size="17"><component :is="item.icon" /></el-icon>
            <span>{{ item.label }}</span>
          </router-link>
        </div>

        <div v-if="authStore.isAdmin">
          <div class="px-3 mb-2 text-[11px] font-medium text-[#A0A6B5]">管理</div>
          <button
            type="button"
            class="w-full flex items-center justify-between px-3.5 py-2.5 rounded-xl text-[14px] font-medium transition mb-1"
            :class="
              route.path.startsWith('/admin')
                ? 'bg-white text-[#3E5BFF] shadow-xs'
                : 'text-[#2C313D] hover:bg-white/70'
            "
            @click="adminExpanded = !adminExpanded"
          >
            <span class="flex items-center gap-3">
              <el-icon :size="17"><Setting /></el-icon>
              <span>SaaS 运营中心</span>
            </span>
            <el-icon :size="12" class="transition-transform" :class="adminExpanded ? 'rotate-180' : ''">
              <ArrowDown />
            </el-icon>
          </button>

          <div v-show="adminExpanded" class="pl-3 space-y-1">
            <router-link
              v-for="sub in adminSubNav"
              :key="sub.path"
              :to="sub.path"
              class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium transition"
              :class="
                isActive(sub.path)
                  ? 'bg-[#3E5BFF] text-white shadow-[0_4px_12px_rgba(62,91,255,0.28)]'
                  : 'text-[#525866] hover:bg-white/70 hover:text-[#20232B]'
              "
            >
              <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="isActive(sub.path) ? 'bg-white' : 'bg-[#C2C7D4]'" />
              <span>{{ sub.label }}</span>
            </router-link>
          </div>
        </div>
      </nav>

      <!-- 底部用户与积分信息栏（对齐参考截图左下角） -->
      <div class="p-3 border-t border-[#E6E8F0]">
        <el-dropdown trigger="click" placement="top-start" class="w-full" @command="onUserCommand">
          <div class="w-full flex items-center justify-between px-2 py-2 rounded-xl hover:bg-white/80 cursor-pointer transition">
            <div class="flex items-center gap-2.5 min-w-0">
              <div class="w-9 h-9 rounded-full bg-[#E5E7EE] text-[#20232B] flex items-center justify-center font-semibold text-sm shrink-0">
                {{ (authStore.user?.nickname || authStore.user?.username || 'M').slice(0, 1).toUpperCase() }}
              </div>
              <div class="min-w-0 leading-tight">
                <div class="text-[13px] font-semibold text-[#20232B] truncate">
                  {{ authStore.user?.nickname || authStore.user?.username }}
                </div>
                <div class="text-[11px] text-[#9096A5] mt-0.5 truncate">
                  {{ shortPlanName }} · {{ authStore.credits.available_credits }}
                </div>
              </div>
            </div>
            <el-icon class="text-[#9096A5]" :size="13"><ArrowDown /></el-icon>
          </div>
          <template #dropdown>
            <el-dropdown-menu>
              <el-dropdown-item command="checkin" :disabled="authStore.profile?.checked_in_today">
                {{ authStore.profile?.checked_in_today ? '今日已签到' : '每日签到领取 +20 积分' }}
              </el-dropdown-item>
              <el-dropdown-item command="billing">套餐升级与积分充值</el-dropdown-item>
              <el-dropdown-item v-if="authStore.isAdmin" command="admin">SaaS 管理后台</el-dropdown-item>
              <el-dropdown-item divided command="logout">退出登录</el-dropdown-item>
            </el-dropdown-menu>
          </template>
        </el-dropdown>
      </div>
    </aside>

    <!-- 右侧圆角主工作区容器 -->
    <div class="flex-1 ml-[216px] p-2.5 pl-0 flex flex-col min-w-0 min-h-screen">
      <div class="flex-1 bg-[#FAFBFD] rounded-2xl border border-[#ECEEF4] flex flex-col overflow-hidden shadow-[0_1px_4px_rgba(32,35,43,0.02)]">
        <!-- 轻量悬浮顶栏（保留积分余额、签到与消息通知，不破坏页面极简通透感） -->
        <header class="h-13 px-6 py-2.5 flex items-center justify-between border-b border-[#F0F2F7] bg-white/80 backdrop-blur">
          <div class="flex items-center gap-2 text-xs text-[#9096A5]">
            <span class="font-semibold text-[#20232B] text-[13.5px]">AI 创作工作台</span>
            <span>/</span>
            <span>{{ currentPageTitle }}</span>
          </div>

          <div class="flex items-center gap-2.5">
            <el-button
              size="small"
              round
              plain
              :type="authStore.profile?.checked_in_today ? 'info' : 'primary'"
              :disabled="authStore.profile?.checked_in_today"
              :loading="checkingIn"
              @click="handleCheckin"
            >
              {{ authStore.profile?.checked_in_today ? '已签到' : '签到 +20' }}
            </el-button>

            <div
              class="flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#EEF1FF] text-[#3E5BFF] text-xs font-semibold cursor-pointer hover:bg-[#E2E7FF] transition"
              @click="router.push('/billing')"
            >
              <span>⚡ {{ authStore.credits.available_credits }} 积分</span>
              <span v-if="authStore.credits.frozen_credits > 0" class="text-[11px] opacity-75">
                (冻结 {{ authStore.credits.frozen_credits }})
              </span>
            </div>

            <el-popover placement="bottom-end" :width="340" trigger="click" @show="loadNotices">
              <template #reference>
                <el-badge :value="authStore.profile?.unread_notices || 0" :hidden="!authStore.profile?.unread_notices">
                  <el-button circle size="small" :icon="Bell" />
                </el-badge>
              </template>
              <div class="space-y-2 max-h-80 overflow-y-auto">
                <div class="font-semibold text-sm pb-2 border-b border-[#E8EAF0]">消息通知</div>
                <div v-if="notices.length === 0" class="text-xs text-[#9096A5] py-4 text-center">暂无系统消息</div>
                <div
                  v-for="n in notices"
                  :key="n.id"
                  class="p-2.5 rounded-lg border text-xs cursor-pointer transition"
                  :class="n.is_read ? 'border-[#E8EAF0] bg-white' : 'border-[#3E5BFF]/30 bg-[#F5F7FF]'"
                  @click="readNotice(n)"
                >
                  <div class="font-medium text-[#20232B] flex justify-between">
                    <span>{{ n.title }}</span>
                    <span v-if="!n.is_read" class="text-[#3E5BFF]">未读</span>
                  </div>
                  <div class="text-[#666E80] mt-1 leading-relaxed">{{ n.content }}</div>
                  <div class="text-[10px] text-[#9096A5] mt-1">{{ n.created_at }}</div>
                </div>
              </div>
            </el-popover>
          </div>
        </header>

        <main class="flex-1 p-6 overflow-x-hidden">
          <router-view />
        </main>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import {
  ArrowDown,
  Bell,
  Calendar,
  CreditCard,
  FolderOpened,
  HomeFilled,
  Monitor,
  PictureFilled,
  Setting,
  TrendCharts,
  User,
  VideoCameraFilled,
} from '@element-plus/icons-vue'
import { useAuthStore } from '@/stores/auth'
import { authApi } from '@/api'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const checkingIn = ref(false)
const notices = ref<any[]>([])

const workspaceNav = [
  { path: '/home', label: '首页', icon: HomeFilled },
  { path: '/tasks', label: '发布任务', icon: Calendar },
  { path: '/ai-video', label: 'AI 视频', icon: VideoCameraFilled },
  { path: '/ai-image', label: 'AI 图片', icon: PictureFilled },
]

const opsNav = [
  { path: '/operations/accounts', label: '账号管理', icon: User },
  { path: '/operations/devices', label: '设备管理', icon: Monitor },
  { path: '/operations/trends', label: '爆款趋势', icon: TrendCharts },
]

const spaceNav = [
  { path: '/assets', label: '资产库', icon: FolderOpened },
  { path: '/billing', label: '套餐与积分', icon: CreditCard },
]

const adminSubNav = [
  { path: '/admin/dashboard', label: '控制台看板' },
  { path: '/admin/tenants', label: '商家管理' },
  { path: '/admin/users', label: '用户管理' },
  { path: '/admin/models', label: '模型与密钥中心' },
  { path: '/admin/tasks', label: '任务与队列监控' },
  { path: '/admin/credits', label: '积分与规则' },
  { path: '/admin/orders', label: '套餐与订单' },
  { path: '/admin/payments', label: '支付渠道配置' },
  { path: '/admin/settings', label: '系统配置' },
]

const adminExpanded = ref(route.path.startsWith('/admin'))
watch(
  () => route.path,
  (p) => {
    if (p.startsWith('/admin')) {
      adminExpanded.value = true
    }
  }
)

const currentPageTitle = computed(() => (route.meta?.title as string) || 'AI 创作')
const shortPlanName = computed(() => {
  const n = authStore.plan?.name || '轻享'
  return n.replace('体验版', '').replace('版', '') || '轻享'
})

function isActive(path: string) {
  return route.path === path || route.path.startsWith(path + '/')
}

async function handleCheckin() {
  checkingIn.value = true
  try {
    const res = await authApi.checkin()
    ElMessage.success(`签到成功，获得 +${res.credits_added} 积分！`)
    await authStore.fetchProfile()
  } finally {
    checkingIn.value = false
  }
}

async function loadNotices() {
  notices.value = await authApi.notices()
}

async function readNotice(n: any) {
  if (!n.is_read) {
    await authApi.markNoticeRead(n.id)
    n.is_read = 1
    await authStore.fetchProfile()
  }
}

async function onUserCommand(cmd: string) {
  if (cmd === 'checkin') await handleCheckin()
  else if (cmd === 'billing') router.push('/billing')
  else if (cmd === 'admin') router.push('/admin')
  else if (cmd === 'logout') {
    await authStore.logout()
    router.push('/login')
  }
}

onMounted(() => {
  if (!authStore.profile) authStore.fetchProfile()
})
</script>

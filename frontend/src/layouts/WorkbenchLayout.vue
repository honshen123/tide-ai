<template>
  <div class="min-h-screen flex bg-[#F4F5F9] text-[#20232B]">
    <!-- 左侧固定导航栏（还原 TIDE 参考截图：柔和灰底 + 实心品牌蓝选中胶囊 + 底部账号积分栏） -->
    <aside class="w-[216px] shrink-0 bg-[#F4F5F9] flex flex-col fixed inset-y-0 left-0 z-30 select-none">
      <!-- 品牌 Logo -->
      <div class="h-16 px-5 flex items-center cursor-pointer" @click="router.push('/home')">
        <img
          v-if="siteStore.hasCustomLogo"
          :src="siteStore.siteLogo"
          :alt="siteStore.siteName"
          class="max-h-8 max-w-[160px] object-contain"
          @error="siteStore.logoFailed = true"
        />
        <span v-else class="text-[24px] font-black tracking-tight text-[#3E5BFF]">TIDE</span>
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
          <router-link
            v-for="item in adminNav"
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
      </nav>

      <!-- 底部用户与套餐信息栏（左下角） -->
      <div class="p-3 border-t border-[#E6E8F0] space-y-2">
        <!-- 商家身份显示当前套餐与到期时间 -->
        <div
          v-if="!authStore.isAdmin && authStore.profile"
          class="rounded-xl bg-white border border-[#E6E8F0] hover:border-[#3E5BFF]/50 px-3 py-2.5 cursor-pointer transition"
          @click="router.push('/billing')"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-[#1A1D24] truncate">{{ planDisplayName }}</span>
            <span class="text-[11px] font-medium text-[#3E5BFF] shrink-0">
              {{ authStore.plan?.code === 'free' ? '升级' : '续费' }}
            </span>
          </div>
          <div class="text-[11px] mt-1 truncate" :class="planExpireClass">
            {{ planExpireText }}
          </div>
        </div>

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
              <TideIcon name="bolt" :size="13" />
              <span>{{ authStore.credits.available_credits }} 积分</span>
              <span v-if="authStore.credits.frozen_credits > 0" class="text-[11px] opacity-75">
                (冻结 {{ authStore.credits.frozen_credits }})
              </span>
            </div>

            <el-popover placement="bottom-end" :width="360" trigger="click" @show="loadNotices">
              <template #reference>
                <el-badge :value="authStore.profile?.unread_notices || 0" :hidden="!authStore.profile?.unread_notices">
                  <el-button circle size="small" :icon="Bell" />
                </el-badge>
              </template>
              <div class="space-y-2 max-h-80 overflow-y-auto">
                <div class="flex items-center justify-between pb-2 border-b border-[#E8EAF0]">
                  <span class="font-semibold text-sm text-[#1A1D24]">
                    消息通知
                    <span v-if="authStore.profile?.unread_notices" class="text-xs font-normal text-[#3E5BFF] ml-1">
                      ({{ authStore.profile.unread_notices }} 条未读)
                    </span>
                  </span>
                  <el-button
                    v-if="(authStore.profile?.unread_notices || 0) > 0 || notices.some((n) => !n.is_read)"
                    text
                    type="primary"
                    size="small"
                    :loading="markingAllRead"
                    @click="readAllNotices"
                  >
                    全部已读
                  </el-button>
                </div>
                <div v-if="notices.length === 0" class="text-xs text-[#9096A5] py-5 text-center">暂无消息通知</div>
                <div
                  v-for="n in notices"
                  :key="n.id"
                  class="p-2.5 rounded-lg border text-xs cursor-pointer transition"
                  :class="n.is_read ? 'border-[#E8EAF0] bg-white' : 'border-[#3E5BFF]/30 bg-[#F5F7FF]'"
                  @click="readNotice(n)"
                >
                  <div class="font-medium text-[#20232B] flex items-center justify-between gap-2">
                    <div class="flex items-center gap-1.5 min-w-0">
                      <el-tag size="small" :type="noticeTypeTag(n.notice_type)" effect="plain">{{ noticeTypeLabel(n.notice_type) }}</el-tag>
                      <span class="truncate">{{ n.title }}</span>
                    </div>
                    <span v-if="!n.is_read" class="text-[#3E5BFF] shrink-0">未读</span>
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
  Coin,
  Cpu,
  CreditCard,
  DataAnalysis,
  Document,
  FolderOpened,
  House,
  Key,
  List,
  Monitor,
  Picture,
  Present,
  Setting,
  Shop,
  Tickets,
  TrendCharts,
  User,
  VideoCamera,
  Wallet,
} from '@element-plus/icons-vue'
import { useAuthStore } from '@/stores/auth'
import { useSiteStore } from '@/stores/site'
import { authApi } from '@/api'
import TideIcon from '@/components/TideIcon.vue'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const siteStore = useSiteStore()
const checkingIn = ref(false)
const notices = ref<any[]>([])
const markingAllRead = ref(false)

const workspaceNav = [
  { path: '/home', label: '首页', icon: House },
  { path: '/tasks', label: '发布任务', icon: Calendar },
  { path: '/ai-video', label: 'AI 视频', icon: VideoCamera },
  { path: '/ai-image', label: 'AI 图片', icon: Picture },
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

const adminNav = [
  { path: '/admin/dashboard', label: '控制台', icon: DataAnalysis },
  { path: '/admin/tenants', label: '商家管理', icon: Shop },
  { path: '/admin/users', label: '用户管理', icon: User },
  { path: '/admin/roles', label: '角色管理', icon: Key },
  { path: '/admin/models', label: '模型管理', icon: Cpu },
  { path: '/admin/tasks', label: '任务监控', icon: List },
  { path: '/admin/credits', label: '积分管理', icon: Coin },
  { path: '/admin/orders', label: '订单管理', icon: Tickets },
  { path: '/admin/plans', label: '套餐管理', icon: Present },
  { path: '/admin/payments', label: '支付管理', icon: Wallet },
  { path: '/admin/logs', label: '日志管理', icon: Document },
  { path: '/admin/settings', label: '系统设置', icon: Setting },
]

const currentPageTitle = computed(() => (route.meta?.title as string) || 'AI 创作')
const shortPlanName = computed(() => {
  const n = authStore.plan?.name || '轻享'
  return n.replace('体验版', '').replace('版', '') || '轻享'
})

const planDisplayName = computed(() => authStore.plan?.name || '免费体验版')

const planExpireMeta = computed(() => {
  const raw = String(authStore.tenant?.plan_expire_at || '').trim()
  if (!raw) {
    return { text: '长期有效', status: 'normal' as const }
  }
  const dateOnly = raw.slice(0, 10)
  const expireTs = new Date(raw.replace(' ', 'T')).getTime()
  if (Number.isNaN(expireTs)) {
    return { text: `到期：${dateOnly}`, status: 'normal' as const }
  }
  const diffDays = Math.ceil((expireTs - Date.now()) / 86400000)
  if (diffDays < 0) {
    return { text: `已到期：${dateOnly}`, status: 'expired' as const }
  }
  if (diffDays <= 7) {
    return { text: `即将到期：${dateOnly}`, status: 'warning' as const }
  }
  return { text: `到期：${dateOnly}`, status: 'normal' as const }
})

const planExpireText = computed(() => planExpireMeta.value.text)
const planExpireClass = computed(() => {
  if (planExpireMeta.value.status === 'expired') return 'text-red-500 font-medium'
  if (planExpireMeta.value.status === 'warning') return 'text-amber-600 font-medium'
  return 'text-[#8C93A4]'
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

function noticeTypeLabel(t: string): string {
  const map: Record<string, string> = {
    task: '任务',
    billing: '账单',
    security: '安全',
    system: '系统',
  }
  return map[t] || '系统'
}

function noticeTypeTag(t: string): 'primary' | 'success' | 'warning' | 'danger' | 'info' {
  if (t === 'billing') return 'success'
  if (t === 'task') return 'primary'
  if (t === 'security') return 'danger'
  return 'info'
}

async function loadNotices() {
  notices.value = await authApi.notices()
  if (authStore.profile) {
    authStore.profile.unread_notices = notices.value.filter((n) => !n.is_read).length
  }
}

async function readNotice(n: any) {
  if (!n.is_read) {
    await authApi.markNoticeRead(n.id)
    n.is_read = 1
    await authStore.fetchProfile()
  }
}

async function readAllNotices() {
  markingAllRead.value = true
  try {
    await authApi.markAllNoticesRead()
    for (const n of notices.value) n.is_read = 1
    if (authStore.profile) {
      authStore.profile.unread_notices = 0
    }
    await authStore.fetchProfile()
    ElMessage.success('已全部标记为已读')
  } finally {
    markingAllRead.value = false
  }
}

watch(
  () => authStore.user?.id,
  () => {
    notices.value = []
  }
)

async function onUserCommand(cmd: string) {
  if (cmd === 'checkin') await handleCheckin()
  else if (cmd === 'billing') router.push('/billing')
  else if (cmd === 'admin') router.push('/admin')
  else if (cmd === 'logout') {
    notices.value = []
    await authStore.logout()
    router.push('/login')
  }
}

onMounted(() => {
  siteStore.load()
  if (!authStore.profile) authStore.fetchProfile()
})
</script>

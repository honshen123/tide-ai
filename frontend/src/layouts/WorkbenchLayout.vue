<template>
  <div class="min-h-screen flex bg-[#F4F5F9] text-[#20232B]">
    <!-- 左侧固定导航栏（桌面端常驻，窄屏/移动端自动收起为抽屉菜单） -->
    <aside class="hidden lg:flex w-[216px] shrink-0 bg-[#F4F5F9] flex-col fixed inset-y-0 left-0 z-30 select-none">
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

        <template v-if="authStore.isAdmin && visibleAdminNavGroups.length > 0">
          <div v-for="group in visibleAdminNavGroups" :key="group.title">
            <div class="px-3 mb-2 text-[11px] font-medium text-[#A0A6B5]">{{ group.title }}</div>
            <router-link
              v-for="item in group.items"
              :key="item.path"
              :to="item.path"
              class="flex items-center gap-3 px-3.5 py-2 rounded-xl text-[13.5px] font-medium transition mb-1"
              :class="
                isActive(item.path)
                  ? 'bg-[#3E5BFF] text-white shadow-[0_4px_12px_rgba(62,91,255,0.28)]'
                  : 'text-[#2C313D] hover:bg-white/70'
              "
            >
              <el-icon :size="16"><component :is="item.icon" /></el-icon>
              <span>{{ item.label }}</span>
            </router-link>
          </div>
        </template>
      </nav>

      <!-- 底部用户与套餐信息栏（左下角） -->
      <div class="p-3 border-t border-[#E6E8F0] space-y-2">
        <!-- 商家身份显示当前套餐、到期时间与预计可出图数 -->
        <div
          v-if="!authStore.isAdmin && authStore.profile"
          class="rounded-xl bg-gradient-to-br from-white to-[#F4F6FF] border border-[#DCE3FF] hover:border-[#3E5BFF]/60 px-3 py-2.5 cursor-pointer transition shadow-[0_2px_8px_rgba(62,91,255,0.06)]"
          @click="router.push('/billing')"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-[#1A1D24] truncate">{{ planDisplayName }}</span>
            <span class="text-[11px] font-semibold text-[#3E5BFF] bg-[#ECEFFF] px-1.5 py-0.5 rounded-md shrink-0">
              {{ authStore.plan?.code === 'free' ? '升级' : '续费' }}
            </span>
          </div>
          <div class="flex items-center justify-between gap-1.5 mt-1.5 text-[11px]">
            <span class="truncate" :class="planExpireClass">{{ planExpireText }}</span>
          </div>
          <div class="mt-1.5 pt-1.5 border-t border-[#E6EBFA] flex items-center justify-between text-[11px] text-[#666E80]">
            <span>约可出 1K 主图</span>
            <span class="font-semibold text-[#20232B] tide-num">{{ Math.floor((authStore.credits.available_credits || 0) / 16) }} 张</span>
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
              <el-dropdown-item v-if="authStore.profile?.checkin_enabled === true && Number(authStore.profile?.checkin_credits) > 0" command="checkin" :disabled="authStore.profile?.checked_in_today">
                {{ authStore.profile?.checked_in_today ? '今日已签到' : `每日签到领取 +${authStore.profile.checkin_credits} 积分` }}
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
    <div class="flex-1 lg:ml-[216px] p-2.5 lg:pl-0 flex flex-col min-w-0 min-h-screen">
      <div class="flex-1 bg-[#FAFBFD] rounded-2xl border border-[#ECEEF4] flex flex-col overflow-hidden shadow-[0_1px_4px_rgba(32,35,43,0.02)]">
        <!-- 轻量悬浮顶栏（保留积分余额、签到与消息通知，不破坏页面极简通透感） -->
        <header class="h-13 px-3 sm:px-6 py-2.5 flex items-center justify-between gap-2 border-b border-[#F0F2F7] bg-white/80 backdrop-blur">
          <div class="flex items-center gap-2 text-xs text-[#9096A5] min-w-0">
            <button
              type="button"
              aria-label="打开导航菜单"
              class="lg:hidden inline-flex items-center justify-center w-8 h-8 rounded-lg border border-[#E5E8F0] text-[#2C313D] hover:bg-[#F4F6FA] shrink-0"
              @click="mobileMenuOpen = true"
            >
              <el-icon :size="16"><IconMenu /></el-icon>
            </button>
            <span class="font-semibold text-[#20232B] text-[13.5px] shrink-0">AI 创作工作台</span>
            <span class="hidden sm:inline">/</span>
            <span class="hidden sm:inline truncate">{{ currentPageTitle }}</span>
          </div>

          <div class="flex items-center gap-2.5">
            <el-button
              v-if="authStore.profile?.checkin_enabled === true && Number(authStore.profile?.checkin_credits) > 0"
              size="small"
              round
              plain
              :type="authStore.profile?.checked_in_today ? 'info' : 'primary'"
              :disabled="authStore.profile?.checked_in_today"
              :loading="checkingIn"
              @click="handleCheckin"
            >
              {{ authStore.profile?.checked_in_today ? '已签到' : `签到 +${authStore.profile.checkin_credits}` }}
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

            <el-popover
              placement="bottom-end"
              :width="400"
              trigger="click"
              :popper-style="{
                padding: '0',
                borderRadius: '16px',
                overflow: 'hidden',
                border: '1px solid #ECEEF4',
                boxShadow: '0 16px 40px rgba(15, 23, 42, 0.12)',
              }"
              @show="loadNotices"
            >
              <template #reference>
                <el-badge :value="authStore.profile?.unread_notices || 0" :hidden="!authStore.profile?.unread_notices">
                  <el-button circle size="small" :icon="Bell" />
                </el-badge>
              </template>

              <div class="bg-white">
                <!-- 顶部标题栏 + 筛选切换 -->
                <div class="px-4 pt-3.5 pb-2.5 border-b border-[#F0F2F7] space-y-2.5">
                  <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                      <span class="text-[14px] font-semibold text-[#1A1D24]">消息通知</span>
                      <span
                        v-if="unreadNoticeCount > 0"
                        class="px-2 py-0.5 rounded-full bg-[#EEF1FF] text-[#3E5BFF] text-[11px] font-medium"
                      >
                        {{ unreadNoticeCount }} 未读
                      </span>
                    </div>
                    <button
                      v-if="unreadNoticeCount > 0"
                      type="button"
                      class="text-xs font-medium text-[#3E5BFF] hover:text-[#2B47E8] disabled:opacity-50 transition"
                      :disabled="markingAllRead"
                      @click="readAllNotices"
                    >
                      {{ markingAllRead ? '处理中...' : '全部已读' }}
                    </button>
                  </div>

                  <div class="flex items-center gap-4 text-xs">
                    <button
                      type="button"
                      class="pb-1 border-b-2 transition"
                      :class="
                        noticeFilter === 'all'
                          ? 'border-[#3E5BFF] text-[#1A1D24] font-semibold'
                          : 'border-transparent text-[#8C93A4] hover:text-[#4B5262]'
                      "
                      @click="noticeFilter = 'all'"
                    >
                      全部消息 ({{ notices.length }})
                    </button>
                    <button
                      type="button"
                      class="pb-1 border-b-2 transition"
                      :class="
                        noticeFilter === 'unread'
                          ? 'border-[#3E5BFF] text-[#1A1D24] font-semibold'
                          : 'border-transparent text-[#8C93A4] hover:text-[#4B5262]'
                      "
                      @click="noticeFilter = 'unread'"
                    >
                      未读 ({{ unreadNoticeCount }})
                    </button>
                  </div>
                </div>

                <!-- 消息列表区 -->
                <div class="max-h-[380px] overflow-y-auto divide-y divide-[#F2F4F8]">
                  <div v-if="filteredNotices.length === 0" class="py-10 px-6 flex flex-col items-center justify-center text-center">
                    <div class="w-11 h-11 rounded-full bg-[#F5F7FA] text-[#9096A5] flex items-center justify-center mb-2.5">
                      <el-icon :size="18"><Bell /></el-icon>
                    </div>
                    <div class="text-[13px] font-medium text-[#4B5262]">
                      {{ noticeFilter === 'unread' ? '没有未读消息' : '暂无消息通知' }}
                    </div>
                    <div class="text-[11.5px] text-[#9AA1B2] mt-1">
                      订单变动、积分入账及创作任务提醒将在此展示
                    </div>
                  </div>

                  <div
                    v-for="n in filteredNotices"
                    :key="n.id"
                    class="px-4 py-3.5 flex items-start gap-3 cursor-pointer transition"
                    :class="n.is_read ? 'bg-white hover:bg-[#FAFBFD]' : 'bg-[#F8FAFF] hover:bg-[#F2F6FF]'"
                    @click="readNotice(n)"
                  >
                    <div
                      class="w-8 h-8 rounded-full flex items-center justify-center shrink-0 mt-0.5"
                      :class="noticeIconStyle(n.notice_type)"
                    >
                      <el-icon :size="15"><component :is="noticeIconComponent(n.notice_type)" /></el-icon>
                    </div>

                    <div class="min-w-0 flex-1">
                      <div class="flex items-center justify-between gap-2">
                        <span
                          class="text-[13px] truncate"
                          :class="n.is_read ? 'font-medium text-[#4B5262]' : 'font-semibold text-[#1A1D24]'"
                        >
                          {{ n.title }}
                        </span>
                        <div class="flex items-center gap-1.5 shrink-0">
                          <span class="text-[11px] text-[#9AA1B2]">{{ formatNoticeTime(n.created_at) }}</span>
                          <span v-if="!n.is_read" class="w-1.5 h-1.5 rounded-full bg-[#3E5BFF]" />
                        </div>
                      </div>
                      <p class="text-[12px] text-[#666E80] mt-1 leading-[1.6] line-clamp-3">
                        {{ n.content }}
                      </p>
                      <div class="mt-1.5 text-[11px] text-[#9AA1B2]">
                        {{ noticeTypeLabel(n.notice_type) }}
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </el-popover>
          </div>
        </header>

        <main class="flex-1 p-3 sm:p-6 overflow-x-hidden">
          <router-view />
        </main>
      </div>
    </div>

    <!-- 窄屏/移动端抽屉导航 -->
    <el-drawer v-model="mobileMenuOpen" direction="ltr" size="240px" :with-header="false" class="lg:hidden">
      <div class="flex flex-col h-full select-none">
        <div class="h-12 flex items-center mb-3 cursor-pointer" @click="mobileMenuOpen = false; router.push('/home')">
          <span class="text-[22px] font-black tracking-tight text-[#3E5BFF]">TIDE</span>
        </div>
        <nav class="flex-1 overflow-y-auto space-y-4">
          <div>
            <div class="px-2 mb-1.5 text-[11px] font-medium text-[#A0A6B5]">工作台</div>
            <router-link
              v-for="item in workspaceNav"
              :key="`m-${item.path}`"
              :to="item.path"
              class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13.5px] font-medium transition mb-1"
              :class="isActive(item.path) ? 'bg-[#3E5BFF] text-white' : 'text-[#2C313D] hover:bg-[#F4F5F9]'"
              @click="mobileMenuOpen = false"
            >
              <el-icon :size="16"><component :is="item.icon" /></el-icon>
              <span>{{ item.label }}</span>
            </router-link>
          </div>
          <div>
            <div class="px-2 mb-1.5 text-[11px] font-medium text-[#A0A6B5]">运营</div>
            <router-link
              v-for="item in opsNav"
              :key="`m-${item.path}`"
              :to="item.path"
              class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13.5px] font-medium transition mb-1"
              :class="isActive(item.path) ? 'bg-[#3E5BFF] text-white' : 'text-[#2C313D] hover:bg-[#F4F5F9]'"
              @click="mobileMenuOpen = false"
            >
              <el-icon :size="16"><component :is="item.icon" /></el-icon>
              <span>{{ item.label }}</span>
            </router-link>
          </div>
          <div>
            <div class="px-2 mb-1.5 text-[11px] font-medium text-[#A0A6B5]">空间</div>
            <router-link
              v-for="item in spaceNav"
              :key="`m-${item.path}`"
              :to="item.path"
              class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13.5px] font-medium transition mb-1"
              :class="isActive(item.path) ? 'bg-[#3E5BFF] text-white' : 'text-[#2C313D] hover:bg-[#F4F5F9]'"
              @click="mobileMenuOpen = false"
            >
              <el-icon :size="16"><component :is="item.icon" /></el-icon>
              <span>{{ item.label }}</span>
            </router-link>
          </div>
        </nav>
      </div>
    </el-drawer>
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
  Collection,
  Cpu,
  CreditCard,
  DataAnalysis,
  Document,
  FolderOpened,
  House,
  Key,
  List,
  Menu as IconMenu,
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
const noticeFilter = ref<'all' | 'unread'>('all')
const markingAllRead = ref(false)
const unreadNoticeCount = computed(() => notices.value.filter((n) => !n.is_read).length)
const filteredNotices = computed(() =>
  noticeFilter.value === 'unread' ? notices.value.filter((n) => !n.is_read) : notices.value
)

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

const adminNavGroups = [
  {
    title: '经营总览',
    items: [
      { path: '/admin/dashboard', label: '控制台', icon: DataAnalysis, permission: 'admin:dashboard:view' },
    ],
  },
  {
    title: '客户与订单',
    items: [
      { path: '/admin/tenants', label: '商家管理', icon: Shop, permission: 'admin:tenant:view' },
      { path: '/admin/orders', label: '订单管理', icon: Tickets, permission: 'admin:order:view' },
      { path: '/admin/plans', label: '套餐管理', icon: Present, permission: 'admin:order:view' },
      { path: '/admin/credits', label: '积分管理', icon: Coin, permission: 'admin:credit:view' },
    ],
  },
  {
    title: '内容与资源',
    items: [
      { path: '/admin/templates', label: '模版管理', icon: Collection, permission: 'admin:template:view' },
      { path: '/admin/models', label: '模型管理', icon: Cpu, permission: 'admin:model:view' },
      { path: '/admin/tasks', label: '任务监控', icon: List, permission: 'admin:task:view' },
    ],
  },
  {
    title: '安全与系统',
    items: [
      { path: '/admin/users', label: '用户管理', icon: User, permission: 'admin:user:view' },
      { path: '/admin/roles', label: '角色管理', icon: Key, permission: 'admin:user:view' },
      { path: '/admin/payments', label: '支付管理', icon: Wallet, permission: 'admin:order:view' },
      { path: '/admin/logs', label: '日志管理', icon: Document, permission: 'admin:system:view' },
      { path: '/admin/settings', label: '系统设置', icon: Setting, permission: 'admin:system:view' },
    ],
  },
]

const visibleAdminNavGroups = computed(() =>
  adminNavGroups
    .map((g) => ({
      title: g.title,
      items: g.items.filter((item) => !item.permission || authStore.hasPermission(item.permission)),
    }))
    .filter((g) => g.items.length > 0)
)

const mobileMenuOpen = ref(false)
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
    task: '任务进度',
    billing: '账单与积分',
    security: '安全提醒',
    system: '系统消息',
  }
  return map[t] || '系统消息'
}

function noticeIconComponent(t: string) {
  if (t === 'billing') return Coin
  if (t === 'task') return Picture
  if (t === 'security') return Key
  return Bell
}

function noticeIconStyle(t: string): string {
  if (t === 'billing') return 'bg-[#ECFDF5] text-[#059669]'
  if (t === 'task') return 'bg-[#EEF1FF] text-[#3E5BFF]'
  if (t === 'security') return 'bg-[#FEF3C7] text-[#D97706]'
  return 'bg-[#F2F4F8] text-[#5B6275]'
}

function formatNoticeTime(raw?: string): string {
  if (!raw) return ''
  const dt = new Date(String(raw).replace(' ', 'T'))
  if (Number.isNaN(dt.getTime())) return String(raw)
  const diffSec = Math.floor((Date.now() - dt.getTime()) / 1000)
  if (diffSec < 60 && diffSec >= 0) return '刚刚'
  if (diffSec < 3600 && diffSec >= 0) return `${Math.floor(diffSec / 60)} 分钟前`
  const now = new Date()
  const hh = String(dt.getHours()).padStart(2, '0')
  const mm = String(dt.getMinutes()).padStart(2, '0')
  if (dt.getFullYear() === now.getFullYear() && dt.getMonth() === now.getMonth() && dt.getDate() === now.getDate()) {
    return `今天 ${hh}:${mm}`
  }
  const mo = String(dt.getMonth() + 1).padStart(2, '0')
  const dd = String(dt.getDate()).padStart(2, '0')
  return `${mo}-${dd} ${hh}:${mm}`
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

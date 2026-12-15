import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    {
      path: '/login',
      name: 'Login',
      component: () => import('@/views/auth/LoginView.vue'),
      meta: { public: true, title: '登录' },
    },
    {
      path: '/',
      component: () => import('@/layouts/WorkbenchLayout.vue'),
      redirect: '/home',
      children: [
        { path: 'home', name: 'AiHome', component: () => import('@/views/ai-home/AiHomeView.vue'), meta: { title: 'AI 创作首页' } },
        { path: 'ai-image', name: 'AiImage', component: () => import('@/views/ai-image/AiImageStudioView.vue'), meta: { title: 'AI 图片工作台' } },
        { path: 'ai-video', name: 'AiVideo', component: () => import('@/views/ai-video/AiVideoView.vue'), meta: { title: 'AI 视频创作' } },
        { path: 'tasks', name: 'TaskCenter', component: () => import('@/views/task-center/TaskCenterView.vue'), meta: { title: '发布任务与任务中心' } },
        { path: 'assets', name: 'AssetLibrary', component: () => import('@/views/asset-library/AssetLibraryView.vue'), meta: { title: '素材资产库' } },
        { path: 'billing', name: 'Billing', component: () => import('@/views/billing/BillingView.vue'), meta: { title: '套餐与积分中心' } },
        { path: 'operations/accounts', name: 'OpsAccounts', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '账号管理' } },
        { path: 'operations/devices', name: 'OpsDevices', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '设备管理' } },
        { path: 'operations/trends', name: 'OpsTrends', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '爆款趋势' } },
        { path: 'admin', name: 'AdminConsole', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: 'SaaS 平台运营中心', requiresAdmin: true } },
      ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/home' },
  ],
})

router.beforeEach(async (to) => {
  const authStore = useAuthStore()
  if (to.meta.public) {
    if (authStore.isAuthenticated && to.path === '/login') {
      return '/home'
    }
    return true
  }
  if (!authStore.isAuthenticated) {
    return '/login'
  }
  if (!authStore.profile) {
    try {
      await authStore.fetchProfile()
    } catch {
      return '/login'
    }
  }
  if (to.meta.requiresAdmin && !authStore.isAdmin) {
    return '/home'
  }
  return true
})

export default router

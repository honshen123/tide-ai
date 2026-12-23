import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', alias: ['/welcome'], name: 'Welcome', component: () => import('@/views/public/WelcomeView.vue'), meta: { public: true, title: 'TIDE 潮汐 AI 电商内容工作台' } },
    { path: '/change-password', name: 'ChangePassword', component: () => import('@/views/auth/ChangePasswordView.vue'), meta: { title: '修改密码' } },
    {
      path: '/login',
      name: 'Login',
      component: () => import('@/views/auth/LoginView.vue'),
      meta: { public: true, title: '登录' },
    },
    {
      path: '/',
      component: () => import('@/layouts/WorkbenchLayout.vue'),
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
        { path: 'admin', name: 'AdminEntry', redirect: '/admin/dashboard', meta: { requiresAdmin: true } },
        { path: 'admin/dashboard', name: 'AdminDashboard', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '控制台', requiresAdmin: true, adminTab: 'dashboard', adminPermission: 'admin:dashboard:view' } },
        { path: 'admin/tenants', name: 'AdminTenants', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '商家管理', requiresAdmin: true, adminTab: 'tenants', adminPermission: 'admin:tenant:view' } },
        { path: 'admin/users', name: 'AdminUsers', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '用户管理', requiresAdmin: true, adminTab: 'users', adminPermission: 'admin:user:view' } },
        { path: 'admin/roles', name: 'AdminRoles', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '角色管理', requiresAdmin: true, adminTab: 'roles', adminPermission: 'admin:user:view' } },
        { path: 'admin/models', name: 'AdminModels', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '模型管理', requiresAdmin: true, adminTab: 'models', adminPermission: 'admin:model:view' } },
        { path: 'admin/templates', name: 'AdminTemplates', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '模版管理', requiresAdmin: true, adminTab: 'templates', adminPermission: 'admin:template:view' } },
        { path: 'admin/tasks', name: 'AdminTasks', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '任务监控', requiresAdmin: true, adminTab: 'tasks', adminPermission: 'admin:task:view' } },
        { path: 'admin/credits', name: 'AdminCredits', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '积分管理', requiresAdmin: true, adminTab: 'credits', adminPermission: 'admin:credit:view' } },
        { path: 'admin/orders', name: 'AdminOrders', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '订单管理', requiresAdmin: true, adminTab: 'orders', adminPermission: 'admin:order:view' } },
        { path: 'admin/plans', name: 'AdminPlans', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '套餐管理', requiresAdmin: true, adminTab: 'plans', adminPermission: 'admin:order:view' } },
        { path: 'admin/payments', name: 'AdminPayments', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '支付管理', requiresAdmin: true, adminTab: 'payments', adminPermission: 'admin:order:view' } },
        { path: 'admin/settings', name: 'AdminSettings', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '系统设置', requiresAdmin: true, adminTab: 'settings', adminPermission: 'admin:system:view' } },
        { path: 'admin/logs', name: 'AdminLogs', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '日志管理', requiresAdmin: true, adminTab: 'logs', adminPermission: 'admin:system:view' } },
      ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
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
  if (authStore.profile?.password_change_required && to.path !== '/change-password') return '/change-password'
  if (to.meta.workspacePermission && !authStore.hasPermission(String(to.meta.workspacePermission))) return '/home'
  if (to.meta.requiresAdmin) {
    if (!authStore.isAdmin) return '/home'
    const reqPerm = to.meta.adminPermission ? String(to.meta.adminPermission) : ''
    if (reqPerm && !authStore.hasPermission(reqPerm)) {
      const adminFallbacks: Array<{ path: string; perm: string }> = [
        { path: '/admin/dashboard', perm: 'admin:dashboard:view' },
        { path: '/admin/tenants', perm: 'admin:tenant:view' },
        { path: '/admin/users', perm: 'admin:user:view' },
        { path: '/admin/models', perm: 'admin:model:view' },
        { path: '/admin/templates', perm: 'admin:template:view' },
        { path: '/admin/tasks', perm: 'admin:task:view' },
        { path: '/admin/credits', perm: 'admin:credit:view' },
        { path: '/admin/orders', perm: 'admin:order:view' },
        { path: '/admin/logs', perm: 'admin:system:view' },
        { path: '/admin/settings', perm: 'admin:system:view' },
      ]
      const firstAllowed = adminFallbacks.find((x) => authStore.hasPermission(x.perm))
      if (firstAllowed && firstAllowed.path !== to.path) return firstAllowed.path
      return '/home'
    }
  }
  return true
})

export default router

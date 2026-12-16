import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/change-password', name: 'ChangePassword', component: () => import('@/views/auth/ChangePasswordView.vue'), meta: { title: '修改密码' } },
    { path: '/welcome', name: 'Welcome', component: () => import('@/views/public/WelcomeView.vue'), meta: { public: true, title: '产品与价格' } },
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
        { path: 'visual-catalog', name: 'VisualCatalog', component: () => import('@/views/catalog/VisualCatalogView.vue'), meta: { title: '商品与品牌目录', workspacePermission: 'workspace:create' } },
        { path: 'visual-batches', name: 'VisualBatches', component: () => import('@/views/visual-batches/VisualBatchesView.vue'), meta: { title: '批次视觉生产', workspacePermission: 'workspace:create' } },
        { path: 'visual-pro', name: 'VisualPro', component: () => import('@/views/visual-pro/VisualProView.vue'), meta: { title: '商品视觉生产专业版', workspacePermission: 'workspace:create' } },
        { path: 'ai-image', name: 'AiImage', component: () => import('@/views/ai-image/AiImageStudioView.vue'), meta: { title: 'AI 图片工作台' } },
        { path: 'ai-video', name: 'AiVideo', component: () => import('@/views/ai-video/AiVideoView.vue'), meta: { title: 'AI 视频创作' } },
        { path: 'tasks', name: 'TaskCenter', component: () => import('@/views/task-center/TaskCenterView.vue'), meta: { title: '发布任务与任务中心' } },
        { path: 'assets', name: 'AssetLibrary', component: () => import('@/views/asset-library/AssetLibraryView.vue'), meta: { title: '素材资产库' } },
        { path: 'billing', name: 'Billing', component: () => import('@/views/billing/BillingView.vue'), meta: { title: '套餐与积分中心' } },
        { path: 'operations/accounts', name: 'OpsAccounts', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '账号管理' } },
        { path: 'operations/devices', name: 'OpsDevices', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '设备管理' } },
        { path: 'operations/trends', name: 'OpsTrends', component: () => import('@/views/operations/OperationsView.vue'), meta: { title: '爆款趋势' } },
        { path: 'admin', redirect: '/admin/dashboard', meta: { requiresAdmin: true } },
        { path: 'admin/dashboard', name: 'AdminDashboard', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '控制台', requiresAdmin: true, adminTab: 'dashboard' } },
        { path: 'admin/tenants', name: 'AdminTenants', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '商家管理', requiresAdmin: true, adminTab: 'tenants' } },
        { path: 'admin/users', name: 'AdminUsers', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '用户管理', requiresAdmin: true, adminTab: 'users' } },
        { path: 'admin/roles', name: 'AdminRoles', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '角色管理', requiresAdmin: true, adminTab: 'roles' } },
        { path: 'admin/models', name: 'AdminModels', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '模型管理', requiresAdmin: true, adminTab: 'models' } },
        { path: 'admin/tasks', name: 'AdminTasks', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '任务监控', requiresAdmin: true, adminTab: 'tasks' } },
        { path: 'admin/credits', name: 'AdminCredits', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '积分管理', requiresAdmin: true, adminTab: 'credits' } },
        { path: 'admin/orders', name: 'AdminOrders', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '订单管理', requiresAdmin: true, adminTab: 'orders' } },
        { path: 'admin/payments', name: 'AdminPayments', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '支付配置', requiresAdmin: true, adminTab: 'payments' } },
        { path: 'admin/settings', name: 'AdminSettings', component: () => import('@/views/admin/AdminConsoleView.vue'), meta: { title: '系统设置', requiresAdmin: true, adminTab: 'settings' } },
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
  if (authStore.profile?.password_change_required && to.path !== '/change-password') return '/change-password'
  if (to.meta.workspacePermission && !authStore.hasPermission(String(to.meta.workspacePermission))) return '/home'
  if (to.meta.requiresAdmin && !authStore.isAdmin) {
    return '/home'
  }
  return true
})

export default router

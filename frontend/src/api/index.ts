import { http, makeIdempotencyKey } from './http'

export const authApi = {
  login: (data: { username: string; password: string }) => http.post('/auth/login', data) as Promise<any>,
  register: (data: { username: string; email: string; password: string; company_name?: string; nickname?: string; invite_code?: string; verify_code?: string; agree_terms?: boolean }) =>
    http.post('/auth/register', data) as Promise<any>,
  sendCode: (data: { email: string; purpose: 'register' | 'reset_password' }) =>
    http.post('/auth/send-code', data) as Promise<any>,
  resetPassword: (data: { email: string; verify_code: string; new_password: string }) =>
    http.post('/auth/reset-password', data) as Promise<any>,
  legalDocuments: () => http.get('/legal/documents') as Promise<any>,
  siteConfig: () => http.get('/public/site-config') as Promise<any>,
  submitEnterpriseLead: (data: {
    contact_name: string
    company_name: string
    contact_info: string
    email?: string
    monthly_volume?: string
    requirements?: string
  }) => http.post('/leads/enterprise', data) as Promise<any>,
  logout: () => http.post('/auth/logout') as Promise<any>,
  profile: () => http.get('/user/profile') as Promise<any>,
  updateProfile: (data: any) => http.put('/user/profile', data) as Promise<any>,
  checkin: () => http.post('/user/checkin') as Promise<any>,
  notices: () => http.get('/user/notices') as Promise<any[]>,
  markNoticeRead: (id: number) => http.post(`/user/notices/${id}/read`) as Promise<any>,
  markAllNoticesRead: () => http.post('/user/notices/read-all') as Promise<any>,
  devices: () => http.get('/user/devices') as Promise<any>,
  sessions: () => http.get('/user/sessions') as Promise<any[]>,
  revokeSession: (jti: string) => http.delete(`/user/sessions/${jti}`) as Promise<any>,
  revokeOtherSessions: () => http.post('/user/sessions/revoke-others') as Promise<any>,
  team: () => http.get('/user/team') as Promise<any[]>,
  createTeamMember: (data: any) => http.post('/user/team', data) as Promise<any>,
  updateTeamMember: (id: number, data: any) => http.put(`/user/team/${id}`, data) as Promise<any>,
  deleteTeamMember: (id: number) => http.delete(`/user/team/${id}`) as Promise<any>,
  invitations: () => http.get('/user/team/invitations') as Promise<any[]>,
  createInvitation: (data: { email: string; member_role: string }) => http.post('/user/team/invitations', data) as Promise<any>,
  revokeInvitation: (id: number) => http.delete(`/user/team/invitations/${id}`) as Promise<any>,
  trends: (params?: any) => http.get('/operations/trends', { params }) as Promise<any>,
  dicts: () => http.get('/dicts') as Promise<any>,
}

export const assetApi = {
  list: (params?: any) => http.get('/assets', { params }) as Promise<any>,
  upload: (file: File, category = 'upload', folderId?: number | null) => {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('category', category)
    if (folderId) fd.append('folder_id', String(folderId))
    return http.post('/assets/upload', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) as Promise<any>
  },
  update: (id: number, data: any) => http.put(`/assets/${id}`, data) as Promise<any>,
  delete: (id: number) => http.delete(`/assets/${id}`) as Promise<any>,
  batchDelete: (ids: number[]) => http.post('/assets/batch-delete', { ids }) as Promise<any>,
  toggleFavorite: (id: number) => http.post(`/assets/${id}/favorite`) as Promise<any>,
  restore: (id: number) => http.post(`/assets/${id}/restore`) as Promise<any>,
  folders: () => http.get('/assets/folders') as Promise<any[]>,
  createFolder: (name: string) => http.post('/assets/folders', { name }) as Promise<any>,
  deleteFolder: (id: number) => http.delete(`/assets/folders/${id}`) as Promise<any>,
  tags: () => http.get('/assets/tags') as Promise<any[]>,
  createTag: (name: string, color = '#405CFF') => http.post('/assets/tags', { name, color }) as Promise<any>,
}

export const modelApi = {
  available: (modelType?: string) => http.get('/models/available', { params: modelType ? { model_type: modelType } : {} }) as Promise<any[]>,
  test: (modelId: number) => http.post('/models/test', { model_id: modelId }) as Promise<any>,
}

export const creditApi = {
  account: () => http.get('/credits/account') as Promise<any>,
  transactions: (params?: any) => http.get('/credits/transactions', { params }) as Promise<any>,
  estimate: (params: { model_id?: number; task_type?: string; resolution?: string; quantity?: number; duration?: number }) =>
    http.get('/credits/estimate', { params }) as Promise<any>,
  rules: () => http.get('/credits/rules') as Promise<any[]>,
}

export const generationApi = {
  image: (data: any) =>
    http.post('/generation/image', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('img') } }) as Promise<any>,
  productSet: (data: any) =>
    http.post('/generation/product-set', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('pset') } }) as Promise<any>,
  detailPage: (data: any) =>
    http.post('/generation/detail-page', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('dtl') } }) as Promise<any>,
  skuBatch: (data: any) =>
    http.post('/generation/sku-batch', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('sku') } }) as Promise<any>,
  skuParseExcel: (file: File) => {
    const fd = new FormData()
    fd.append('file', file)
    return http.post('/generation/sku-parse-excel', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) as Promise<any>
  },
  downloadSkuTemplateXlsx: async () => {
    const token = localStorage.getItem('tide_access_token') || ''
    const resp = await fetch('/api/v1/generation/sku-template-xlsx', { headers: { Authorization: `Bearer ${token}` } })
    if (!resp.ok) throw new Error('下载 Excel 模板失败')
    const blob = await resp.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'tide_sku_template.xlsx'
    a.click()
    URL.revokeObjectURL(url)
  },
  replicate: (data: any) =>
    http.post('/generation/replicate', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('rep') } }) as Promise<any>,
  video: (data: any) =>
    http.post('/generation/video', data, { headers: { 'X-Idempotency-Key': makeIdempotencyKey('vid') } }) as Promise<any>,
  assist: (data: any) => http.post('/generation/assist', data) as Promise<any>,
  templates: (category?: string, params?: Record<string, any>) =>
    http.get('/generation/templates', { params: { ...(category ? { category } : {}), ...(params || {}) } }) as Promise<any[]>,
  createTemplate: (data: any) => http.post('/generation/templates', data) as Promise<any>,
  updateTemplate: (id: number, data: any) => http.put(`/generation/templates/${id}`, data) as Promise<any>,
  deleteTemplate: (id: number) => http.delete(`/generation/templates/${id}`) as Promise<any>,
  toggleTemplateFavorite: (id: number) => http.post(`/generation/templates/${id}/favorite`) as Promise<any>,
  recordTemplateUse: (id: number) => http.post(`/generation/templates/${id}/use`) as Promise<any>,
  history: (params?: any) => http.get('/generation/history', { params }) as Promise<any>,
}

export const taskApi = {
  list: (params?: any) => http.get('/tasks', { params }) as Promise<any>,
  detail: (taskNo: string) => http.get(`/tasks/${taskNo}`) as Promise<any>,
  retry: (taskNo: string) => http.post(`/tasks/${taskNo}/retry`) as Promise<any>,
  regenerateSubtask: (taskNo: string, subtaskId: number, prompt?: string) =>
    http.post(`/tasks/${taskNo}/subtasks/${subtaskId}/regenerate`, prompt ? { prompt } : {}) as Promise<any>,
  replaceResultAsset: (taskNo: string, resultId: number, assetFileId: number) =>
    http.post(`/tasks/${taskNo}/results/${resultId}/replace-asset`, { asset_file_id: assetFileId }) as Promise<any>,
  cancel: (taskNo: string) => http.post(`/tasks/${taskNo}/cancel`) as Promise<any>,
  batchRetry: (taskNos: string[]) => http.post('/tasks/batch-retry', { task_nos: taskNos }) as Promise<any>,
  batchDelete: (taskNos: string[]) => http.post('/tasks/batch-delete', { task_nos: taskNos }) as Promise<any>,
  createStreamToken: () => http.post('/tasks/stream-token') as Promise<any>,
  createDownloadToken: (taskNo: string) => http.post(`/tasks/${taskNo}/download-token`) as Promise<any>,
}

export const agentApi = {
  skills: () => http.get('/agent/skills') as Promise<any[]>,
  conversations: () => http.get('/agent/conversations') as Promise<any[]>,
  conversationDetail: (no: string) => http.get(`/agent/conversations/${no}`) as Promise<any>,
  deleteConversation: (no: string) => http.delete(`/agent/conversations/${no}`) as Promise<any>,
  chat: (data: any) => http.post('/agent/chat', data) as Promise<any>,
}

export const billingApi = {
  plans: () => http.get('/billing/plans') as Promise<any>,
  channels: () => http.get('/billing/channels') as Promise<any[]>,
  createMembershipOrder: (planId: number, billingCycle: 'monthly' | 'yearly', channel?: string) =>
    http.post('/billing/membership-orders', { plan_id: planId, billing_cycle: billingCycle, channel }) as Promise<any>,
  createRechargeOrder: (packageCode: string, channel?: string) =>
    http.post('/billing/recharge-orders', { package_code: packageCode, channel }) as Promise<any>,
  orders: () => http.get('/billing/orders') as Promise<any>,
  invoices: () => http.get('/billing/invoices') as Promise<any[]>,
  createInvoice: (data: any) => http.post('/billing/invoices', data) as Promise<any>,
  confirmSandbox: (orderNo: string) => http.post('/billing/sandbox-confirm', { order_no: orderNo }) as Promise<any>,
}

export const adminApi = {
  statistics: () => http.get('/admin/statistics') as Promise<any>,
  tenants: (params?: any) => http.get('/admin/tenants', { params }) as Promise<any>,
  createTenant: (data: any) => http.post('/admin/tenants', data) as Promise<any>,
  tenantDetail: (id: number) => http.get(`/admin/tenants/${id}`) as Promise<any>,
  updateTenant: (id: number, data: any) => http.put(`/admin/tenants/${id}`, data) as Promise<any>,
  leads: (status?: string) => http.get('/admin/leads', { params: status ? { status } : {} }) as Promise<any[]>,
  updateLead: (id: number, data: { status: string; follow_up_note?: string }) => http.put(`/admin/leads/${id}`, data) as Promise<any>,
  users: (params?: any) => http.get('/admin/users', { params }) as Promise<any>,
  createUser: (data: any) => http.post('/admin/users', data) as Promise<any>,
  userDetail: (id: number) => http.get(`/admin/users/${id}`) as Promise<any>,
  updateUser: (id: number, data: any) => http.put(`/admin/users/${id}`, data) as Promise<any>,
  deleteUser: (id: number) => http.delete(`/admin/users/${id}`) as Promise<any>,
  roles: () => http.get('/admin/roles') as Promise<any>,
  createRole: (data: any) => http.post('/admin/roles', data) as Promise<any>,
  updateRole: (id: number, data: any) => http.put(`/admin/roles/${id}`, data) as Promise<any>,
  deleteRole: (id: number) => http.delete(`/admin/roles/${id}`) as Promise<any>,
  models: () => http.get('/admin/models') as Promise<any>,
  updateProvider: (id: number, data: any) => http.put(`/admin/providers/${id}`, data) as Promise<any>,
  saveModel: (data: any) => http.post('/admin/models', data) as Promise<any>,
  tasks: (params?: any) => http.get('/admin/tasks', { params }) as Promise<any>,
  retryTask: (taskNo: string) => http.post(`/admin/tasks/${taskNo}/retry`) as Promise<any>,
  cancelTask: (taskNo: string) => http.post(`/admin/tasks/${taskNo}/cancel`) as Promise<any>,
  dispatchOutbox: () => http.post('/admin/outbox/dispatch') as Promise<any>,
  credits: () => http.get('/admin/credits') as Promise<any>,
  adjustCredits: (data: { tenant_id: number; delta: number; remark: string }) => http.post('/admin/credits/adjust', data) as Promise<any>,
  updateCreditRule: (id: number, data: any) => http.put(`/admin/credits/rules/${id}`, data) as Promise<any>,
  plans: () => http.get('/admin/plans') as Promise<any[]>,
  savePlan: (data: any) => http.post('/admin/plans', data) as Promise<any>,
  rechargePackages: () => http.get('/admin/recharge-packages') as Promise<any[]>,
  saveRechargePackage: (data: any) => http.post('/admin/recharge-packages', data) as Promise<any>,
  orders: () => http.get('/admin/orders') as Promise<any>,
  syncOrder: (orderNo: string) => http.post(`/admin/orders/${orderNo}/sync`) as Promise<any>,
  reconcilePendingOrders: () => http.post('/admin/orders/reconcile-pending') as Promise<any>,
  refundOrder: (orderNo: string, reason: string) => http.post(`/admin/orders/${orderNo}/refund`, { reason }) as Promise<any>,
  financeReconcile: () => http.get('/admin/finance/reconcile') as Promise<any>,
  marginAudit: (minMargin = 0.35) => http.get('/admin/finance/margin-audit', { params: { min_margin: minMargin } }) as Promise<any>,
  storageGc: (dryRun = true, retentionDays = 30) => http.post('/admin/storage/gc', { dry_run: dryRun, retention_days: retentionDays }) as Promise<any>,
  leadsSummary: () => http.get('/admin/leads/summary') as Promise<any>,
  processMembershipExpirations: () => http.post('/admin/membership/process-expirations') as Promise<any>,
  invoices: (status?: string) => http.get('/admin/invoices', { params: status ? { status } : {} }) as Promise<any[]>,
  reviewInvoice: (id: number, data: { status: 'issued' | 'rejected'; invoice_code?: string; reject_reason?: string }) =>
    http.put(`/admin/invoices/${id}`, data) as Promise<any>,
  assets: (params?: any) => http.get('/admin/assets', { params }) as Promise<any>,
  markViolation: (id: number, isViolation: number, reason: string) =>
    http.post(`/admin/assets/${id}/violation`, { is_violation: isViolation, violation_reason: reason }) as Promise<any>,
  settings: () => http.get('/admin/settings') as Promise<any>,
  saveSettings: (configs: any[], modelPrices?: any[], creditRules?: any[]) =>
    http.put('/admin/settings', {
      configs,
      ...(modelPrices ? { model_prices: modelPrices } : {}),
      ...(creditRules ? { credit_rules: creditRules } : {}),
    }) as Promise<any>,
  uploadLogo: (file: File) => {
    const fd = new FormData()
    fd.append('file', file)
    return http.post('/admin/settings/logo', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) as Promise<any>
  },
  alerts: () => http.get('/admin/alerts') as Promise<any>,
  testAlert: () => http.post('/admin/alerts/test') as Promise<any>,
  paymentChannels: () => http.get('/admin/payment-channels') as Promise<any[]>,
  updatePaymentChannel: (id: number, data: any) => http.put(`/admin/payment-channels/${id}`, data) as Promise<any>,
  templates: (params?: { category?: string; keyword?: string }) => http.get('/admin/templates', { params }) as Promise<any[]>,
  saveTemplate: (data: any) => http.post('/admin/templates', data) as Promise<any>,
  deleteTemplate: (id: number) => http.delete(`/admin/templates/${id}`) as Promise<any>,
  uploadTemplateCover: (file: File) => {
    const fd = new FormData()
    fd.append('file', file)
    return http.post('/admin/templates/cover', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) as Promise<any>
  },
}

<template>
  <div class="space-y-5">
    <div class="flex items-center justify-between">
      <div>
        <h2 class="text-lg font-bold text-[#20232B]">{{ sectionTitle }}</h2>
        <p class="text-xs text-[#9096A5] mt-0.5">SaaS 平台运营中心 · 独立管理模块</p>
      </div>
    </div>

    <!-- 1. 控制台看板 (ECharts) -->
    <div v-if="tab === 'dashboard'" class="space-y-5">
      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div v-for="kpi in kpis" :key="kpi.label" class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">{{ kpi.label }}</div>
          <div class="text-2xl font-bold mt-1" :class="kpi.accent || 'text-[#20232B]'">{{ kpi.value }}</div>
          <div class="text-[11px] text-[#9096A5] mt-1">{{ kpi.sub }}</div>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <div class="tide-card p-5">
          <h3 class="text-sm font-semibold mb-3">近 7 日生成任务与积分消费趋势</h3>
          <div ref="trendChartRef" class="h-64 w-full" />
        </div>
        <div class="tide-card p-5">
          <h3 class="text-sm font-semibold mb-3">各模型调用量与成本统计</h3>
          <el-table :data="stats.model_costs || []" size="small" border>
            <el-table-column prop="model_code" label="模型编码" />
            <el-table-column prop="calls" label="调用次" width="80" />
            <el-table-column prop="successes" label="成功次" width="80" />
            <el-table-column prop="total_cost" label="成本(¥)" width="95" />
            <el-table-column prop="avg_latency" label="平均耗时(ms)" width="110" />
          </el-table>
        </div>
      </div>
    </div>

    <!-- 2. 商家管理 -->
    <div v-else-if="tab === 'tenants'" class="tide-card p-5 space-y-4">
      <div class="flex justify-between items-center">
        <h3 class="text-base font-semibold">多租户商家管理</h3>
        <el-button size="small" @click="loadTab('tenants')">刷新</el-button>
      </div>
      <el-table :data="tenants" size="small" stripe>
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="tenant_code" label="租户编码" width="140" />
        <el-table-column prop="name" label="商家名称" min-width="180" />
        <el-table-column prop="plan_name" label="套餐" width="110" />
        <el-table-column prop="available_credits" label="可用积分" width="100" />
        <el-table-column prop="max_concurrency" label="并发数" width="80" />
        <el-table-column label="审核状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="row.audit_status === 'approved' ? 'success' : 'warning'">{{ row.audit_status }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="180">
          <template #default="{ row }">
            <el-button
              text
              size="small"
              :type="row.status === 1 ? 'danger' : 'success'"
              @click="toggleTenantStatus(row)"
            >
              {{ row.status === 1 ? '禁用商家' : '解禁商家' }}
            </el-button>
            <el-button text size="small" type="primary" @click="openAdjustCredit(row.id, row.name)">调积分</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 3. 用户管理 -->
    <div v-else-if="tab === 'users'" class="tide-card p-5 space-y-4">
      <h3 class="text-base font-semibold">平台用户与 RBAC 角色管理</h3>
      <el-table :data="users" size="small" stripe>
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="username" label="用户名" width="130" />
        <el-table-column prop="email" label="邮箱" width="190" />
        <el-table-column prop="tenant_name" label="所属商家" />
        <el-table-column prop="last_login_at" label="最近登录" width="160" />
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="120">
          <template #default="{ row }">
            <el-button v-if="!row.is_super_admin" text size="small" type="warning" @click="toggleUserStatus(row)">
              {{ row.status === 1 ? '禁用' : '启用' }}
            </el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 4. 模型与密钥中心 -->
    <div v-else-if="tab === 'models'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">AI 服务商配置（API Key 采用 AES-256-GCM 加密存库，前端脱敏展示）</h3>
        <el-table :data="modelsData.providers || []" size="small" border>
          <el-table-column prop="name" label="服务商名称" width="240" />
          <el-table-column prop="api_base_url" label="API 端点" min-width="230" show-overflow-tooltip />
          <el-table-column prop="api_key_masked" label="密钥状态(脱敏)" width="150" />
          <el-table-column prop="last_test_status" label="最近检测" width="100" />
          <el-table-column label="操作" width="120">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain @click="openProviderEdit(row)">配置密钥</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">平台模型路由、定价与实时连通测试</h3>
        <el-table :data="modelsData.models || []" size="small" stripe>
          <el-table-column prop="display_name" label="模型名称" width="220" />
          <el-table-column prop="model_code" label="模型编码" width="190" />
          <el-table-column prop="model_type" label="类型" width="110" />
          <el-table-column prop="max_concurrency" label="并发限额" width="90" />
          <el-table-column label="积分单价">
            <template #default="{ row }">
              <span v-for="p in row.prices || []" :key="p.id" class="mr-2 text-xs">
                {{ p.resolution }}:<strong>{{ p.credits_per_unit }}</strong>
              </span>
            </template>
          </el-table-column>
          <el-table-column label="测试连接" width="120">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain :loading="testingModelId === row.id" @click="testModel(row.id)">
                测试连接
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">最近模型调用日志</h3>
        <el-table :data="modelsData.call_logs || []" size="small" max-height="260">
          <el-table-column prop="model_code" label="模型" width="180" />
          <el-table-column prop="call_type" label="类型" width="100" />
          <el-table-column prop="latency_ms" label="耗时(ms)" width="90" />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag size="small" :type="row.is_success ? 'success' : 'danger'">{{ row.is_success ? '成功' : '失败' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="error_message" label="错误信息" show-overflow-tooltip />
          <el-table-column prop="created_at" label="时间" width="165" />
        </el-table>
      </div>
    </div>

    <!-- 5. 任务与队列监控 -->
    <div v-else-if="tab === 'tasks'" class="space-y-5">
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">Redis 优先级队列待处理</div>
          <div class="text-2xl font-bold text-[#405CFF] mt-1">{{ queueMonitor.pending_in_redis }}</div>
        </div>
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">死信队列任务数</div>
          <div class="text-2xl font-bold text-red-500 mt-1">{{ queueMonitor.dead_letter_size }}</div>
        </div>
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">在线 AI Worker 节点</div>
          <div class="text-2xl font-bold text-emerald-600 mt-1">{{ (queueMonitor.workers || []).length }}</div>
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">Worker 节点心跳监控</h3>
        <el-table :data="queueMonitor.workers || []" size="small" border>
          <el-table-column prop="worker_id" label="Worker ID" width="140" />
          <el-table-column prop="hostname" label="主机名" width="140" />
          <el-table-column prop="concurrency" label="并发数" width="80" />
          <el-table-column prop="active_jobs" label="运行中" width="80" />
          <el-table-column prop="processed_total" label="累计处理" width="95" />
          <el-table-column prop="failed_total" label="失败数" width="85" />
          <el-table-column prop="status" label="状态" width="90" />
          <el-table-column prop="last_heartbeat_at" label="最后心跳时间" />
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">全平台生成任务列表</h3>
        <el-table :data="platformTasks" size="small" stripe>
          <el-table-column prop="task_no" label="任务号" width="220" />
          <el-table-column prop="tenant_name" label="商家" width="160" />
          <el-table-column prop="task_type" label="类型" width="110" />
          <el-table-column prop="model_code" label="模型" width="170" />
          <el-table-column prop="status" label="状态" width="110" />
          <el-table-column prop="error_message" label="错误" show-overflow-tooltip />
          <el-table-column label="操作" width="140">
            <template #default="{ row }">
              <el-button v-if="['failed', 'partial_success'].includes(row.status)" text size="small" type="warning" @click="adminRetry(row.task_no)">
                重试
              </el-button>
              <el-button v-if="['queued', 'processing'].includes(row.status)" text size="small" type="danger" @click="adminCancel(row.task_no)">
                取消
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>
    </div>

    <!-- 6. 积分与规则管理 -->
    <div v-else-if="tab === 'credits'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">租户积分账户（人工调账将追加不可篡改流水）</h3>
        <el-table :data="creditsData.accounts || []" size="small" stripe>
          <el-table-column prop="tenant_id" label="租户ID" width="80" />
          <el-table-column prop="tenant_name" label="商家名称" />
          <el-table-column prop="available_credits" label="可用积分" width="110" />
          <el-table-column prop="frozen_credits" label="冻结积分" width="100" />
          <el-table-column prop="total_consumed" label="累计消费" width="110" />
          <el-table-column label="操作" width="120">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain @click="openAdjustCredit(row.tenant_id, row.tenant_name)">调账</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">最近全平台积分流水（只读不可篡改）</h3>
        <el-table :data="creditsData.transactions || []" size="small" max-height="300">
          <el-table-column prop="tx_no" label="流水号" width="210" />
          <el-table-column prop="tenant_name" label="商家" width="150" />
          <el-table-column prop="tx_type" label="类型" width="110" />
          <el-table-column prop="amount" label="变动" width="80" />
          <el-table-column prop="balance_after" label="余额" width="85" />
          <el-table-column prop="remark" label="备注" show-overflow-tooltip />
          <el-table-column prop="created_at" label="时间" width="160" />
        </el-table>
      </div>
    </div>

    <!-- 7. 套餐与支付订单 -->
    <div v-else-if="tab === 'orders'" class="tide-card p-5 space-y-3">
      <h3 class="text-base font-semibold">全平台支付交易与退款管理</h3>
      <el-table :data="ordersData.payments || []" size="small" stripe>
        <el-table-column prop="order_no" label="订单号" width="220" />
        <el-table-column prop="tenant_name" label="商家" width="160" />
        <el-table-column prop="order_type" label="类型" width="100" />
        <el-table-column prop="amount" label="金额(¥)" width="100" />
        <el-table-column prop="channel" label="渠道" width="90" />
        <el-table-column prop="status" label="状态" width="100" />
        <el-table-column prop="paid_at" label="支付时间" width="160" />
        <el-table-column label="操作" width="110">
          <template #default="{ row }">
            <el-button v-if="row.status === 'succeeded'" text type="danger" size="small" @click="refundOrder(row.order_no)">退款</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 8. 支付渠道配置 -->
    <div v-else-if="tab === 'payments'" class="tide-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <div>
          <h3 class="text-base font-semibold">支付渠道配置（多渠道动态开关与密钥加密存库）</h3>
          <p class="text-xs text-[#9096A5] mt-0.5">支持微信支付、支付宝、Stripe 与沙箱支付；启用生产渠道后商家收银台将自动切换</p>
        </div>
        <el-button size="small" @click="loadTab('payments')">刷新</el-button>
      </div>
      <el-table :data="paymentChannels" size="small" border>
        <el-table-column prop="code" label="渠道编码" width="110" />
        <el-table-column prop="name" label="渠道名称" width="190" />
        <el-table-column prop="driver" label="驱动" width="130" />
        <el-table-column prop="app_id" label="AppID / PubKey" min-width="150" show-overflow-tooltip />
        <el-table-column prop="secret_masked" label="商户密钥" width="140" />
        <el-table-column label="状态" width="150">
          <template #default="{ row }">
            <el-tag size="small" :type="row.is_enabled ? 'success' : 'info'">{{ row.is_enabled ? '已启用' : '未启用' }}</el-tag>
            <el-tag v-if="row.is_default" size="small" type="primary" class="ml-1">默认</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="110">
          <template #default="{ row }">
            <el-button size="small" type="primary" plain @click="openChannelEdit(row)">配置</el-button>
          </template>
        </el-table-column>
      </el-table>
    </div>

    <!-- 9. 系统配置 -->
    <div v-else-if="tab === 'settings'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <div class="flex items-center justify-between">
          <h3 class="text-base font-semibold">系统全局参数配置</h3>
          <el-button type="primary" size="small" @click="saveConfigs">保存配置</el-button>
        </div>
        <el-table :data="settingsData.configs || []" size="small" border>
          <el-table-column prop="config_group" label="分组" width="110" />
          <el-table-column prop="config_key" label="配置键" width="210" />
          <el-table-column prop="description" label="说明" width="240" />
          <el-table-column label="配置值">
            <template #default="{ row }"><el-input v-model="row.config_value" size="small" /></template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">最近操作审计日志</h3>
        <el-table :data="settingsData.operation_logs || []" size="small" max-height="260">
          <el-table-column prop="module" label="模块" width="110" />
          <el-table-column prop="action" label="动作" width="240" show-overflow-tooltip />
          <el-table-column prop="ip" label="IP" width="120" />
          <el-table-column prop="response_code" label="HTTP" width="75" />
          <el-table-column prop="duration_ms" label="耗时(ms)" width="90" />
          <el-table-column prop="created_at" label="时间" width="165" />
        </el-table>
      </div>
    </div>

    <!-- 服务商 API Key 编辑弹窗 -->
    <el-dialog v-model="providerDialog" title="配置 AI 服务商密钥（加密存库）" width="520px">
      <el-form :model="providerForm" label-position="top">
        <el-form-item label="服务商名称">
          <el-input v-model="providerForm.name" />
        </el-form-item>
        <el-form-item label="API Base URL">
          <el-input v-model="providerForm.api_base_url" placeholder="例如：https://ark.cn-beijing.volces.com/api/v3" />
        </el-form-item>
        <el-form-item label="新 API Key（留空则保留现有加密密钥）">
          <el-input v-model="providerForm.api_key" type="password" show-password placeholder="输入新的 API Key，保存后服务端 AES-256-GCM 加密" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="并发限制"><el-input-number v-model="providerForm.max_concurrency" :min="1" :max="100" /></el-form-item>
          <el-form-item label="超时(秒)"><el-input-number v-model="providerForm.timeout_seconds" :min="10" :max="600" /></el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="providerDialog = false">取消</el-button>
        <el-button type="primary" @click="saveProvider">安全保存</el-button>
      </template>
    </el-dialog>

    <!-- 积分调账弹窗 -->
    <el-dialog v-model="adjustDialog" :title="`积分人工调账 - ${adjustForm.tenant_name}`" width="440px">
      <el-form :model="adjustForm" label-position="top">
        <el-form-item label="变动积分（正数为赠送/补发，负数为扣减）">
          <el-input-number v-model="adjustForm.delta" :min="-100000" :max="1000000" class="!w-full" />
        </el-form-item>
        <el-form-item label="调账原因说明（写入不可篡改流水）">
          <el-input v-model="adjustForm.remark" placeholder="例如：企业客户活动赠送积分" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="adjustDialog = false">取消</el-button>
        <el-button type="primary" @click="submitAdjustCredit">确认调账</el-button>
      </template>
    </el-dialog>

    <!-- 支付渠道配置弹窗 -->
    <el-dialog v-model="channelDialog" :title="`配置支付渠道 - ${channelForm.name}`" width="540px">
      <el-form :model="channelForm" label-position="top">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="渠道显示名称">
            <el-input v-model="channelForm.name" />
          </el-form-item>
          <el-form-item label="异步回调地址 (Notify URL)">
            <el-input v-model="channelForm.notify_url" placeholder="/api/v1/payment/callback" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="AppID / Publishable Key">
            <el-input v-model="channelForm.app_id" placeholder="微信AppID / 支付宝AppID / Stripe pk_" />
          </el-form-item>
          <el-form-item label="商户号 (Mch ID / Account ID)">
            <el-input v-model="channelForm.mch_id" placeholder="微信商户号 / 支付宝PID 等" />
          </el-form-item>
        </div>
        <el-form-item label="新商户密钥 / Webhook 验签密钥（留空保留已有加密密钥）">
          <el-input v-model="channelForm.secret" type="password" show-password placeholder="保存后服务端 AES-256-GCM 加密存库" />
        </el-form-item>
        <el-form-item label="渠道公钥（可选，用于 RSA2 / 平台证书验签）">
          <el-input v-model="channelForm.public_key" type="textarea" :rows="2" placeholder="可选填写支付宝公钥等" />
        </el-form-item>
        <div class="flex items-center gap-6">
          <el-form-item label="启用该渠道" class="!mb-0">
            <el-switch v-model="channelForm.is_enabled" :active-value="1" :inactive-value="0" />
          </el-form-item>
          <el-form-item label="设为默认支付渠道" class="!mb-0">
            <el-switch v-model="channelForm.is_default" :active-value="1" :inactive-value="0" />
          </el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="channelDialog = false">取消</el-button>
        <el-button type="primary" @click="saveChannel">加密保存渠道配置</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import * as echarts from 'echarts'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi, modelApi } from '@/api'

const route = useRoute()
const tab = computed(() => String(route.meta.adminTab || 'dashboard'))
const sectionTitleMap: Record<string, string> = {
  dashboard: '控制台看板',
  tenants: '商家管理',
  users: '用户管理',
  models: '模型与密钥中心',
  tasks: '任务与队列监控',
  credits: '积分与规则',
  orders: '套餐与订单',
  payments: '支付渠道配置',
  settings: '系统配置',
}
const sectionTitle = computed(() => sectionTitleMap[tab.value] || 'SaaS 平台运营中心')
const trendChartRef = ref<HTMLElement>()
const stats = ref<any>({ summary: {}, daily_trend: [], model_costs: [] })
const tenants = ref<any[]>([])
const users = ref<any[]>([])
const modelsData = ref<any>({ providers: [], models: [], call_logs: [] })
const platformTasks = ref<any[]>([])
const queueMonitor = ref<any>({ pending_in_redis: 0, dead_letter_size: 0, workers: [] })
const creditsData = ref<any>({ accounts: [], transactions: [] })
const ordersData = ref<any>({ payments: [] })
const settingsData = ref<any>({ configs: [], operation_logs: [] })
const paymentChannels = ref<any[]>([])
const testingModelId = ref<number | null>(null)
const channelDialog = ref(false)
const channelForm = reactive<any>({
  id: 0,
  name: '',
  app_id: '',
  mch_id: '',
  secret: '',
  public_key: '',
  notify_url: '/api/v1/payment/callback',
  is_enabled: 0,
  is_default: 0,
})

const providerDialog = ref(false)
const providerForm = reactive({ id: 0, name: '', api_base_url: '', api_key: '', max_concurrency: 10, timeout_seconds: 120 })

const adjustDialog = ref(false)
const adjustForm = reactive({ tenant_id: 0, tenant_name: '', delta: 500, remark: '平台运营赠送积分' })

const kpis = computed(() => {
  const s = stats.value.summary || {}
  return [
    { label: '注册商家数 / 7日活跃用户', value: `${s.total_tenants || 0} / ${s.active_users_7d || 0}`, sub: `总用户 ${s.total_users || 0}` },
    { label: '今日生成图片 / 视频', value: `${s.today_images || 0} / ${s.today_videos || 0}`, sub: `今日任务 ${s.today_tasks || 0} · 成功率 ${s.success_rate || 100}%`, accent: 'text-[#405CFF]' },
    { label: '充值收入 / 平台毛利', value: `¥${s.recharge_revenue || 0}`, sub: `AI 成本 ¥${s.ai_total_cost || 0} · 毛利 ¥${s.gross_profit || 0}`, accent: 'text-emerald-600' },
    { label: '累计消费积分 / 模型调用', value: `${s.credits_consumed || 0}`, sub: `模型调用 ${s.ai_call_count || 0} 次` },
  ]
})

async function renderChart() {
  await nextTick()
  if (!trendChartRef.value) return
  const chart = echarts.init(trendChartRef.value)
  const list = stats.value.daily_trend || []
  chart.setOption({
    tooltip: { trigger: 'axis' },
    legend: { data: ['生成任务数', '生成图片数', '消耗积分'] },
    grid: { left: 40, right: 20, top: 36, bottom: 26 },
    xAxis: { type: 'category', data: list.map((x: any) => x.stat_date) },
    yAxis: { type: 'value' },
    series: [
      { name: '生成任务数', type: 'bar', data: list.map((x: any) => x.tasks_total), itemStyle: { color: '#405CFF' } },
      { name: '生成图片数', type: 'line', smooth: true, data: list.map((x: any) => x.images_generated), itemStyle: { color: '#10B981' } },
      { name: '消耗积分', type: 'line', smooth: true, data: list.map((x: any) => x.credits_consumed), itemStyle: { color: '#F59E0B' } },
    ],
  })
}

async function loadTab(name: string | number) {
  const t = String(name)
  if (t === 'dashboard') {
    stats.value = await adminApi.statistics()
    renderChart()
  } else if (t === 'tenants') {
    const res = await adminApi.tenants()
    tenants.value = res.items || []
  } else if (t === 'users') {
    const res = await adminApi.users()
    users.value = res.items || []
  } else if (t === 'models') {
    modelsData.value = await adminApi.models()
  } else if (t === 'tasks') {
    const res = await adminApi.tasks()
    platformTasks.value = res.items || []
    queueMonitor.value = res.queue_monitor || queueMonitor.value
  } else if (t === 'credits') {
    creditsData.value = await adminApi.credits()
  } else if (t === 'orders') {
    ordersData.value = await adminApi.orders()
  } else if (t === 'payments') {
    paymentChannels.value = await adminApi.paymentChannels()
  } else if (t === 'settings') {
    settingsData.value = await adminApi.settings()
  }
}

async function toggleTenantStatus(row: any) {
  const next = row.status === 1 ? 0 : 1
  await ElMessageBox.confirm(`确认${next === 1 ? '解禁' : '禁用'}商家 ${row.name}？`, '二次确认', { type: 'warning' })
  await adminApi.updateTenant(row.id, { status: next })
  ElMessage.success('状态已更新')
  loadTab('tenants')
}

async function toggleUserStatus(row: any) {
  await adminApi.updateUser(row.id, { status: row.status === 1 ? 0 : 1 })
  ElMessage.success('用户状态已更新')
  loadTab('users')
}

function openProviderEdit(row: any) {
  providerForm.id = row.id
  providerForm.name = row.name
  providerForm.api_base_url = row.api_base_url || ''
  providerForm.api_key = ''
  providerForm.max_concurrency = row.max_concurrency || 10
  providerForm.timeout_seconds = row.timeout_seconds || 120
  providerDialog.value = true
}

async function saveProvider() {
  await adminApi.updateProvider(providerForm.id, { ...providerForm })
  ElMessage.success('服务商配置已保存')
  providerDialog.value = false
  loadTab('models')
}

async function testModel(modelId: number) {
  testingModelId.value = modelId
  try {
    const res = await modelApi.test(modelId)
    if (res.ok) ElMessage.success(`${res.message} (${res.latency_ms}ms)`)
    else ElMessage.warning(`${res.error_code || 'FAIL'}: ${res.message}`)
    loadTab('models')
  } finally {
    testingModelId.value = null
  }
}

async function adminRetry(taskNo: string) {
  await adminApi.retryTask(taskNo)
  ElMessage.success('已重新入队')
  loadTab('tasks')
}

async function adminCancel(taskNo: string) {
  await adminApi.cancelTask(taskNo)
  ElMessage.success('已取消')
  loadTab('tasks')
}

function openAdjustCredit(tenantId: number, tenantName: string) {
  adjustForm.tenant_id = tenantId
  adjustForm.tenant_name = tenantName
  adjustForm.delta = 500
  adjustForm.remark = '平台运营积分调整'
  adjustDialog.value = true
}

async function submitAdjustCredit() {
  await adminApi.adjustCredits({ tenant_id: adjustForm.tenant_id, delta: adjustForm.delta, remark: adjustForm.remark })
  ElMessage.success('积分调整已生效')
  adjustDialog.value = false
  loadTab(tab.value)
}

async function refundOrder(orderNo: string) {
  const { value } = await ElMessageBox.prompt('请输入退款原因', '订单退款审核')
  await adminApi.refundOrder(orderNo, value || '管理员审核退款')
  ElMessage.success('退款已完成')
  loadTab('orders')
}

async function saveConfigs() {
  await adminApi.saveSettings(settingsData.value.configs || [])
  ElMessage.success('系统配置已保存')
}

function openChannelEdit(row: any) {
  channelForm.id = row.id
  channelForm.name = row.name
  channelForm.app_id = row.app_id || ''
  channelForm.mch_id = row.mch_id || ''
  channelForm.secret = ''
  channelForm.public_key = row.public_key || ''
  channelForm.notify_url = row.notify_url || '/api/v1/payment/callback'
  channelForm.is_enabled = row.is_enabled ? 1 : 0
  channelForm.is_default = row.is_default ? 1 : 0
  channelDialog.value = true
}

async function saveChannel() {
  await adminApi.updatePaymentChannel(channelForm.id, { ...channelForm })
  ElMessage.success('支付渠道配置已安全保存')
  channelDialog.value = false
  loadTab('payments')
}

watch(tab, (nextTab) => {
  loadTab(nextTab)
})

onMounted(() => loadTab(tab.value))
</script>

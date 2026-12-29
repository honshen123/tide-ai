<template>
  <div class="space-y-6">
    <!-- 积分账户总览 -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
      <div class="tide-card p-5 border-[#DCE3FF] bg-gradient-to-br from-white to-[#F5F7FF]">
        <div class="text-xs text-[#666E80] font-medium">可用积分余额</div>
        <div class="text-3xl font-bold text-[#405CFF] mt-1 tide-num">{{ account.available_credits }}</div>
        <div class="text-[11.5px] text-[#5B6275] mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 tide-num">
          <span v-if="imgUnitCredits">约 <strong class="text-[#20232B]">{{ Math.floor((account.available_credits || 0) / imgUnitCredits) }}</strong> 张 1K 图</span>
          <span v-else class="text-[#9096A5]">{{ imageEstimateHint }}</span>
          <span class="text-[#CFD5E3]">|</span>
          <span v-if="vidUnitCredits">约 <strong class="text-[#20232B]">{{ Math.floor((account.available_credits || 0) / vidUnitCredits) }}</strong> 条 720p 视频</span>
          <span v-else class="text-[#9096A5]">{{ videoEstimateHint }}</span>
        </div>
        <div class="text-[11px] text-[#9096A5] mt-1 tide-num">当前冻结：{{ account.frozen_credits }} 积分</div>
      </div>
      <div class="tide-card p-5">
        <div class="text-xs text-[#9096A5]">累计充值积分</div>
        <div class="text-2xl font-bold text-[#20232B] mt-1">{{ account.total_recharged }}</div>
      </div>
      <div class="tide-card p-5">
        <div class="text-xs text-[#9096A5]">累计消费积分</div>
        <div class="text-2xl font-bold text-[#20232B] mt-1">{{ account.total_consumed }}</div>
      </div>
      <div class="tide-card p-5">
        <div class="text-xs text-[#9096A5]">当前商家套餐</div>
        <div class="text-xl font-bold text-[#20232B] mt-1">{{ authStore.plan?.name || '免费体验版' }}</div>
        <div class="text-xs text-[#9096A5] mt-1">到期：{{ authStore.tenant?.plan_expire_at || '长期有效' }}</div>
      </div>
    </div>

    <!-- 商家套餐升级 -->
    <div class="tide-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <div>
          <h3 class="text-base font-semibold">商家 SaaS 订阅套餐</h3>
          <p class="text-xs text-[#9096A5]">支持手动新购、续费与升级；积分消费按任务实时估价</p>
        </div>
        <div class="flex items-center gap-3 flex-wrap">
          <el-select v-model="selectedChannel" size="small" style="width: 190px" placeholder="选择支付渠道">
            <el-option v-for="ch in channels" :key="ch.code" :label="ch.is_default ? `${ch.name} (默认)` : ch.name" :value="ch.code" />
          </el-select>
          <el-radio-group v-model="cycle" size="small">
            <el-radio-button value="monthly">按月订阅</el-radio-button>
            <el-radio-button value="yearly">按年订阅（省2个月）</el-radio-button>
          </el-radio-group>
        </div>
      </div>

      <el-alert v-if="!channels.length" type="warning" :closable="false" title="暂无可用支付渠道，暂不能购买。" />
      <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <div
          v-for="plan in plans"
          :key="plan.id"
          class="rounded-2xl border p-5 flex flex-col justify-between transition"
          :class="plan.code === 'pro' ? 'border-[#405CFF] bg-[#F8FAFF]' : 'border-[#E8EAF0] bg-white'"
        >
          <div class="space-y-3">
            <div class="flex items-center justify-between">
              <span class="font-bold text-base">{{ plan.name }}</span>
              <el-tag v-if="plan.code === 'pro'" size="small" type="primary">推荐</el-tag>
            </div>
            <div class="text-2xl font-bold text-[#20232B] tide-num">
              ¥{{ cycle === 'yearly' ? plan.price_yearly : plan.price_monthly }}
              <span class="text-xs font-normal text-[#9096A5]">/{{ cycle === 'yearly' ? '年' : '月' }}</span>
              <span
                v-if="cycle === 'yearly' && Number(plan.price_monthly) > 0 && Number(plan.price_monthly) * 12 > Number(plan.price_yearly)"
                class="ml-1.5 inline-block rounded-full bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[10.5px] font-semibold text-emerald-700 align-middle"
              >
                立省 ¥{{ Math.round(Number(plan.price_monthly) * 12 - Number(plan.price_yearly)) }}
              </span>
            </div>
            <p class="text-xs text-[#666E80]">{{ plan.description }}</p>
            <ul class="text-xs text-[#4B5263] space-y-1.5 pt-2 border-t border-[#E8EAF0]">
              <li>• 套餐每月折算 {{ plan.monthly_credits }} 积分</li>
              <li>• 最大并发 {{ plan.max_concurrency }} / 成员 {{ plan.max_team_members }} 人</li>
              <li>• 存储空间 {{ plan.storage_quota_gb }} GB</li>
              <li v-for="(f, i) in uniquePlanFeatures(plan)" :key="i">• {{ f }}</li>
            </ul>
          </div>
          <el-button
            class="w-full mt-5 !rounded-xl"
            :type="plan.code === authStore.plan?.code ? 'success' : plan.code === 'pro' ? 'primary' : 'default'"
            :plain="plan.code === authStore.plan?.code"
            :disabled="Number(plan.price_monthly) === 0 || !selectedChannel"
            @click="buyPlan(plan)"
          >
            {{ Number(plan.price_monthly) === 0 ? '默认免费版' : plan.code === authStore.plan?.code ? '当前套餐 / 续费' : '立即订阅 / 升级' }}
          </el-button>
        </div>
      </div>
    </div>

    <!-- 积分充值包 -->
    <div class="tide-card p-5 space-y-4">
      <h3 class="text-base font-semibold">积分快捷充值</h3>
      <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <div v-for="pkg in rechargePackages" :key="pkg.code" class="rounded-xl border border-[#E8EAF0] p-4 flex flex-col justify-between bg-white">
          <div>
            <div class="font-semibold text-sm">{{ pkg.name }}</div>
            <div class="text-2xl font-bold text-[#405CFF] mt-2">{{ pkg.credits + pkg.bonus }} <span class="text-xs font-normal">积分</span></div>
            <div class="text-xs text-emerald-600 mt-0.5">含赠送 +{{ pkg.bonus }} 积分</div>
          </div>
          <div class="flex items-center justify-between mt-4 pt-3 border-t border-[#F0F2F7]">
            <span class="font-bold text-base">¥{{ pkg.amount }}</span>
            <el-button size="small" type="primary" plain :disabled="!selectedChannel" @click="buyRecharge(pkg.code)">立即充值</el-button>
          </div>
        </div>
      </div>
    </div>

    <!-- 积分明细与订单记录 -->
    <div class="tide-card p-5">
      <div class="flex items-center justify-between flex-wrap gap-2 mb-1">
        <div class="text-sm font-semibold text-[#1A1D24]">账单与积分明细</div>
        <el-button v-if="activeTab === 'tx'" size="small" plain @click="exportCreditsCsv">导出明细 CSV</el-button>
      </div>
      <el-tabs v-model="activeTab">
        <el-tab-pane label="积分明细" name="tx">
          <el-table :data="transactions" size="small" stripe>
            <el-table-column prop="tx_no" label="流水号" width="210" />
            <el-table-column label="类型" width="120">
              <template #default="{ row }">
                <el-tag size="small" :type="txTypeTag(row.tx_type)" effect="plain">{{ txTypeLabel(row.tx_type) }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="变动积分" width="100">
              <template #default="{ row }">
                <span :class="row.amount >= 0 ? 'text-emerald-600 font-semibold' : 'text-red-500 font-semibold'">
                  {{ row.amount >= 0 ? `+${row.amount}` : row.amount }}
                </span>
              </template>
            </el-table-column>
            <el-table-column prop="balance_after" label="变动后可用" width="110" />
            <el-table-column prop="frozen_after" label="变动后冻结" width="110" />
            <el-table-column prop="remark" label="说明" />
            <el-table-column prop="created_at" label="时间" width="170" />
          </el-table>
          <div class="flex justify-end pt-3">
            <el-pagination
              v-model:current-page="txPage"
              v-model:page-size="txPageSize"
              :page-sizes="[10, 20, 50]"
              :total="txTotal"
              layout="total, sizes, prev, pager, next"
              small
              @current-change="loadTransactions"
              @size-change="() => { txPage = 1; loadTransactions() }"
            />
          </div>
        </el-tab-pane>
        <el-tab-pane label="充值与套餐订单" name="orders">
          <el-table :data="ordersPager.paged.value" size="small" stripe>
            <el-table-column prop="order_no" label="订单号" width="220" />
            <el-table-column label="商品内容">
              <template #default="{ row }">{{ formatOrderTitle(row.title) }}</template>
            </el-table-column>
            <el-table-column prop="amount" label="金额(¥)" width="100" />
            <el-table-column label="状态" width="105">
              <template #default="{ row }">
                <el-tag size="small" :type="orderStatusTag(row.status)">{{ orderStatusLabel(row.status) }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="创建时间" width="170" />
            <el-table-column label="发票操作" width="130" fixed="right">
              <template #default="{ row }">
                <el-tag v-if="orderInvoiceStatus(row.order_no) === 'issued'" size="small" type="success">已开票</el-tag>
                <el-tag v-else-if="orderInvoiceStatus(row.order_no) === 'pending'" size="small" type="warning">开票审核中</el-tag>
                <el-button
                  v-else-if="row.status === 'paid' && Number(row.amount) > 0"
                  link
                  type="primary"
                  size="small"
                  @click="openInvoiceDialog(row)"
                >
                  申请开票
                </el-button>
                <span v-else class="text-xs text-[#9096A5]">-</span>
              </template>
            </el-table-column>
          </el-table>
          <div class="flex justify-end pt-3">
            <el-pagination
              v-model:current-page="ordersPager.page.value"
              v-model:page-size="ordersPager.pageSize.value"
              :page-sizes="[10, 20, 50]"
              :total="ordersPager.total.value"
              layout="total, sizes, prev, pager, next"
              small
            />
          </div>
        </el-tab-pane>
        <el-tab-pane label="电子发票记录" name="invoices">
          <el-table :data="invoicesPager.paged.value" size="small" stripe empty-text="暂无开票申请，可在「充值与套餐订单」中对已支付订单申请开票">
            <el-table-column prop="invoice_no" label="申请编号" width="200" />
            <el-table-column prop="order_no" label="关联订单" width="210" />
            <el-table-column prop="amount" label="开票金额(¥)" width="110" />
            <el-table-column label="发票类型" width="100">
              <template #default="{ row }">{{ row.invoice_type === 'special' ? '增值税专票' : '电子普票' }}</template>
            </el-table-column>
            <el-table-column prop="title" label="发票抬头" min-width="160" />
            <el-table-column prop="receiver_email" label="收票邮箱" width="170" />
            <el-table-column label="状态" width="100">
              <template #default="{ row }">
                <el-tag :type="row.status === 'issued' ? 'success' : row.status === 'rejected' ? 'danger' : 'warning'" size="small">
                  {{ row.status === 'issued' ? '已开票' : row.status === 'rejected' ? '已驳回' : '审核中' }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="发票号 / 备注" min-width="180">
              <template #default="{ row }">
                <span v-if="row.status === 'issued'" class="text-emerald-700 font-mono text-xs">{{ row.invoice_code }}</span>
                <span v-else-if="row.status === 'rejected'" class="text-red-500 text-xs">{{ row.reject_reason }}</span>
                <span v-else class="text-xs text-[#9096A5]">财务审核中（1-3 个工作日）</span>
              </template>
            </el-table-column>
            <el-table-column prop="created_at" label="申请时间" width="165" />
          </el-table>
          <div class="flex justify-end pt-3">
            <el-pagination
              v-model:current-page="invoicesPager.page.value"
              v-model:page-size="invoicesPager.pageSize.value"
              :page-sizes="[10, 20, 50]"
              :total="invoicesPager.total.value"
              layout="total, sizes, prev, pager, next"
              small
            />
          </div>
        </el-tab-pane>
      </el-tabs>
    </div>

    <!-- 收银台确认弹窗（根据后台启用渠道自动切换沙箱/生产网关提示） -->
    <el-dialog v-model="payDialogVisible" :title="`订单收银台 - ${pendingOrder?.channel_name || '支付确认'}`" width="460px">
      <div v-if="pendingOrder" class="space-y-3 text-sm">
        <div class="p-4 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] space-y-2">
          <div class="flex justify-between"><span class="text-[#9096A5]">订单编号</span><span class="font-mono text-xs">{{ pendingOrder.order_no }}</span></div>
          <div class="flex justify-between"><span class="text-[#9096A5]">支付渠道</span><span class="font-medium">{{ pendingOrder.channel_name || pendingOrder.channel }}</span></div>
          <div class="flex justify-between"><span class="text-[#9096A5]">购买项目</span><span class="font-semibold">{{ pendingOrder.title }}</span></div>
          <div class="flex justify-between"><span class="text-[#9096A5]">应付金额</span><span class="text-lg font-bold text-[#405CFF]">¥{{ pendingOrder.amount }}</span></div>
        </div>
        <div v-if="pendingOrder.code_url" class="p-4 rounded-xl bg-white border border-[#E8EAF0] text-center space-y-2">
          <div class="text-xs font-medium text-[#1A1D24]">请使用微信扫描下方二维码完成支付</div>
          <img
            :src="`https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=${encodeURIComponent(pendingOrder.code_url)}`"
            alt="微信支付二维码"
            class="w-44 h-44 mx-auto rounded-lg border border-[#ECEEF4] p-1"
          />
          <div class="text-[11px] text-[#9096A5]">支付完成后点击下方「我已完成支付」刷新到账状态</div>
        </div>
        <el-alert v-if="pendingOrder.sandbox_note" type="info" show-icon :closable="false" :title="pendingOrder.sandbox_note" />
      </div>
      <template #footer>
        <el-button @click="payDialogVisible = false">关闭</el-button>
        <el-button v-if="pendingOrder?.checkout_url" type="primary" @click="openCheckout">前往安全收银台</el-button>
        <el-button v-if="pendingOrder?.code_url || pendingOrder?.checkout_url" plain :loading="refreshingPay" @click="refreshOrderPayment">
          我已完成支付
        </el-button>
        <el-button v-if="pendingOrder?.confirm_supported" type="primary" :loading="confirmingPay" @click="confirmSandboxPay">
          模拟支付成功（测试模式）
        </el-button>
      </template>
    </el-dialog>

    <!-- 电子发票开票申请弹窗 -->
    <el-dialog v-model="invoiceDialogVisible" title="申请电子发票" width="520px">
      <el-form :model="invoiceForm" label-position="top" size="default">
        <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] text-xs text-[#4B5263] mb-4 flex justify-between">
          <span>关联订单：<strong class="font-mono">{{ invoiceForm.order_no }}</strong></span>
          <span>开票金额：<strong class="text-[#405CFF]">¥{{ invoiceForm.amount }}</strong></span>
        </div>
        <el-form-item label="发票类型">
          <el-radio-group v-model="invoiceForm.invoice_type">
            <el-radio value="normal">增值税电子普通发票</el-radio>
            <el-radio value="special">增值税专用发票</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="发票抬头（企业全称或个人姓名）" required>
          <el-input v-model="invoiceForm.title" placeholder="例如：深圳市星海跨境电商有限公司" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="纳税人识别号" :required="invoiceForm.invoice_type === 'special'">
            <el-input v-model="invoiceForm.tax_id" placeholder="15-25 位统一社会信用代码" />
          </el-form-item>
          <el-form-item label="接收电子发票邮箱" required>
            <el-input v-model="invoiceForm.receiver_email" placeholder="finance@company.com" />
          </el-form-item>
        </div>
        <template v-if="invoiceForm.invoice_type === 'special'">
          <div class="grid grid-cols-2 gap-3">
            <el-form-item label="开户银行" required>
              <el-input v-model="invoiceForm.bank_name" placeholder="例如：招商银行深圳科技园支行" />
            </el-form-item>
            <el-form-item label="银行账号" required>
              <el-input v-model="invoiceForm.bank_account" placeholder="对公银行账号" />
            </el-form-item>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <el-form-item label="企业注册地址" required>
              <el-input v-model="invoiceForm.company_address" placeholder="营业执照注册地址" />
            </el-form-item>
            <el-form-item label="企业联系电话" required>
              <el-input v-model="invoiceForm.company_phone" placeholder="固话或手机号" />
            </el-form-item>
          </div>
        </template>
      </el-form>
      <template #footer>
        <el-button @click="invoiceDialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submittingInvoice" @click="submitInvoice">提交开票申请</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { billingApi, creditApi, modelApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useClientPager } from '@/composables/usePager'

const authStore = useAuthStore()

function formatOrderTitle(title: string): string {
  return String(title || '')
    .replace(/\s*\(monthly\)\s*/gi, '（月付）')
    .replace(/\s*\(yearly\)\s*/gi, '（年付）')
}

function uniquePlanFeatures(plan: any): string[] {
  const raw: string[] = Array.isArray(plan?.features) ? plan.features : []
  return raw.filter((f) => !/(积分|存储空间|素材空间|高速存储|资产库|团队成员|企业团队|协作)/.test(String(f)))
}
const cycle = ref<'monthly' | 'yearly'>('monthly')
const activeTab = ref('tx')
const channels = ref<any[]>([])
const selectedChannel = ref<string>('')
const account = ref<any>({ available_credits: 0, frozen_credits: 0, total_recharged: 0, total_consumed: 0 })
const imgUnitCredits = ref<number | null>(null)
const vidUnitCredits = ref<number | null>(null)
const imageEstimateHint = ref('生图单价加载中')
const videoEstimateHint = ref('视频单价加载中')
const plans = ref<any[]>([])
const rechargePackages = ref<any[]>([])
const transactions = ref<any[]>([])
const txPage = ref(1)
const txPageSize = ref(10)
const txTotal = ref(0)
const ordersData = ref<any>({ membership_orders: [], recharge_orders: [] })
const invoices = ref<any[]>([])
const payDialogVisible = ref(false)
const pendingOrder = ref<any>(null)
const confirmingPay = ref(false)
const invoiceDialogVisible = ref(false)
const submittingInvoice = ref(false)
const invoiceForm = reactive({
  order_no: '',
  amount: '0.00',
  invoice_type: 'normal' as 'normal' | 'special',
  title: '',
  tax_id: '',
  receiver_email: '',
  bank_name: '',
  bank_account: '',
  company_address: '',
  company_phone: '',
})

function orderInvoiceStatus(orderNo: string): string {
  const hit = invoices.value.find((i: any) => i.order_no === orderNo && i.status !== 'rejected')
  return hit ? hit.status : ''
}

function openInvoiceDialog(order: any) {
  invoiceForm.order_no = order.order_no
  invoiceForm.amount = String(order.amount)
  invoiceForm.invoice_type = 'normal'
  invoiceForm.title = authStore.tenant?.name || ''
  invoiceForm.tax_id = ''
  invoiceForm.receiver_email = authStore.user?.email || ''
  invoiceForm.bank_name = ''
  invoiceForm.bank_account = ''
  invoiceForm.company_address = ''
  invoiceForm.company_phone = ''
  invoiceDialogVisible.value = true
}

async function submitInvoice() {
  submittingInvoice.value = true
  try {
    await billingApi.createInvoice({ ...invoiceForm })
    ElMessage.success('开票申请已提交，财务审核后将发送至您的邮箱')
    invoiceDialogVisible.value = false
    activeTab.value = 'invoices'
    await loadAll()
  } finally {
    submittingInvoice.value = false
  }
}

const allOrders = computed(() => {
  const m = (ordersData.value.membership_orders || []).map((o: any) => ({ ...o, title: `套餐：${o.plan_name} (${o.billing_cycle})` }))
  const r = (ordersData.value.recharge_orders || []).map((o: any) => ({ ...o, title: `充值：${o.package_name} (${o.credits_amount + o.bonus_credits}积分)` }))
  return [...m, ...r].sort((a, b) => (a.created_at < b.created_at ? 1 : -1))
})

const ordersPager = useClientPager(() => allOrders.value, 10)
const invoicesPager = useClientPager(() => invoices.value, 10)

async function loadTransactions() {
  const txRes = await creditApi.transactions({ page: txPage.value, page_size: txPageSize.value })
  transactions.value = txRes.items || []
  txTotal.value = Number(txRes.total ?? transactions.value.length)
}

async function loadAll() {
  const [acc, planRes, chRes, txRes, ordRes, invRes] = await Promise.all([
    creditApi.account(),
    billingApi.plans(),
    billingApi.channels(),
    creditApi.transactions({ page: txPage.value, page_size: txPageSize.value }),
    billingApi.orders(),
    billingApi.invoices(),
  ])
  account.value = acc
  plans.value = planRes.plans || []
  rechargePackages.value = planRes.recharge_packages || []
  channels.value = chRes || []
  if (!selectedChannel.value && channels.value.length > 0) {
    const def = channels.value.find((c: any) => c.is_default) || channels.value[0]
    selectedChannel.value = def.code
  }
  transactions.value = txRes.items || []
  txTotal.value = Number(txRes.total ?? transactions.value.length)
  ordersData.value = ordRes || { membership_orders: [], recharge_orders: [] }
  invoices.value = invRes || []

  // 动态读取当前套餐可用模型单价（替代固定除数 16/68，并过滤掉当前套餐无权使用的模型）
  imgUnitCredits.value = null
  vidUnitCredits.value = null
  imageEstimateHint.value = '生图单价加载中'
  videoEstimateHint.value = '视频单价加载中'
  try {
    const modelList = await modelApi.available()
    const rawItems: any[] = Array.isArray(modelList) ? modelList : []
    const rawAllowed = authStore.plan?.allowed_models_json
    let allowedCodes: string[] = []
    if (Array.isArray(rawAllowed)) {
      allowedCodes = rawAllowed.map(String)
    } else if (typeof rawAllowed === 'string' && rawAllowed.trim()) {
      try {
        const parsed = JSON.parse(rawAllowed)
        if (Array.isArray(parsed)) allowedCodes = parsed.map(String)
      } catch {
        allowedCodes = []
      }
    }
    const items = (allowedCodes.includes('*')
      ? rawItems
      : rawItems.filter((m: any) => allowedCodes.includes(String(m.model_code)))
    ).filter((m: any) => m.is_configured !== false || Boolean(m.is_sandbox))

    const imgModel = items.find((m: any) => m.model_type === 'image_gen' && !m.is_sandbox) || items.find((m: any) => m.model_type === 'image_gen')
    const vidModel = items.find((m: any) => m.model_type === 'video_gen' && !m.is_sandbox)
    if (imgModel) {
      const ie = await creditApi.estimate({ model_id: imgModel.id, task_type: 'image_gen', resolution: '1K', quantity: 1 }).catch(() => null)
      if (ie?.total_credits > 0) {
        imgUnitCredits.value = Number(ie.total_credits)
      } else {
        imageEstimateHint.value = '暂不可估算'
      }
    } else {
      imageEstimateHint.value = '当前套餐暂未开放'
    }
    if (vidModel) {
      const ve = await creditApi.estimate({ model_id: vidModel.id, task_type: 'video_gen', resolution: '720p', quantity: 1, duration: 5 }).catch(() => null)
      if (ve?.total_credits > 0) {
        vidUnitCredits.value = Number(ve.total_credits)
      } else {
        videoEstimateHint.value = '暂不可估算'
      }
    } else {
      videoEstimateHint.value = '当前套餐暂未开放'
    }
  } catch {
    imgUnitCredits.value = null
    vidUnitCredits.value = null
    imageEstimateHint.value = '暂不可估算'
    videoEstimateHint.value = '暂不可估算'
  }
}

async function buyPlan(plan: any) {
  pendingOrder.value = await billingApi.createMembershipOrder(plan.id, cycle.value, selectedChannel.value || undefined)
  payDialogVisible.value = true
}

async function buyRecharge(code: string) {
  pendingOrder.value = await billingApi.createRechargeOrder(code, selectedChannel.value || undefined)
  payDialogVisible.value = true
}

const ALLOWED_CHECKOUT_HOSTS = [
  'checkout.stripe.com',
  'openapi.alipay.com',
  'openapi-sandbox.dl.alipaydev.com',
  'mapi.alipay.com',
]
const refreshingPay = ref(false)

function txTypeLabel(t: string): string {
  const map: Record<string, string> = {
    recharge: '积分充值',
    plan_grant: '套餐赠送',
    register_gift: '注册赠送',
    gift: '系统赠送',
    bonus: '活动赠送',
    checkin: '每日签到',
    freeze: '任务冻结',
    task_freeze: '任务冻结',
    consume: '任务消费',
    task_settle: '任务消费',
    task_consume: '任务消费',
    refund: '失败退款',
    release: '退还解冻',
    task_refund: '失败退款',
    admin_adjust: '平台调整',
  }
  return map[t] || t
}

function txTypeTag(t: string): 'primary' | 'success' | 'warning' | 'danger' | 'info' {
  if (['recharge', 'plan_grant', 'register_gift', 'gift', 'bonus', 'checkin'].includes(t)) return 'success'
  if (['refund', 'release', 'task_refund'].includes(t)) return 'warning'
  if (['consume', 'freeze', 'task_settle', 'task_consume', 'task_freeze'].includes(t)) return 'primary'
  return 'info'
}

function orderStatusLabel(s: string): string {
  const map: Record<string, string> = {
    paid: '已支付',
    pending: '待支付',
    refunded: '已退款',
    failed: '支付失败',
    cancelled: '已取消',
  }
  return map[s] || s
}

function orderStatusTag(s: string): 'primary' | 'success' | 'warning' | 'danger' | 'info' {
  if (s === 'paid') return 'success'
  if (s === 'pending') return 'warning'
  if (s === 'refunded') return 'info'
  if (s === 'failed') return 'danger'
  return 'info'
}

async function exportCreditsCsv() {
  const token = localStorage.getItem('tide_access_token') || ''
  const resp = await fetch('/api/v1/credits/export', {
    headers: { Authorization: `Bearer ${token}` },
  })
  if (!resp.ok) {
    ElMessage.error('导出积分明细失败')
    return
  }
  const blob = await resp.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `tide_credits_${Date.now()}.csv`
  a.click()
  URL.revokeObjectURL(url)
}

function openCheckout() {
  let url: URL
  try {
    url = new URL(pendingOrder.value.checkout_url)
  } catch {
    ElMessage.error('收银台地址无效')
    return
  }
  if (url.protocol !== 'https:' || !ALLOWED_CHECKOUT_HOSTS.includes(url.hostname)) {
    ElMessage.error('收银台地址不受信任，已拦截跳转')
    return
  }
  window.open(url.href, '_blank', 'noopener,noreferrer')
}

async function refreshOrderPayment() {
  refreshingPay.value = true
  try {
    await authStore.fetchProfile()
    await loadAll()
    const hit = allOrders.value.find((o: any) => o.order_no === pendingOrder.value?.order_no)
    if (hit && hit.status === 'paid') {
      ElMessage.success('支付已确认，积分与套餐已实时到账')
      payDialogVisible.value = false
    } else {
      ElMessage.info('暂未收到支付成功通知，若刚完成付款请稍候几秒再试')
    }
  } finally {
    refreshingPay.value = false
  }
}

async function confirmSandboxPay() {
  if (!pendingOrder.value) return
  confirmingPay.value = true
  try {
    await billingApi.confirmSandbox(pendingOrder.value.order_no)
    ElMessage.success('支付成功，积分与套餐已实时到账')
    payDialogVisible.value = false
    await authStore.fetchProfile()
    await loadAll()
  } finally {
    confirmingPay.value = false
  }
}

onMounted(loadAll)
</script>

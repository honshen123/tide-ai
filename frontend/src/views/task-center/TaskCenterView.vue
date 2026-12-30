<template>
  <div class="space-y-5">
    <div class="tide-card p-5 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
          <el-input v-model="filter.keyword" placeholder="搜索任务编号 / 标题" clearable style="width: 210px" @keyup.enter="loadTasks" />
          <el-select v-model="filter.task_type" placeholder="全部任务类型" clearable style="width: 145px" @change="loadTasks">
            <el-option label="AI 图片生成" value="image_gen" />
            <el-option label="商品套图" value="product_set" />
            <el-option label="详情长图" value="detail_page" />
            <el-option label="SKU 批量图" value="sku_batch" />
            <el-option label="爆款复刻" value="replicate" />
            <el-option label="AI 视频" value="video_gen" />
          </el-select>
          <el-select v-model="filter.status" placeholder="全部状态" clearable style="width: 130px" @change="loadTasks">
            <el-option label="排队中" value="queued" />
            <el-option label="处理中" value="processing" />
            <el-option label="成功" value="succeeded" />
            <el-option label="部分成功" value="partial_success" />
            <el-option label="失败" value="failed" />
            <el-option label="已取消" value="cancelled" />
          </el-select>
          <el-button @click="loadTasks">刷新</el-button>
          <el-tag size="small" :type="sseConnected ? 'success' : 'info'" effect="plain">
            <span class="inline-flex items-center gap-1.5">
              <span
                class="inline-block w-1.5 h-1.5 rounded-full"
                :class="sseConnected ? 'bg-emerald-500' : 'border border-slate-400'"
              />
              <span>{{ sseConnected ? '实时同步中' : '自动同步' }}</span>
            </span>
          </el-tag>
        </div>

        <div class="flex items-center gap-2">
          <el-button v-if="selectedNos.length > 0" size="small" type="warning" plain @click="batchRetry">批量重试 ({{ selectedNos.length }})</el-button>
          <el-button v-if="selectedNos.length > 0" size="small" type="danger" plain @click="batchDelete">批量删除</el-button>
          <el-button type="primary" @click="router.push('/ai-image')">+ 新建生成任务</el-button>
        </div>
      </div>

      <el-table v-loading="loading" :data="items" stripe @selection-change="(rows: any[]) => (selectedNos = rows.map((r) => r.task_no))">
        <el-table-column type="selection" width="42" />
        <el-table-column label="任务信息" min-width="240">
          <template #default="{ row }">
            <div class="font-semibold text-xs text-[#20232B] truncate">{{ row.title }}</div>
            <div class="text-[11px] text-[#9096A5] font-mono">{{ row.task_no }}</div>
          </template>
        </el-table-column>
        <el-table-column label="类型 / 模型" width="180">
          <template #default="{ row }">
            <el-tag size="small" effect="plain">{{ typeLabel(row.task_type) }}</el-tag>
            <div class="text-[11px] text-[#9096A5] mt-1 truncate">{{ modelLabel(row.model_code) }}</div>
          </template>
        </el-table-column>
        <el-table-column label="状态与进度" width="175">
          <template #default="{ row }">
            <div class="flex items-center gap-2 mb-1">
              <el-tag size="small" :type="statusTag(row.status)">{{ statusLabel(row.status) }}</el-tag>
              <span class="text-xs text-[#5B6275]">{{ row.completed_count }}/{{ row.total_count }}</span>
            </div>
            <el-progress :percentage="row.progress" :stroke-width="5" :show-text="false" />
          </template>
        </el-table-column>
        <el-table-column label="积分结算" width="140">
          <template #default="{ row }">
            <div class="text-xs">预估 {{ row.estimated_credits }} / 实扣 {{ row.actual_credits }}</div>
            <div v-if="row.refunded_credits > 0" class="text-[11px] text-emerald-600">已退 {{ row.refunded_credits }} 积分</div>
          </template>
        </el-table-column>
        <el-table-column prop="created_at" label="创建时间" width="160" />
        <el-table-column label="操作" width="220" fixed="right">
          <template #default="{ row }">
            <el-button text type="primary" size="small" @click="openDetail(row.task_no)">详情</el-button>
            <el-button v-if="row.results?.length" text type="primary" size="small" @click="downloadZip(row.task_no)">下载</el-button>
            <el-button v-if="['failed', 'partial_success'].includes(row.status)" text type="warning" size="small" @click="retryOne(row.task_no)">
              重试
            </el-button>
            <el-button v-if="['queued', 'processing'].includes(row.status)" text type="danger" size="small" @click="cancelOne(row.task_no)">
              取消
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="flex justify-end">
        <el-pagination v-model:current-page="page" :page-size="15" :total="total" layout="total, prev, pager, next" @current-change="loadTasks" />
      </div>
    </div>

    <!-- 任务详情抽屉（含进度时间轴、子任务拆分、结果预览与积分明细） -->
    <el-drawer v-model="detailVisible" title="任务详情与积分明细" size="640px">
      <div v-if="detail" class="space-y-5">
        <!-- 进度时间轴 -->
        <div class="p-4 rounded-xl bg-white border border-[#E8EAF0]">
          <el-steps :active="detailStepActive(detail.status)" :process-status="detailStepStatus(detail.status)" finish-status="success" simple>
            <el-step title="已创建" />
            <el-step title="排队中" />
            <el-step title="生成中" />
            <el-step :title="detail.status === 'failed' ? '已失败' : detail.status === 'cancelled' ? '已取消' : detail.status === 'partial_success' ? '部分完成' : '已完成'" />
          </el-steps>
        </div>

        <div class="p-4 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] grid grid-cols-2 gap-3 text-xs">
          <div><span class="text-[#9096A5]">任务编号：</span><span class="font-mono">{{ detail.task_no }}</span></div>
          <div><span class="text-[#9096A5]">当前状态：</span><el-tag size="small" :type="statusTag(detail.status)">{{ statusLabel(detail.status) }}</el-tag></div>
          <div><span class="text-[#9096A5]">使用模型：</span>{{ modelLabel(detail.model_code) }}</div>
          <div class="tide-num"><span class="text-[#9096A5]">积分明细：</span>冻结 {{ detail.estimated_credits }} / 实扣 {{ detail.actual_credits }} / 退款 {{ detail.refunded_credits }}</div>
          <div class="col-span-2"><span class="text-[#9096A5]">提示词：</span>{{ detail.prompt }}</div>
          <div v-if="detail.error_message" class="col-span-2 p-2.5 rounded-lg bg-red-50 border border-red-200 flex flex-wrap items-center justify-between gap-2 text-red-700">
            <span>{{ detail.error_message }}<template v-if="detail.refunded_credits > 0">（已自动退回 {{ detail.refunded_credits }} 积分）</template></span>
            <el-button v-if="['failed', 'partial_success'].includes(detail.status)" size="small" type="warning" plain @click="retryOne(detail.task_no); detailVisible = false">重试失败项</el-button>
          </div>
        </div>

        <el-alert
          v-if="detail.status === 'succeeded' && !(detail.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次任务暂未获取到可预览的生成文件，请稍后刷新或重新生成。"
        />

        <div v-if="detail.results?.length">
          <div class="flex items-center justify-between mb-2">
            <h4 class="text-sm font-semibold">生成结果 ({{ detail.results.length }})</h4>
            <el-button size="small" type="primary" plain @click="downloadZip(detail.task_no)">打包下载 ZIP</el-button>
          </div>
          <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
            <div v-for="r in detail.results" :key="r.id" class="rounded-lg border overflow-hidden">
              <video
                v-if="r.result_type === 'video'"
                :src="r.file_url"
                controls
                preload="metadata"
                class="w-full h-32 object-cover bg-black"
              />
              <el-image
                v-else
                :src="r.thumbnail_url || r.file_url"
                :preview-src-list="detail.results.filter((x: any) => x.result_type !== 'video' && x.file_url).map((x: any) => x.file_url)"
                :initial-index="detail.results.filter((x: any) => x.result_type !== 'video' && x.file_url).findIndex((x: any) => x.id === r.id)"
                preview-teleported
                fit="cover"
                class="w-full h-32"
              />
              <div class="p-1.5 text-[11px] flex items-center justify-between gap-1">
                <span class="truncate">{{ r.slot_label }}</span>
                <button v-if="r.result_type !== 'video'" class="text-[#3E5BFF] hover:underline shrink-0" @click="openTextEditor(r)">排版</button>
              </div>
            </div>
          </div>
        </div>

        <div>
          <h4 class="text-sm font-semibold mb-2">子任务拆分状态 ({{ detail.subtasks?.length || 0 }})</h4>
          <el-table :data="detail.subtasks || []" size="small" border>
            <el-table-column prop="slot_label" label="槽位/SKU" width="130" />
            <el-table-column label="状态" width="95">
              <template #default="{ row }">
                <el-tag size="small" :type="statusTag(row.status)">{{ statusLabel(row.status) }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="unit_credits" label="积分" width="60" />
            <el-table-column prop="error_message" label="备注/错误" show-overflow-tooltip />
          </el-table>
        </div>

        <div>
          <h4 class="text-sm font-semibold mb-2">关联积分明细</h4>
          <el-table :data="detail.credit_transactions || []" size="small" border>
            <el-table-column label="类型" width="105">
              <template #default="{ row }">
                <el-tag size="small" effect="plain">{{ txTypeLabel(row.tx_type) }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="amount" label="变动" width="75" />
            <el-table-column prop="balance_after" label="可用余额" width="85" />
            <el-table-column prop="remark" label="说明" show-overflow-tooltip />
          </el-table>
        </div>
      </div>
    </el-drawer>

    <DetailTextLayerEditor
      v-model="textEditorVisible"
      :asset-id="textEditorTarget?.asset_file_id"
      :image-url="textEditorTarget?.preview_url || textEditorTarget?.file_url"
    />
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { taskApi } from '@/api'
import { openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'

const router = useRouter()
const authStore = useAuthStore()

function detailStepActive(status: string): number {
  if (status === 'pending') return 0
  if (status === 'queued') return 1
  if (status === 'processing' || status === 'cancel_requested') return 2
  return 4
}

function detailStepStatus(status: string): 'error' | 'process' | 'finish' | 'wait' | 'success' {
  if (status === 'failed' || status === 'cancelled') return 'error'
  if (status === 'partial_success') return 'finish'
  return 'process'
}

function modelLabel(code: string): string {
  const map: Record<string, string> = {
    'seedream-5.0-pro': 'Seedream 5.0 Pro',
    'seedream-4.0': 'Seedream 4.0',
    'openai-image-1': 'GPT Image 1',
    'video-sora-2': 'OpenAI Sora 2',
    'video-seedance-pro': 'Seedance 电商视频',
    'verification-sandbox-image': '联调测试通道',
  }
  return map[code] || code || '-'
}

function txTypeLabel(t: string): string {
  const map: Record<string, string> = {
    freeze: '任务冻结',
    task_freeze: '任务冻结',
    consume: '任务消费',
    task_settle: '任务消费',
    task_consume: '任务消费',
    refund: '失败退款',
    release: '退还解冻',
    task_refund: '失败退款',
    recharge: '积分充值',
    plan_grant: '套餐赠送',
    register_gift: '注册赠送',
    checkin: '每日签到',
    admin_adjust: '平台调整',
  }
  return map[t] || t
}

const loading = ref(false)
const items = ref<any[]>([])
const total = ref(0)
const page = ref(1)
const selectedNos = ref<string[]>([])
const detailVisible = ref(false)
const detail = ref<any>(null)
const textEditorVisible = ref(false)
const textEditorTarget = ref<any>(null)
const sseConnected = ref(false)

function openTextEditor(r: any) {
  textEditorTarget.value = r
  textEditorVisible.value = true
}
let es: EventSource | null = null

const filter = reactive({ keyword: '', task_type: '', status: '' })

async function loadTasks() {
  loading.value = true
  try {
    const res = await taskApi.list({
      page: page.value,
      page_size: 15,
      keyword: filter.keyword || undefined,
      task_type: filter.task_type || undefined,
      status: filter.status || undefined,
    })
    items.value = res.items || []
    total.value = res.total || 0
  } finally {
    loading.value = false
  }
}

let sseReconnectTimer: ReturnType<typeof setTimeout> | null = null
let isUnmounted = false

async function connectSSE() {
  if (isUnmounted || typeof EventSource === 'undefined') return
  if (sseReconnectTimer) {
    clearTimeout(sseReconnectTimer)
    sseReconnectTimer = null
  }
  try {
    const res = await taskApi.createStreamToken()
    if (isUnmounted || !res?.stream_url) return
    es?.close()
    es = new EventSource(res.stream_url)
    es.onopen = () => (sseConnected.value = true)
    es.addEventListener('progress', (ev: MessageEvent) => {
      try {
        const payload = JSON.parse(ev.data)
        if (Array.isArray(payload.tasks)) {
          const map = new Map<string, any>(payload.tasks.map((t: any) => [t.task_no, t]))
          let changed = false
          for (const row of items.value) {
            const live = map.get(row.task_no)
            if (live && (live.status !== row.status || live.progress !== row.progress)) {
              Object.assign(row, live)
              changed = true
            }
          }
          if (changed) authStore.fetchProfile()
        }
      } catch {
        // ignore
      }
    })
    es.onerror = () => {
      sseConnected.value = false
      es?.close()
      es = null
      if (!isUnmounted) {
        sseReconnectTimer = setTimeout(connectSSE, 8000)
      }
    }
  } catch {
    sseConnected.value = false
  }
}

async function openDetail(taskNo: string) {
  try {
    detail.value = await taskApi.detail(taskNo)
    detailVisible.value = true
  } catch {
    const fallback = items.value.find((it) => it.task_no === taskNo)
    if (fallback) {
      detail.value = fallback
      detailVisible.value = true
    } else {
      ElMessage.error('暂时无法加载任务详情，请稍后重试')
    }
  }
}

async function retryOne(taskNo: string) {
  await taskApi.retry(taskNo)
  ElMessage.success('已重新提交失败子任务')
  loadTasks()
  authStore.fetchProfile()
}

async function cancelOne(taskNo: string) {
  await ElMessageBox.confirm('确认取消该任务？未执行的子任务积分将自动退还。', '取消确认', { type: 'warning' })
  await taskApi.cancel(taskNo)
  ElMessage.success('任务已取消')
  loadTasks()
  authStore.fetchProfile()
}

async function batchRetry() {
  await taskApi.batchRetry(selectedNos.value)
  ElMessage.success('批量重试已提交')
  loadTasks()
}

async function batchDelete() {
  await ElMessageBox.confirm('仅删除已终态的历史任务记录，正在执行中的任务不会被删除，确认继续？', '批量删除确认', { type: 'warning' })
  await taskApi.batchDelete(selectedNos.value)
  selectedNos.value = []
  ElMessage.success('删除成功')
  loadTasks()
}

function downloadZip(taskNo: string) {
  openSignedTaskZip(taskNo)
}

function typeLabel(t: string) {
  const m: Record<string, string> = {
    image_gen: 'AI 图片',
    product_set: '商品套图',
    detail_page: '详情长图',
    sku_batch: 'SKU 批量图',
    replicate: '爆款复刻',
    video_gen: 'AI 视频',
  }
  return m[t] || t
}

function statusLabel(s: string) {
  const m: Record<string, string> = {
    queued: '排队中',
    processing: '处理中',
    succeeded: '成功',
    partial_success: '部分成功',
    failed: '失败',
    cancelled: '已取消',
  }
  return m[s] || s
}

function statusTag(s: string) {
  if (s === 'succeeded') return 'success'
  if (s === 'failed') return 'danger'
  if (s === 'partial_success') return 'warning'
  if (s === 'cancelled') return 'info'
  return 'primary'
}

onMounted(() => {
  loadTasks()
  connectSSE()
})

onBeforeUnmount(() => {
  isUnmounted = true
  if (sseReconnectTimer) {
    clearTimeout(sseReconnectTimer)
    sseReconnectTimer = null
  }
  es?.close()
  es = null
})
</script>

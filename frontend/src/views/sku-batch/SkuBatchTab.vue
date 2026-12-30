<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-6 tide-card p-5 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 class="text-sm font-semibold">SKU 批量规格图生产</h3>
          <p class="text-xs text-[#9096A5] mt-0.5">支持 Excel (.xlsx) / CSV 导入、逐行校验、错误行定位与失败行重跑</p>
        </div>
        <div class="flex items-center gap-2">
          <el-button size="small" plain @click="downloadExcelTemplate">下载 Excel 模板</el-button>
          <el-upload :show-file-list="false" accept=".xlsx,.csv,.txt" :before-upload="importExcelOrCsv">
            <el-button size="small" type="primary" plain :loading="parsing">导入 Excel / CSV</el-button>
          </el-upload>
        </div>
      </div>

      <!-- 错误行定位提示条 -->
      <el-alert
        v-if="validationErrors.length > 0"
        type="error"
        show-icon
        :closable="false"
        :title="`共发现 ${validationErrors.length} 行 SKU 数据校验异常，请修正后再批量生成`"
      >
        <div class="flex flex-wrap gap-1.5 mt-1.5">
          <el-tag
            v-for="err in validationErrors"
            :key="err.index"
            size="small"
            type="danger"
            class="cursor-pointer"
            @click="focusRow(err.index)"
          >
            定位第 {{ err.index + 1 }} 行: {{ err.messages.join('；') }}
          </el-tag>
        </div>
      </el-alert>

      <div class="flex items-center gap-3">
        <el-button size="small" plain @click="pickerVisible = true">选择基准商品图 ({{ refAssets.length }})</el-button>
        <el-input v-model="basePrompt" placeholder="商品核心外观描述（锁定款式结构）" class="flex-1" />
      </div>

      <el-table ref="skuTableRef" :data="skus" size="small" border max-height="320" :row-class-name="tableRowClassName">
        <el-table-column label="#" width="44" align="center">
          <template #default="{ $index }">{{ $index + 1 }}</template>
        </el-table-column>
        <el-table-column label="SKU 编号 *" width="130">
          <template #default="{ row }"><el-input v-model="row.sku_code" size="small" @input="clearRowServerErrors(row)" /></template>
        </el-table-column>
        <el-table-column label="颜色 *" width="100">
          <template #default="{ row }"><el-input v-model="row.color" size="small" @input="clearRowServerErrors(row)" /></template>
        </el-table-column>
        <el-table-column label="尺码 *" width="85">
          <template #default="{ row }"><el-input v-model="row.size" size="small" @input="clearRowServerErrors(row)" /></template>
        </el-table-column>
        <el-table-column label="规格备注">
          <template #default="{ row }"><el-input v-model="row.spec" size="small" @input="clearRowServerErrors(row)" /></template>
        </el-table-column>
        <el-table-column label="校验" width="70" align="center">
          <template #default="{ $index }">
            <el-tag v-if="rowErrorMap[$index]" size="small" type="danger" :title="rowErrorMap[$index].join('；')">异常</el-tag>
            <el-tag v-else size="small" type="success">正常</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="55" align="center">
          <template #default="{ $index }">
            <el-button text type="danger" size="small" :disabled="skus.length <= 1" @click="skus.splice($index, 1)">删</el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="flex items-center justify-between">
        <el-button size="small" plain @click="addSku">+ 手动添加 SKU</el-button>
        <div class="flex items-center gap-2">
          <el-select v-model="modelId" size="small" style="width: 190px">
            <el-option v-for="m in models" :key="m.id" :label="m.display_name" :value="m.id" />
          </el-select>
          <el-select v-model="aspectRatio" size="small" style="width: 85px">
            <el-option label="1:1" value="1:1" />
            <el-option label="3:4" value="3:4" />
          </el-select>
        </div>
      </div>

      <div
        v-if="estimatedCredits > 0 && estimatedCredits > (authStore.credits.available_credits || 0)"
        class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800 flex items-center justify-between gap-2"
      >
        <span>当前可用积分 {{ authStore.credits.available_credits || 0 }}，本次预计需要 {{ estimatedCredits }} 积分</span>
        <el-button size="small" type="warning" plain @click="router.push('/billing')">去充值</el-button>
      </div>

      <div v-if="estimateError" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800">
        {{ estimateError }}
      </div>

      <el-button
        type="primary"
        size="large"
        class="w-full !rounded-xl font-semibold"
        :loading="submitting"
        :disabled="validationErrors.length > 0 || skus.length > 50 || estimating || !(estimatedCredits > 0)"
        @click="submitSkuBatch"
      >
        {{ estimating ? '正在计算积分...' : `批量生成 ${skus.length} 个 SKU 图片${estimatedCredits > 0 ? `（预计 ${estimatedCredits} 积分）` : ''}` }}
      </el-button>
    </div>

    <!-- 右侧结果预览与失败行重新执行 -->
    <div class="lg:col-span-6 tide-card p-5 flex flex-col space-y-4">
      <div class="flex items-center justify-between">
        <h3 class="text-base font-semibold">SKU 生成结果与失败行重试</h3>
        <div class="flex items-center gap-2">
          <el-button
            v-if="failedSubtasks.length > 0"
            type="warning"
            size="small"
            plain
            @click="retryFailedRows"
          >
            重跑失败行 ({{ failedSubtasks.length }})
          </el-button>
          <el-button v-if="activeTask?.results?.length" type="primary" size="small" @click="downloadZip(activeTask.task_no)">
            批量打包下载 ZIP
          </el-button>
        </div>
      </div>

      <div v-if="activeTask" class="space-y-3">
        <el-progress v-if="['queued', 'processing'].includes(activeTask.status)" :percentage="activeTask.progress || 15" />

        <!-- 失败 SKU 行明细 -->
        <div v-if="failedSubtasks.length > 0" class="p-3 rounded-xl bg-red-50 border border-red-200 text-xs space-y-1.5">
          <div class="font-semibold text-red-700">以下 SKU 行执行失败（已保留成功结果，可单独或批量重跑）：</div>
          <div v-for="fs in failedSubtasks" :key="fs.id" class="flex items-center justify-between bg-white px-2.5 py-1.5 rounded border">
            <span><strong>{{ fs.sku_code || fs.slot_label }}</strong>：{{ fs.error_message || '执行失败' }}</span>
            <el-button text type="warning" size="small" @click="regenFailedSubtask(fs)">单独重跑</el-button>
          </div>
        </div>

        <el-alert
          v-if="activeTask.status === 'succeeded' && !(activeTask.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次 SKU 批量任务暂未获取到可预览的生成图片，请稍后刷新或重新生成。"
        />

        <div v-if="activeTask.results?.length" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div v-for="(r, idx) in activeTask.results" :key="r.id" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white">
            <el-image
              :src="r.preview_url || r.file_url"
              :preview-src-list="activeTask.results.map((x: any) => x.file_url)"
              :initial-index="Number(idx)"
              preview-teleported
              fit="cover"
              class="w-full h-44"
            />
            <div class="p-2.5 flex items-center justify-between gap-2 text-xs">
              <div class="min-w-0 flex-1">
                <el-tag size="small" class="max-w-full">
                  <span class="block truncate" :title="r.sku_code || r.slot_label">{{ r.sku_code || r.slot_label }}</span>
                </el-tag>
              </div>
              <button class="text-[#3E5BFF] hover:underline shrink-0 whitespace-nowrap" @click="downloadOne(r)">下载</button>
            </div>
          </div>
        </div>
      </div>
      <el-empty v-else description="下载 Excel 模板并导入 SKU 表格，通过校验后一键批量出图" class="my-auto" />
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="(l: any[]) => (refAssets = l)" />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { creditApi, generationApi, taskApi } from '@/api'
import { openSignedAssetDownload, openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'

const props = defineProps<{ models: any[] }>()
const router = useRouter()
const authStore = useAuthStore()
const estimatedCredits = ref(0)

const pickerVisible = ref(false)
const refAssets = ref<any[]>([])
const basePrompt = ref('经典通勤托特女包，保留原版型走线与金属扣件细节，纯白商业棚拍')
const modelId = ref<number | undefined>(undefined)
const aspectRatio = ref('1:1')
const submitting = ref(false)
const parsing = ref(false)
const highlightedRow = ref<number | null>(null)
const skuTableRef = ref<any>(null)
const activeTask = ref<any>(null)
let timer: any = null

const skus = ref([
  { sku_code: 'SKU-BAG-01', color: '象牙白', size: '中号', spec: '牛皮荔枝纹' },
  { sku_code: 'SKU-BAG-02', color: '焦糖棕', size: '中号', spec: '牛皮荔枝纹' },
  { sku_code: 'SKU-BAG-03', color: '曜石黑', size: '大号', spec: '牛皮荔枝纹' },
])

const FORMULA_PREFIXES = ['=', '+', '@', '\t', '\r']
function hasFormulaPrefix(val: string): boolean {
  if (!val) return false
  if (FORMULA_PREFIXES.includes(val[0])) return true
  const trimmed = val.trimStart()
  if (trimmed && ['=', '+', '@'].includes(trimmed[0])) return true
  if (trimmed.startsWith('-') && trimmed.length > 1 && !/\d/.test(trimmed[1])) return true
  return false
}

const estimating = ref(false)
const estimateError = ref('')
let estimateSeq = 0

// 实时逐行 SKU 数据校验与错误行定位（与后端安全校验规则保持一致）
const validationErrors = computed(() => {
  const seen = new Map<string, number>()
  const list: Array<{ index: number; messages: string[] }> = []
  skus.value.forEach((row, idx) => {
    const msgs: string[] = []
    const fields: Array<[string, string]> = [
      [row.sku_code || '', 'SKU 编号'],
      [row.color || '', '颜色'],
      [row.size || '', '尺码'],
      [row.spec || '', '规格'],
    ]
    for (const [val, label] of fields) {
      if (val.length > 200) msgs.push(`${label}长度不能超过 200 字符`)
      if (hasFormulaPrefix(val)) msgs.push(`${label}不能以特殊公式符号开头`)
    }
    const code = (row.sku_code || '').trim()
    if (!code) msgs.push('SKU 编号不能为空')
    else if (code.length > 64) msgs.push('SKU 编号长度不能超过 64 字符')
    else if (seen.has(code)) msgs.push(`与第 ${seen.get(code)! + 1} 行编号重复`)
    else seen.set(code, idx)
    if (!(row.color || '').trim()) msgs.push('颜色不能为空')
    if (!(row.size || '').trim()) msgs.push('尺码不能为空')
    if (Array.isArray((row as any)._serverErrors) && (row as any)._serverErrors.length > 0) {
      for (const se of (row as any)._serverErrors) {
        if (se && !msgs.includes(String(se))) msgs.push(String(se))
      }
    }
    if (msgs.length > 0) list.push({ index: idx, messages: msgs })
  })
  return list
})

const rowErrorMap = computed(() => {
  const map: Record<number, string[]> = {}
  for (const e of validationErrors.value) map[e.index] = e.messages
  return map
})

const failedSubtasks = computed(() => (activeTask.value?.subtasks || []).filter((s: any) => s.status === 'failed'))

watch(
  () => props.models,
  (list) => {
    if (list?.length && !modelId.value) modelId.value = list[0].id
  },
  { immediate: true }
)

watch(
  () => [modelId.value, skus.value.length],
  async ([mid, qty]) => {
    const seq = ++estimateSeq
    if (!mid || !qty || Number(qty) > 50) {
      estimating.value = false
      estimatedCredits.value = 0
      estimateError.value = Number(qty) > 50 ? '单次最多支持 50 个 SKU，请删减超出部分' : ''
      return
    }
    estimating.value = true
    estimateError.value = ''
    estimatedCredits.value = 0
    try {
      const est = await creditApi.estimate({
        model_id: Number(mid),
        task_type: 'sku_batch',
        resolution: '1K',
        quantity: Number(qty),
      })
      if (seq !== estimateSeq) return
      if (est && Number(est.total_credits) > 0) {
        estimatedCredits.value = Number(est.total_credits)
      } else {
        estimatedCredits.value = 0
        estimateError.value = '暂无法获取最新积分报价，请稍后重试'
      }
    } catch {
      if (seq !== estimateSeq) return
      estimatedCredits.value = 0
      estimateError.value = '暂无法获取最新积分报价，请稍后重试'
    } finally {
      if (seq === estimateSeq) estimating.value = false
    }
  },
  { immediate: true }
)

async function downloadOne(r: any) {
  if (r?.asset_file_id) {
    await openSignedAssetDownload(Number(r.asset_file_id))
  } else if (activeTask.value?.task_no) {
    await openSignedTaskZip(activeTask.value.task_no)
  }
}

function tableRowClassName({ rowIndex }: { rowIndex: number }) {
  if (highlightedRow.value === rowIndex) return '!bg-amber-100'
  if (rowErrorMap.value[rowIndex]) return '!bg-red-50'
  return ''
}

function focusRow(index: number) {
  highlightedRow.value = index
  const rows = skuTableRef.value?.$el?.querySelectorAll('.el-table__body-wrapper tbody tr')
  if (rows && rows[index]) {
    rows[index].scrollIntoView({ behavior: 'smooth', block: 'center' })
  }
  ElMessage.warning(`已滚动定位至第 ${index + 1} 行：${rowErrorMap.value[index]?.join('；')}`)
}

function clearRowServerErrors(row: any) {
  if (row && row._serverErrors) delete row._serverErrors
}

function addSku() {
  if (skus.value.length >= 50) {
    ElMessage.warning('单次最多批量生成 50 个 SKU 图片')
    return
  }
  skus.value.push({ sku_code: `SKU-${skus.value.length + 1}`, color: '新色号', size: '标准码', spec: '' })
}

async function downloadExcelTemplate() {
  await generationApi.downloadSkuTemplateXlsx()
  ElMessage.success('Excel 模板已下载')
}

async function importExcelOrCsv(file: File) {
  parsing.value = true
  try {
    const res = await generationApi.skuParseExcel(file)
    if (Array.isArray(res.rows) && res.rows.length > 0) {
      skus.value = res.rows.map((r: any) => ({
        sku_code: r.sku_code,
        color: r.color,
        size: r.size,
        spec: r.spec,
        ...(Array.isArray(r.errors) && r.errors.length > 0 ? { _serverErrors: r.errors } : {}),
      }))
      if (res.error_rows > 0) {
        ElMessage.warning(`已导入 ${res.total_rows} 行，其中 ${res.error_rows} 行存在校验错误，请根据红标定位修正`)
      } else {
        ElMessage.success(`Excel 校验通过，共导入 ${res.valid_rows} 条 SKU`)
      }
    } else {
      ElMessage.warning('未在表格中解析到有效 SKU 数据')
    }
  } finally {
    parsing.value = false
  }
  return false
}

async function submitSkuBatch() {
  if (skus.value.length > 50) {
    ElMessage.error('单次最多批量生成 50 个 SKU 图片')
    return
  }
  if (validationErrors.value.length > 0) {
    ElMessage.error('请先修正所有标红异常行')
    return
  }
  if (estimating.value || !(estimatedCredits.value > 0)) {
    ElMessage.warning('请等待最新积分报价加载完成后再提交')
    return
  }
  submitting.value = true
  try {
    const res = await generationApi.skuBatch({
      model_id: modelId.value,
      title: `[SKU批量图] 共${skus.value.length}款`,
      prompt: basePrompt.value,
      input_asset_ids: refAssets.value.map((a) => a.id),
      aspect_ratio: aspectRatio.value,
      resolution: '1K',
      skus: skus.value,
    })
    activeTask.value = res.task
    ElMessage.success(`SKU 批量任务 ${res.task.task_no} 已提交`)
    await authStore.fetchProfile()
    pollTask(res.task.task_no)
  } finally {
    submitting.value = false
  }
}

function pollTask(taskNo: string) {
  if (timer) clearInterval(timer)
  timer = setInterval(async () => {
    const d = await taskApi.detail(taskNo)
    activeTask.value = d
    if (['succeeded', 'partial_success', 'failed', 'cancelled'].includes(d.status)) {
      clearInterval(timer)
      await authStore.fetchProfile()
    }
  }, 1500)
}

async function retryFailedRows() {
  if (!activeTask.value) return
  activeTask.value = await taskApi.retry(activeTask.value.task_no)
  pollTask(activeTask.value.task_no)
  ElMessage.success('已重新提交所有失败 SKU 行')
}

async function regenFailedSubtask(fs: any) {
  if (!activeTask.value) return
  const res = await taskApi.regenerateSubtask(activeTask.value.task_no, fs.id)
  ElMessage.success(`已为 ${fs.sku_code} 提交单独重试任务 ${res.task.task_no}`)
  await authStore.fetchProfile()
}

function downloadZip(taskNo: string) {
  openSignedTaskZip(taskNo)
}

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

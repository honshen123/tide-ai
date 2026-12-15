<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-6 tide-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <div>
          <h3 class="text-sm font-semibold">SKU 批量规格图生产</h3>
          <p class="text-xs text-[#9096A5] mt-0.5">严格锁定原商品核心外观版型一致，按 SKU 自动命名并关联导出</p>
        </div>
        <div class="flex items-center gap-2">
          <el-button size="small" plain @click="downloadCsvTemplate">下载 CSV 模板</el-button>
          <el-upload :show-file-list="false" accept=".csv,.txt" :before-upload="importCsv">
            <el-button size="small" type="primary" plain>导入 CSV</el-button>
          </el-upload>
        </div>
      </div>

      <div class="flex items-center gap-3">
        <el-button size="small" plain @click="pickerVisible = true">选择基准商品图 ({{ refAssets.length }})</el-button>
        <el-input v-model="basePrompt" placeholder="商品核心外观描述（锁定款式结构）" class="flex-1" />
      </div>

      <el-table :data="skus" size="small" border max-height="300">
        <el-table-column label="SKU 编号" width="130">
          <template #default="{ row }"><el-input v-model="row.sku_code" size="small" /></template>
        </el-table-column>
        <el-table-column label="颜色" width="110">
          <template #default="{ row }"><el-input v-model="row.color" size="small" /></template>
        </el-table-column>
        <el-table-column label="尺码" width="90">
          <template #default="{ row }"><el-input v-model="row.size" size="small" /></template>
        </el-table-column>
        <el-table-column label="规格备注">
          <template #default="{ row }"><el-input v-model="row.spec" size="small" /></template>
        </el-table-column>
        <el-table-column label="操作" width="60" align="center">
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
          <el-select v-model="aspectRatio" size="small" style="width: 90px">
            <el-option label="1:1" value="1:1" />
            <el-option label="3:4" value="3:4" />
          </el-select>
        </div>
      </div>

      <el-button type="primary" size="large" class="w-full !rounded-xl font-semibold" :loading="submitting" @click="submitSkuBatch">
        批量生成 {{ skus.length }} 个 SKU 图片（自动按 SKU 编码命名）
      </el-button>
    </div>

    <div class="lg:col-span-6 tide-card p-5 flex flex-col">
      <div class="flex items-center justify-between mb-3">
        <h3 class="text-base font-semibold">SKU 生成结果关联预览</h3>
        <el-button v-if="activeTask?.results?.length" type="primary" size="small" @click="downloadZip(activeTask.task_no)">
          批量打包下载 ZIP
        </el-button>
      </div>
      <div v-if="activeTask" class="space-y-3">
        <el-progress v-if="['queued', 'processing'].includes(activeTask.status)" :percentage="activeTask.progress || 15" />
        <div class="grid grid-cols-2 gap-3">
          <div v-for="r in activeTask.results" :key="r.id" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white">
            <el-image :src="r.preview_url || r.file_url" :preview-src-list="activeTask.results.map((x: any) => x.file_url)" fit="cover" class="w-full h-44" />
            <div class="p-2.5 flex items-center justify-between text-xs">
              <el-tag size="small">{{ r.sku_code || r.slot_label }}</el-tag>
              <a :href="r.file_url" target="_blank" download class="text-[#405CFF]">下载</a>
            </div>
          </div>
        </div>
      </div>
      <el-empty v-else description="导入 CSV 或在左侧编辑 SKU 表格后批量出图" class="my-auto" />
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="(l: any[]) => (refAssets = l)" />
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { generationApi, taskApi } from '@/api'
import { getAuthDownloadUrl } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'

const props = defineProps<{ models: any[] }>()
const authStore = useAuthStore()

const pickerVisible = ref(false)
const refAssets = ref<any[]>([])
const basePrompt = ref('经典通勤托特女包，保留原版型走线与金属扣件细节，纯白商业棚拍')
const modelId = ref(0)
const aspectRatio = ref('1:1')
const submitting = ref(false)
const activeTask = ref<any>(null)
let timer: any = null

const skus = ref([
  { sku_code: 'SKU-BAG-01', color: '象牙白', size: '中号', spec: '牛皮荔枝纹' },
  { sku_code: 'SKU-BAG-02', color: '焦糖棕', size: '中号', spec: '牛皮荔枝纹' },
  { sku_code: 'SKU-BAG-03', color: '曜石黑', size: '大号', spec: '牛皮荔枝纹' },
])

watch(
  () => props.models,
  (list) => {
    if (list?.length && !modelId.value) modelId.value = list[0].id
  },
  { immediate: true }
)

function addSku() {
  skus.value.push({ sku_code: `SKU-${skus.value.length + 1}`, color: '新色号', size: '标准码', spec: '' })
}

function downloadCsvTemplate() {
  const csv = 'sku_code,color,size,spec\nSKU-001,象牙白,M,纯棉透气\nSKU-002,雾霾蓝,L,纯棉透气\n'
  const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = 'tide_sku_template.csv'
  a.click()
  URL.revokeObjectURL(url)
}

async function importCsv(file: File) {
  const text = await file.text()
  const lines = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean)
  const parsed: any[] = []
  for (let i = 0; i < lines.length; i++) {
    if (i === 0 && lines[i].toLowerCase().includes('sku')) continue
    const cols = lines[i].split(',').map((c) => c.trim())
    if (cols[0]) {
      parsed.push({ sku_code: cols[0], color: cols[1] || '标准色', size: cols[2] || '均码', spec: cols[3] || '' })
    }
  }
  if (parsed.length > 0) {
    skus.value = parsed
    ElMessage.success(`成功导入 ${parsed.length} 条 SKU 记录`)
  } else {
    ElMessage.warning('未解析到有效 SKU 数据')
  }
  return false
}

async function submitSkuBatch() {
  if (!basePrompt.value.trim()) {
    ElMessage.warning('请填写基准商品描述')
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
    timer = setInterval(async () => {
      const d = await taskApi.detail(res.task.task_no)
      activeTask.value = d
      if (['succeeded', 'partial_success', 'failed', 'cancelled'].includes(d.status)) {
        clearInterval(timer)
        await authStore.fetchProfile()
      }
    }, 1500)
  } finally {
    submitting.value = false
  }
}

function downloadZip(taskNo: string) {
  window.open(getAuthDownloadUrl(`/tasks/${taskNo}/download`), '_blank')
}

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

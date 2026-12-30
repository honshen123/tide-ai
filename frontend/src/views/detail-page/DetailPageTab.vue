<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-5 tide-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold">商品详情长图结构配置</h3>
        <el-button size="small" plain @click="pickerVisible = true">引用商品图 ({{ refAssets.length }})</el-button>
      </div>

      <el-input v-model="form.product_name" placeholder="商品名称与核心卖点概述（必填）" />

      <div class="grid grid-cols-3 gap-2">
        <div>
          <div class="text-xs text-[#5B6275] mb-1">导出宽度 (px)</div>
          <el-input-number v-model="form.width" :min="480" :max="1500" :step="50" size="small" class="!w-full" />
        </div>
        <div>
          <div class="text-xs text-[#5B6275] mb-1">单屏高度 (px)</div>
          <el-input-number v-model="form.section_height" :min="600" :max="1800" :step="100" size="small" class="!w-full" />
        </div>
        <div>
          <div class="text-xs text-[#5B6275] mb-1">详情语言</div>
          <el-select v-model="form.language" size="small">
            <el-option v-for="l in ['中文', '英文', '印尼语', '泰语', '越南语']" :key="l" :label="l" :value="l" />
          </el-select>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-2">
        <el-select v-model="form.model_id" placeholder="选择模型">
          <el-option v-for="m in models" :key="m.id" :label="m.display_name" :value="m.id" />
        </el-select>
        <el-select v-model="form.resolution">
          <el-option label="1K 高清" value="1K" />
          <el-option label="2K 超清" value="2K" />
        </el-select>
      </div>

      <!-- 模块顺序与分段提示词编辑 -->
      <div class="space-y-2">
        <div class="flex items-center justify-between">
          <span class="text-xs font-semibold text-[#20232B]">详情模块排序（共 {{ sections.length }} 屏）</span>
          <el-button size="small" text type="primary" @click="addSection">+ 新增模块</el-button>
        </div>
        <div
          v-for="(sec, idx) in sections"
          :key="idx"
          class="p-2.5 rounded-lg border border-[#E8EAF0] bg-[#FAFBFD] space-y-1.5"
        >
          <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
              <span class="text-xs font-bold text-[#405CFF]">第{{ idx + 1 }}屏</span>
              <el-input v-model="sec.label" size="small" style="width: 145px" />
            </div>
            <div class="flex items-center gap-1">
              <el-button size="small" text :disabled="idx === 0" title="上移" @click="moveSection(idx, -1)">
                <TideIcon name="arrow-up" :size="13" />
              </el-button>
              <el-button size="small" text :disabled="idx === sections.length - 1" title="下移" @click="moveSection(idx, 1)">
                <TideIcon name="arrow-down" :size="13" />
              </el-button>
              <el-button size="small" text type="danger" :disabled="sections.length <= 1" @click="sections.splice(idx, 1)">删</el-button>
            </div>
          </div>
          <el-input v-model="sec.prompt" size="small" placeholder="该屏文案与视觉表现描述..." />
        </div>
      </div>

      <el-button type="primary" size="large" class="w-full !rounded-xl font-semibold" :loading="submitting" @click="submitDetailPage">
        生成商品详情长图（{{ sections.length }} 屏切片）
      </el-button>
    </div>

    <!-- 右侧长图连贯预览与切片下载 -->
    <div class="lg:col-span-7 tide-card p-5 flex flex-col">
      <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <div class="flex items-center gap-2">
          <h3 class="text-base font-semibold">详情长图预览</h3>
          <el-radio-group v-if="activeTask?.results?.length" v-model="previewMode" size="small">
            <el-radio-button value="split">分屏编辑</el-radio-button>
            <el-radio-button value="seamless">连贯长图</el-radio-button>
          </el-radio-group>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <el-button size="small" plain @click="openBlankTextEditor">在线图文编辑器</el-button>
          <el-button
            v-if="activeTask && ['partial_success', 'failed'].includes(activeTask.status)"
            size="small"
            type="warning"
            plain
            @click="retryFailedSlices"
          >
            重试失败分屏
          </el-button>
          <el-button
            v-if="activeTask?.detail_master?.asset_file_id"
            size="small"
            type="success"
            plain
            @click="downloadMasterImage"
          >
            下载完整长图
          </el-button>
          <el-button v-if="activeTask?.results?.length" type="primary" size="small" @click="downloadZip(activeTask.task_no)">
            长图切片 ZIP 下载
          </el-button>
        </div>
      </div>

      <div v-if="activeTask" class="space-y-3">
        <el-progress v-if="['queued', 'processing'].includes(activeTask.status)" :percentage="activeTask.progress || 15" />
        <el-alert
          v-if="activeTask.status === 'succeeded' && !(activeTask.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次详情长图任务暂未获取到可预览的切片文件，请稍后刷新或重新生成。"
        />
        <el-alert
          v-if="activeTask.detail_master?.missing_sections?.length"
          type="warning"
          show-icon
          :closable="false"
          :title="`部分分屏未生成成功（缺失：${activeTask.detail_master.missing_sections.map((m: any) => `第${Number(m.seq_index) + 1}屏 ${m.slot_label}`).join('、')}），可点击上方「重试失败分屏」补齐。`"
        />
        <div
          v-if="activeTask.results?.length"
          class="max-h-[680px] overflow-y-auto rounded-xl border border-[#E8EAF0] bg-[#F5F6F9] p-4 flex flex-col items-center"
          :class="previewMode === 'seamless' ? 'gap-0' : 'gap-3'"
        >
          <div
            v-for="(r, idx) in activeTask.results"
            :key="r.id"
            class="w-full max-w-[460px] shrink-0 bg-white overflow-hidden"
            :class="previewMode === 'seamless' ? '' : 'rounded-lg shadow-xs border border-[#E8EAF0]'"
          >
            <el-image
              :src="r.preview_url || r.file_url"
              :preview-src-list="activeTask.results.map((x: any) => x.file_url)"
              :initial-index="Number(idx)"
              preview-teleported
              fit="cover"
              class="w-full block"
            />
            <div v-if="previewMode === 'split'" class="min-h-[38px] px-3 py-2 bg-[#FAFBFD] border-t border-[#E8EAF0] flex flex-wrap items-center justify-between gap-2 text-xs">
              <span class="text-[#5B6275] font-medium min-w-0 truncate">
                第 {{ (r.seq_index ?? Number(idx)) + 1 }} 屏 · {{ r.slot_label || '详情切片' }}
                <span v-if="r.width && r.height" class="text-[#9096A5] ml-1">{{ r.width }}×{{ r.height }}</span>
              </span>
              <div class="flex items-center gap-3 shrink-0">
                <button class="text-[#3E5BFF] font-medium hover:underline whitespace-nowrap" @click="openSliceTextEditor(r)">编辑文字图层</button>
                <button class="text-amber-600 hover:underline whitespace-nowrap" @click="openSliceInpaint(r)">局部重绘</button>
              </div>
            </div>
          </div>
        </div>
      </div>
      <el-empty v-else description="自定义左侧详情模块顺序与尺寸，一键生成连贯商品详情长图，或点击右上角「在线图文编辑器」直接排版" class="my-auto" />
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="(l: any[]) => (refAssets = l)" />
    <DetailTextLayerEditor
      v-model="textEditorVisible"
      :asset-id="textEditorTarget?.asset_file_id"
      :image-url="textEditorTarget?.preview_url || textEditorTarget?.file_url"
      :default-title="textEditorTitle"
      :default-subtitle="textEditorSubtitle"
      :default-width="textEditorTarget?.width || form.width"
      :default-height="textEditorTarget?.height || form.section_height"
      @saved="onTextLayerSaved"
    />
    <CanvasInpaintMaskEditor
      v-model="inpaintVisible"
      :asset-id="inpaintTarget?.asset_file_id"
      :image-url="inpaintTarget?.preview_url || inpaintTarget?.file_url"
      :submitting="submittingInpaint"
      @submit="submitSliceInpaint"
    />
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, reactive, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { assetApi, generationApi, taskApi } from '@/api'
import { openSignedAssetDownload, openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import TideIcon from '@/components/TideIcon.vue'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'
import CanvasInpaintMaskEditor from '@/components/CanvasInpaintMaskEditor.vue'
import { extractConciseTitle } from '@/utils/detailTextLayout'

const props = defineProps<{ models: any[] }>()
const authStore = useAuthStore()

const pickerVisible = ref(false)
const refAssets = ref<any[]>([])
const submitting = ref(false)
const activeTask = ref<any>(null)
const previewMode = ref<'split' | 'seamless'>('split')
const textEditorVisible = ref(false)
const textEditorTarget = ref<any>(null)
const textEditorTitle = ref('')
const textEditorSubtitle = ref('')
const inpaintVisible = ref(false)
const inpaintTarget = ref<any>(null)
const submittingInpaint = ref(false)
let timer: any = null

const form = reactive({
  model_id: 0,
  product_name: '',
  width: 750,
  section_height: 1000,
  language: '中文',
  resolution: '1K',
})

const sections = ref([
  { type: 'brand', label: '品牌介绍与首屏海报', prompt: '品牌信任背书与产品核心美学首屏展示' },
  { type: 'feature', label: '核心功能卖点拆解', prompt: '四大核心功能图标化结构拆解与亮点特写' },
  { type: 'material', label: '材质工艺微距展示', prompt: '高精微距展示优质面料/材质纹理与做工细节' },
  { type: 'scene', label: '真实使用场景展示', prompt: '多场景生活方式展示，增强消费者代入感' },
  { type: 'specs', label: '商品参数与规格表', prompt: '清晰规范的商品参数规格对照布局留白' },
  { type: 'service', label: '购买理由与售后保障', prompt: '品质认证、无忧售后与限时促销模块' },
])

watch(
  () => props.models,
  (list) => {
    if (list?.length && !form.model_id) form.model_id = list[0].id
  },
  { immediate: true }
)

function addSection() {
  sections.value.push({ type: 'promo', label: '促销活动模块', prompt: '大促活动权益与行动号召视觉排版' })
}

function moveSection(idx: number, delta: number) {
  const target = idx + delta
  const tmp = sections.value[idx]
  sections.value[idx] = sections.value[target]
  sections.value[target] = tmp
}

async function downloadMasterImage() {
  const id = activeTask.value?.detail_master?.asset_file_id
  if (id) {
    await openSignedAssetDownload(Number(id))
  }
}

async function onTextLayerSaved(savedAsset: any) {
  if (!activeTask.value?.task_no || !textEditorTarget.value?.id || !savedAsset?.id) return
  try {
    const updated = await taskApi.replaceResultAsset(
      activeTask.value.task_no,
      Number(textEditorTarget.value.id),
      Number(savedAsset.id)
    )
    activeTask.value = updated
    ElMessage.success('已同步更新当前分屏与完整长图母版')
  } catch {
    // 统一错误拦截器已提示
  }
}

async function retryFailedSlices() {
  if (!activeTask.value?.task_no) return
  activeTask.value = await taskApi.retry(activeTask.value.task_no)
  ElMessage.success('已重新提交失败分屏')
  if (timer) clearInterval(timer)
  timer = setInterval(async () => {
    const d = await taskApi.detail(activeTask.value.task_no)
    activeTask.value = d
    if (['succeeded', 'partial_success', 'failed', 'cancelled'].includes(d.status)) {
      clearInterval(timer)
      await authStore.fetchProfile()
    }
  }, 1500)
}

async function submitDetailPage() {
  if (!form.product_name.trim()) {
    ElMessage.warning('请填写商品名称与描述')
    return
  }
  submitting.value = true
  try {
    const res = await generationApi.detailPage({
      model_id: form.model_id,
      title: `[详情长图] ${form.product_name}`,
      prompt: form.product_name,
      input_asset_ids: refAssets.value.map((a) => a.id),
      width: form.width,
      section_height: form.section_height,
      language: form.language,
      resolution: form.resolution,
      sections: sections.value,
    })
    activeTask.value = res.task
    ElMessage.success('详情长图任务已提交，正在生成中')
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
  openSignedTaskZip(taskNo)
}

function openBlankTextEditor() {
  const firstRef = refAssets.value[0]
  textEditorTarget.value = firstRef ? { asset_file_id: firstRef.id, preview_url: firstRef.preview_url || firstRef.file_url } : null
  textEditorTitle.value = extractConciseTitle(form.product_name, 18) || form.product_name || '高转化商品首屏标题'
  textEditorSubtitle.value = sections.value[0]?.label || '核心卖点与品质保障'
  textEditorVisible.value = true
}

function openSliceTextEditor(r: any) {
  textEditorTarget.value = r
  textEditorTitle.value = extractConciseTitle(form.product_name || r.slot_label || '', 18) || form.product_name || r.slot_label || ''
  textEditorSubtitle.value = r.slot_label || ''
  textEditorVisible.value = true
}

function openSliceInpaint(r: any) {
  inpaintTarget.value = r
  inpaintVisible.value = true
}

async function submitSliceInpaint(payload: { maskFile: File; prompt: string }) {
  submittingInpaint.value = true
  try {
    const uploadedMask = await assetApi.upload(payload.maskFile, 'upload')
    await generationApi.image({
      model_id: form.model_id,
      title: `[详情局部重绘] ${payload.prompt.slice(0, 24)}`,
      prompt: `基于详情页原图进行局部重绘，仅修改指定蒙版区域：${payload.prompt}，保持未涂抹区域商品主体与构图一致`,
      input_asset_ids: inpaintTarget.value?.asset_file_id ? [inpaintTarget.value.asset_file_id] : [],
      mask_asset_id: uploadedMask.id,
      resolution: form.resolution,
      aspect_ratio: '3:4',
      count: 1,
      inpaint_mode: true,
    })
    inpaintVisible.value = false
    ElMessage.success('详情页局部重绘任务已提交至任务中心（生成后可在任务中心或资产库查看，不会自动覆盖当前分屏）')
    await authStore.fetchProfile()
  } finally {
    submittingInpaint.value = false
  }
}

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

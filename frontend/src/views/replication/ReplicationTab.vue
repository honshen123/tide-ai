<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-6 tide-card p-5 space-y-4">
      <el-alert
        type="info"
        show-icon
        :closable="false"
        title="合规声明：请仅上传自有或获合法授权的参考图片；本模块仅拆解构图、光影、色彩与排版风格，不提供去除第三方水印或仿冒受保护品牌标识功能。"
      />

      <div class="flex items-center justify-between">
        <span class="text-sm font-semibold">1. 上传参考爆款图</span>
        <div class="flex items-center gap-2">
          <el-button size="small" plain @click="pickerVisible = true">从资产库选择</el-button>
          <el-button size="small" type="primary" :disabled="!refAsset" :loading="analyzing" @click="analyzeRef">
            AI 拆解结构与反推提示词
          </el-button>
        </div>
      </div>

      <div v-if="refAsset" class="flex items-center gap-4 p-3 rounded-xl border border-[#E8EAF0] bg-[#FAFBFD]">
        <img :src="refAsset.thumbnail_url || refAsset.file_url" class="w-24 h-24 rounded-lg object-cover border" />
        <div class="text-xs space-y-1">
          <div class="font-semibold text-[#20232B]">{{ refAsset.original_name }}</div>
          <div class="text-[#9096A5]">尺寸：{{ refAsset.width }}×{{ refAsset.height }}</div>
          <el-button text type="danger" size="small" @click="refAsset = null">移除参考图</el-button>
        </div>
      </div>

      <!-- OpenCV + AI 结构分析结果 -->
      <div v-if="analysis" class="p-4 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] space-y-2.5 text-xs">
        <div class="font-semibold text-sm text-[#20232B]">爆款视觉结构拆解结果</div>
        <div class="grid grid-cols-2 gap-2">
          <div class="bg-white p-2 rounded border"><strong>构图：</strong>{{ analysis.structure_analysis?.subject_layout }}</div>
          <div class="bg-white p-2 rounded border"><strong>光影：</strong>{{ analysis.structure_analysis?.lighting }}</div>
          <div class="bg-white p-2 rounded border"><strong>推荐比例：</strong>{{ analysis.structure_analysis?.aspect_ratio }}</div>
          <div class="bg-white p-2 rounded border flex items-center gap-1.5">
            <strong>主色调：</strong>
            <span
              v-for="c in analysis.structure_analysis?.color_palette || []"
              :key="c"
              class="inline-block w-4 h-4 rounded-full border"
              :style="{ backgroundColor: c }"
              :title="c"
            />
          </div>
        </div>
        <div class="bg-white p-2 rounded border"><strong>营销排版：</strong>{{ analysis.structure_analysis?.marketing_layout }}</div>
      </div>

      <div>
        <div class="text-sm font-semibold mb-1.5">2. 可编辑反推提示词（相似风格原创再创作）</div>
        <el-input v-model="reversePrompt" type="textarea" :rows="4" placeholder="点击上方拆解后自动反推，您可自由替换为自有商品卖点..." />
      </div>

      <div class="grid grid-cols-3 gap-2">
        <el-select v-model="modelId">
          <el-option v-for="m in models" :key="m.id" :label="m.display_name" :value="m.id" />
        </el-select>
        <el-select v-model="aspectRatio">
          <el-option v-for="ar in ['1:1', '3:4', '4:3', '9:16', '16:9']" :key="ar" :label="ar" :value="ar" />
        </el-select>
        <el-input-number v-model="count" :min="1" :max="4" />
      </div>

      <el-button type="primary" size="large" class="w-full !rounded-xl font-semibold" :loading="submitting" @click="submitReplicate">
        生成多版本原创复刻创意 ({{ count }} 张)
      </el-button>
    </div>

    <div class="lg:col-span-6 tide-card p-5 flex flex-col">
      <h3 class="text-base font-semibold mb-3">原创复刻生成结果</h3>
      <div v-if="activeTask" class="space-y-3">
        <el-progress v-if="['queued', 'processing'].includes(activeTask.status)" :percentage="activeTask.progress || 15" />
        <el-alert
          v-if="activeTask.status === 'succeeded' && !(activeTask.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次复刻任务暂未获取到可预览的生成图片，请稍后刷新或重新生成。"
        />
        <div v-if="activeTask.results?.length" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div v-for="(r, idx) in activeTask.results" :key="r.id" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white">
            <el-image
              :src="r.preview_url || r.file_url"
              :preview-src-list="activeTask.results.map((x: any) => x.file_url)"
              :initial-index="Number(idx)"
              preview-teleported
              fit="cover"
              class="w-full h-56"
            />
            <div class="p-2 text-xs flex items-center justify-between gap-2">
              <span class="min-w-0 flex-1 truncate" :title="r.slot_label">{{ r.slot_label }}</span>
              <a :href="r.file_url" target="_blank" download class="text-[#405CFF] shrink-0 whitespace-nowrap hover:underline">下载</a>
            </div>
          </div>
        </div>
      </div>
      <el-empty v-else description="上传参考图并拆解结构与提示词后，生成多版本相似风格原创图" class="my-auto" />
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="1" @confirm="(l: any[]) => (refAsset = l[0] || null)" />
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { generationApi, taskApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'

const props = defineProps<{ models: any[] }>()
const authStore = useAuthStore()

const pickerVisible = ref(false)
const refAsset = ref<any>(null)
const analyzing = ref(false)
const analysis = ref<any>(null)
const reversePrompt = ref('')
const modelId = ref(0)
const aspectRatio = ref('3:4')
const count = ref(2)
const submitting = ref(false)
const activeTask = ref<any>(null)
let timer: any = null

watch(
  () => props.models,
  (list) => {
    if (list?.length && !modelId.value) modelId.value = list[0].id
  },
  { immediate: true }
)

async function analyzeRef() {
  if (!refAsset.value) return
  analyzing.value = true
  try {
    const res = await generationApi.assist({ action: 'analyze_reference', asset_ids: [refAsset.value.id] })
    analysis.value = res
    reversePrompt.value = res.reverse_prompt || ''
    if (res.structure_analysis?.aspect_ratio) aspectRatio.value = res.structure_analysis.aspect_ratio
    ElMessage.success('已完成 OpenCV 色彩/光影/构图拆解与提示词反推')
  } finally {
    analyzing.value = false
  }
}

async function submitReplicate() {
  if (!reversePrompt.value.trim()) {
    ElMessage.warning('请先拆解或输入复刻提示词')
    return
  }
  submitting.value = true
  try {
    const res = await generationApi.replicate({
      model_id: modelId.value,
      title: '[爆款复刻] 相似风格多版本创意',
      prompt: reversePrompt.value,
      input_asset_ids: refAsset.value ? [refAsset.value.id] : [],
      aspect_ratio: aspectRatio.value,
      resolution: '1K',
      count: count.value,
    })
    activeTask.value = res.task
    ElMessage.success('爆款复刻任务已提交队列')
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

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

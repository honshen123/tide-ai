<template>
  <div class="max-w-[1380px] mx-auto space-y-5">
    <!-- 顶部横幅概览 -->
    <div class="tide-card p-5 flex flex-wrap items-center justify-between gap-4 bg-gradient-to-r from-[#F4F7FF] via-white to-white">
      <div class="flex items-center gap-3.5">
        <div class="flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-br from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] text-white shadow-md shadow-[#405CFF]/25">
          <el-icon :size="22"><VideoCameraFilled /></el-icon>
        </div>
        <div>
          <div class="flex items-center gap-2">
            <h2 class="text-lg font-bold text-[#1A1D24]">AI 商品带货视频工作台</h2>
            <el-tag size="small" type="primary" effect="plain">已接入 Sora 2 / Sora 2 Pro / Seedance</el-tag>
          </div>
          <p class="text-xs text-[#6D7485] mt-0.5">
            上传商品首帧图，选择 Sora 2 声画同步模型与运镜风格，异步队列生成高转化短视频，失败自动全额退还积分
          </p>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <el-button v-if="authStore.isAdmin" size="small" plain @click="router.push('/admin/models')">
          配置视频模型 API Key
        </el-button>
        <el-button size="small" @click="loadHistory">刷新记录</el-button>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
      <!-- 左侧：专业视频创作配置区 -->
      <div class="lg:col-span-5 tide-card p-5 space-y-5">
        <!-- 1. 视频模型选择卡片 -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-[#1A1D24]">选择视频生成模型</span>
            <span class="text-[11px] text-[#8C93A4]">共 {{ videoModels.length }} 款可用模型</span>
          </div>
          <div class="space-y-2">
            <div
              v-for="m in videoModels"
              :key="m.id"
              class="p-3 rounded-xl border cursor-pointer transition flex items-start justify-between gap-2"
              :class="
                form.model_id === m.id
                  ? 'border-[#405CFF] bg-[#F5F7FF] shadow-xs'
                  : 'border-[#E8EAF0] bg-white hover:border-[#405CFF]/40'
              "
              @click="selectModel(m)"
            >
              <div class="min-w-0 space-y-1">
                <div class="flex items-center gap-1.5 flex-wrap">
                  <span class="text-sm font-bold text-[#1A1D24]">{{ m.display_name }}</span>
                  <el-tag v-if="m.capabilities?.badge" size="small" type="primary" effect="dark" class="!h-5 !text-[10px]">
                    {{ m.capabilities.badge }}
                  </el-tag>
                  <el-tag v-if="m.capabilities?.supports_audio" size="small" type="success" effect="plain" class="!h-5 !text-[10px]">
                    声画同步
                  </el-tag>
                </div>
                <p class="text-[11px] text-[#6D7485] line-clamp-2 leading-relaxed">{{ m.description }}</p>
              </div>
              <el-tag size="small" :type="m.is_configured ? 'success' : 'warning'" class="shrink-0">
                {{ m.is_configured ? '已就绪' : '待配置' }}
              </el-tag>
            </div>
          </div>

          <el-alert
            v-if="selectedModel && !selectedModel.is_configured"
            type="warning"
            show-icon
            :closable="false"
            title="当前模型尚未配置真实 API Key"
            description="管理员可在【模型管理】中填入 OpenAI Sora 2 或 Seedance 端点与 API Key；未配置时提交任务会明确返回配置错误并自动全额退还冻结积分。"
          />
        </div>

        <!-- 2. 首帧 / 尾帧商品参考图 -->
        <div class="space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-[#1A1D24]">商品首帧 / 参考图（最多 2 张，可选）</span>
            <div class="flex items-center gap-1.5">
              <el-button size="small" plain @click="triggerLocalUpload">本地上传</el-button>
              <el-button size="small" plain type="primary" @click="pickerVisible = true">从资产库选择</el-button>
            </div>
          </div>
          <input ref="fileInputRef" type="file" accept="image/png,image/jpeg,image/webp" class="hidden" @change="onLocalFileChange" />

          <div v-if="refAssets.length > 0" class="grid grid-cols-2 gap-2.5">
            <div v-for="(a, idx) in refAssets" :key="a.id" class="relative rounded-xl border border-[#E8EAF0] overflow-hidden bg-[#F8F9FC] h-28">
              <PrivateAssetImage :asset-id="a.id" fit="cover" />
              <span class="absolute top-1.5 left-1.5 rounded bg-slate-900/70 px-1.5 py-0.5 text-[10px] text-white">
                {{ idx === 0 ? '首帧参考图' : '尾帧/辅助图' }}
              </span>
              <button
                class="absolute top-1.5 right-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-black/60 text-white text-xs hover:bg-red-500"
                @click="refAssets.splice(idx, 1)"
              >
                ×
              </button>
            </div>
          </div>
          <div
            v-else
            class="rounded-xl border border-dashed border-[#D6DAE6] bg-[#FAFBFD] py-5 text-center text-xs text-[#8C93A4] cursor-pointer hover:border-[#405CFF]"
            @click="pickerVisible = true"
          >
            点击选择商品实拍图作为视频首帧，保持商品主体高度一致
          </div>
        </div>

        <!-- 3. 视频带货模式 -->
        <div class="space-y-2">
          <span class="text-xs font-semibold text-[#1A1D24]">创作模式</span>
          <el-radio-group v-model="form.video_mode" size="small" class="w-full grid grid-cols-4">
            <el-radio-button value="image_to_video">图生视频</el-radio-button>
            <el-radio-button value="product_showcase">商品展示</el-radio-button>
            <el-radio-button value="model_walk">模特走秀</el-radio-button>
            <el-radio-button value="marketing">营销广告</el-radio-button>
          </el-radio-group>
        </div>

        <!-- 4. 分镜脚本 + 运镜快捷标签 + AI 润色 -->
        <div class="space-y-2">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-[#1A1D24]">视频分镜与运镜脚本 *</span>
            <div class="flex items-center gap-1.5">
              <el-button size="small" plain @click="applyModeScript">一键填充脚本</el-button>
              <el-button size="small" type="primary" plain :loading="optimizing" @click="optimizeScript">AI 润色</el-button>
            </div>
          </div>
          <el-input
            v-model="form.prompt"
            type="textarea"
            :rows="4"
            placeholder="描述镜头运动、商品高光质感、模特动作、环境光影与声画节奏（例如：Sora 2 电影级镜头缓慢推近...）"
          />
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="tag in cameraTags"
              :key="tag"
              class="rounded-lg border border-[#E5E8F0] bg-[#FAFBFD] px-2.5 py-1 text-[11px] text-[#5B6275] transition hover:border-[#405CFF] hover:text-[#405CFF]"
              @click="appendTag(tag)"
            >
              + {{ tag }}
            </button>
          </div>
        </div>

        <!-- 5. 视频参数（根据模型能力动态适配时长） -->
        <div class="grid grid-cols-3 gap-2.5">
          <div>
            <div class="text-xs text-[#5B6275] mb-1">视频比例</div>
            <el-select v-model="form.aspect_ratio" size="small" class="w-full">
              <el-option label="9:16 竖屏" value="9:16" />
              <el-option label="16:9 横屏" value="16:9" />
              <el-option label="1:1 方形" value="1:1" />
            </el-select>
          </div>
          <div>
            <div class="text-xs text-[#5B6275] mb-1">视频时长</div>
            <el-select v-model="form.duration" size="small" class="w-full" @change="refreshEstimate">
              <el-option v-for="sec in availableDurations" :key="sec" :label="`${sec} 秒`" :value="sec" />
            </el-select>
          </div>
          <div>
            <div class="text-xs text-[#5B6275] mb-1">输出清晰度</div>
            <el-select v-model="form.resolution" size="small" class="w-full" @change="refreshEstimate">
              <el-option label="720p 高清" value="720p" />
              <el-option label="1080p 超清" value="1080p" />
            </el-select>
          </div>
        </div>

        <div v-if="selectedModel?.capabilities?.supports_audio" class="flex items-center justify-between rounded-xl bg-[#F8FAFF] border border-[#E2E8FF] px-3.5 py-2.5 text-xs">
          <div>
            <div class="font-semibold text-[#1A1D24]">启用原生声画同步音效</div>
            <div class="text-[11px] text-[#6D7485]">Sora 2 自动匹配商品环境音、自然光影氛围声与节奏音效</div>
          </div>
          <el-switch v-model="form.with_audio" />
        </div>

        <!-- 6. 实时积分预估提交按钮 -->
        <button
          class="w-full h-12 rounded-xl text-sm font-semibold flex items-center justify-center gap-2 transition"
          :class="
            form.prompt.trim() && !submitting
              ? 'bg-[#3E5BFF] text-white hover:bg-[#314CE0] shadow-[0_4px_14px_rgba(62,91,255,0.28)] cursor-pointer'
              : 'bg-[#ECEEF4] text-[#9AA1B2] cursor-not-allowed'
          "
          :disabled="!form.prompt.trim() || submitting"
          @click="submitVideo"
        >
          <span>{{ submitting ? '正在提交视频异步任务...' : `提交 ${selectedModel?.display_name || 'AI 视频'} 任务` }}</span>
          <span class="text-xs opacity-90">⚡ {{ estimatedCredits }} 积分</span>
        </button>
      </div>

      <!-- 右侧：视频成片预览与任务历史管理 -->
      <div class="lg:col-span-7 tide-card p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold text-[#1A1D24]">视频生成记录与成片预览</h3>
            <p class="text-xs text-[#8C93A4] mt-0.5">支持高清播放、下载 MP4、复用脚本与失败任务一键重试</p>
          </div>
          <div class="flex items-center gap-2">
            <el-select v-model="statusFilter" size="small" style="width: 115px">
              <el-option label="全部状态" value="" />
              <el-option label="处理中" value="processing" />
              <el-option label="已完成" value="succeeded" />
              <el-option label="已失败" value="failed" />
            </el-select>
            <el-button size="small" plain @click="loadHistory">刷新</el-button>
          </div>
        </div>

        <div v-if="filteredHistory.length === 0" class="py-14">
          <el-empty description="暂无 AI 视频生成任务，选择 Sora 2 模型并填写分镜脚本即可开始创作" />
        </div>

        <div v-else class="space-y-3.5">
          <div
            v-for="item in historyPager.paged.value"
            :key="item.task_no"
            class="p-4 rounded-2xl border border-[#E8EAF0] bg-[#FAFBFD] space-y-3 transition hover:border-[#405CFF]/35"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="font-bold text-sm text-[#1A1D24]">{{ item.title }}</span>
                  <el-tag size="small" effect="plain">{{ item.model_code }}</el-tag>
                  <el-tag size="small" :type="statusType(item.status)">{{ statusLabel(item.status) }}</el-tag>
                </div>
                <div class="text-[11px] text-[#8C93A4] mt-1 font-mono">
                  {{ item.task_no }} · {{ item.created_at }} · 预估 {{ item.estimated_credits }} / 实扣 {{ item.actual_credits }} 积分
                </div>
              </div>
              <div class="flex items-center gap-1.5 shrink-0">
                <el-button size="small" text type="primary" @click="reuseVideoPrompt(item)">复用脚本</el-button>
                <el-button v-if="item.status === 'failed'" size="small" text type="warning" @click="retryVideoTask(item.task_no)">重试</el-button>
              </div>
            </div>

            <div class="text-xs text-[#4B5263] leading-relaxed bg-white rounded-xl border border-[#ECEEF4] p-3">
              {{ item.prompt }}
            </div>

            <el-progress
              v-if="['queued', 'processing'].includes(item.status)"
              :percentage="item.progress || 20"
              :indeterminate="item.progress === 0"
            />

            <div v-if="item.error_message" class="text-xs text-red-600 bg-red-50 border border-red-100 p-2.5 rounded-xl">
              {{ item.error_message }}（已自动退还 {{ item.refunded_credits }} 积分至可用余额）
            </div>

            <div v-if="item.results?.[0]?.file_url" class="space-y-2">
              <video :src="item.results[0].file_url" controls class="w-full max-h-72 rounded-xl bg-black" />
              <div class="flex justify-end">
                <a :href="item.results[0].file_url" target="_blank" download class="text-xs font-semibold text-[#405CFF] hover:underline">
                  下载高清 MP4 成片 →
                </a>
              </div>
            </div>
          </div>

          <div v-if="historyPager.total.value > 5" class="flex justify-end pt-1">
            <el-pagination
              v-model:current-page="historyPager.page.value"
              v-model:page-size="historyPager.pageSize.value"
              :page-sizes="[5, 10, 20]"
              :total="historyPager.total.value"
              layout="total, sizes, prev, pager, next"
              small
            />
          </div>
        </div>
      </div>
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="2" @confirm="(l: any[]) => (refAssets = l)" />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { VideoCameraFilled } from '@element-plus/icons-vue'
import { assetApi, creditApi, generationApi, modelApi, taskApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useClientPager } from '@/composables/usePager'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'

const router = useRouter()
const authStore = useAuthStore()

const pickerVisible = ref(false)
const fileInputRef = ref<HTMLInputElement>()
const refAssets = ref<any[]>([])
const videoModels = ref<any[]>([])
const history = ref<any[]>([])
const statusFilter = ref('')
const submitting = ref(false)
const optimizing = ref(false)
const estimatedCredits = ref(80)

const form = reactive({
  model_id: 0,
  video_mode: 'image_to_video',
  prompt: '',
  aspect_ratio: '9:16',
  duration: 4,
  resolution: '720p',
  with_audio: true,
})

const cameraTags = [
  '缓慢推近特写',
  '360° 环绕展示',
  '电影级自然柔光',
  '模特自然转身演绎',
  '动态水花/光影质感',
  '结尾居中留白转化',
]

const modeScripts: Record<string, string> = {
  image_to_video: '0-2s：基于商品首帧实拍图，镜头缓慢平滑推近，突出商品精致纹理与自然高光反射；2-4s：柔和暖阳光影掠过商品表面，展现高级商业棚拍质感；结尾稳定居中构图，留出营销标语展示空间。',
  product_showcase: '电影级商业产品展示视频：镜头以 360° 缓慢环绕商品主体，依次特写材质工艺、边缘细节与结构质感，背景为极简高级大理石展台，柔光氛围与清晰景深，物理光影真实自然。',
  model_walk: '电商模特穿搭/手持演绎视频：时尚模特在自然光现代极简空间中从容转身并微笑展示商品，面料动态垂坠感真实自然，镜头平稳跟拍，突出上身/使用效果与高级氛围感。',
  marketing: '高转化电商信息流广告视频：开场 1 秒快速动态切入吸引注意力，中段多角度微距特写展示核心卖点与真实使用场景，画面明亮通透，结尾定格产品主视觉并预留大促价格贴纸位置。',
}

const selectedModel = computed(() => videoModels.value.find((m) => m.id === form.model_id))

const availableDurations = computed<number[]>(() => {
  const list = selectedModel.value?.capabilities?.durations
  return Array.isArray(list) && list.length > 0 ? list : [4, 8, 12]
})

const filteredHistory = computed(() => {
  if (!statusFilter.value) return history.value
  if (statusFilter.value === 'processing') {
    return history.value.filter((i) => ['queued', 'processing'].includes(i.status))
  }
  return history.value.filter((i) => i.status === statusFilter.value)
})

const historyPager = useClientPager(() => filteredHistory.value, 5)

function selectModel(m: any) {
  form.model_id = m.id
  const durs: number[] = Array.isArray(m.capabilities?.durations) ? m.capabilities.durations : [4, 8, 12]
  if (!durs.includes(form.duration)) {
    form.duration = durs[0]
  }
  refreshEstimate()
}

function applyModeScript() {
  form.prompt = modeScripts[form.video_mode] || modeScripts.image_to_video
}

function appendTag(tag: string) {
  form.prompt = form.prompt.trim() ? `${form.prompt.trim()}，${tag}` : tag
}

async function optimizeScript() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请先输入基础视频想法，再点击 AI 润色')
    return
  }
  optimizing.value = true
  try {
    const res = await generationApi.assist({
      action: 'optimize_prompt',
      prompt: `请将以下电商视频需求扩写为专业的 Sora 2 分镜与运镜脚本（含镜头运动、光影质感与节奏）：${form.prompt}`,
    })
    if (res?.optimized_prompt || res?.content) {
      form.prompt = res.optimized_prompt || res.content
      ElMessage.success('视频分镜脚本已优化')
    }
  } finally {
    optimizing.value = false
  }
}

function triggerLocalUpload() {
  fileInputRef.value?.click()
}

async function onLocalFileChange(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (refAssets.value.length >= 2) {
    ElMessage.warning('最多选择 2 张首尾帧商品参考图')
    return
  }
  const uploaded = await assetApi.upload(file, 'product')
  refAssets.value.push(uploaded)
  ElMessage.success('参考商品图已上传')
}

async function refreshEstimate() {
  if (!form.model_id) return
  try {
    const res = await creditApi.estimate({
      model_id: form.model_id,
      task_type: 'video_gen',
      resolution: form.resolution,
      quantity: 1,
    })
    estimatedCredits.value = Number(res?.total_credits ?? 80)
  } catch {
    // keep current value
  }
}

async function submitVideo() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请填写视频分镜与运镜脚本')
    return
  }
  submitting.value = true
  try {
    await generationApi.video({
      ...form,
      input_asset_ids: refAssets.value.map((a) => a.id),
    })
    ElMessage.success('AI 视频任务已提交异步队列')
    await authStore.fetchProfile()
    setTimeout(loadHistory, 1500)
  } finally {
    submitting.value = false
  }
}

function reuseVideoPrompt(item: any) {
  form.prompt = item.prompt || ''
  ElMessage.success('已复用该历史任务的视频脚本')
}

async function retryVideoTask(taskNo: string) {
  await taskApi.retry(taskNo)
  ElMessage.success('已重新提交该视频任务')
  setTimeout(loadHistory, 1200)
}

async function loadHistory() {
  const res = await generationApi.history({ task_type: 'video_gen', page: 1, page_size: 50 })
  history.value = res.items || []
}

function statusLabel(s: string) {
  const map: Record<string, string> = {
    queued: '排队中',
    processing: '生成中',
    succeeded: '已完成',
    failed: '已失败',
    cancelled: '已取消',
  }
  return map[s] || s
}

function statusType(s: string) {
  if (s === 'succeeded') return 'success'
  if (s === 'failed') return 'danger'
  if (s === 'cancelled') return 'info'
  return 'primary'
}

onMounted(async () => {
  videoModels.value = await modelApi.available('video_gen')
  if (videoModels.value.length) {
    selectModel(videoModels.value[0])
  }
  loadHistory()
})
</script>

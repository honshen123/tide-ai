<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <div class="lg:col-span-5 tide-card p-5 space-y-4">
      <h2 class="text-base font-semibold">AI 商品带货视频创作</h2>

      <el-alert
        v-if="selectedModel && !selectedModel.is_configured"
        type="warning"
        show-icon
        :closable="false"
        title="当前视频生成服务商未配置 API Key"
        description="视频模块采用统一 AI Provider 异步架构。请管理员前往【管理后台 → 模型管理】配置 Seedance / Kling 等真实视频服务商端点与密钥；未配置时提交任务将明确报错并全额退还冻结积分。"
      />

      <div>
        <div class="flex items-center justify-between mb-1.5">
          <span class="text-xs font-semibold">视频模式</span>
          <el-button text type="primary" size="small" @click="pickerVisible = true">选择首帧商品图 ({{ refAssets.length }})</el-button>
        </div>
        <el-radio-group v-model="form.video_mode" size="small">
          <el-radio-button value="image_to_video">图生视频</el-radio-button>
          <el-radio-button value="product_showcase">商品展示</el-radio-button>
          <el-radio-button value="model_walk">模特走秀</el-radio-button>
          <el-radio-button value="marketing">营销广告</el-radio-button>
        </el-radio-group>
      </div>

      <div>
        <div class="flex items-center justify-between mb-1">
          <span class="text-xs font-semibold">视频分镜与运镜脚本</span>
          <el-button size="small" plain @click="generateScript">生成带货脚本</el-button>
        </div>
        <el-input v-model="form.prompt" type="textarea" :rows="4" placeholder="描述镜头运动、产品特写、模特动作及节奏..." />
      </div>

      <div class="grid grid-cols-3 gap-2">
        <div>
          <div class="text-xs text-[#5B6275] mb-1">视频比例</div>
          <el-select v-model="form.aspect_ratio" size="small">
            <el-option label="9:16 竖屏" value="9:16" />
            <el-option label="16:9 横屏" value="16:9" />
            <el-option label="1:1 方形" value="1:1" />
          </el-select>
        </div>
        <div>
          <div class="text-xs text-[#5B6275] mb-1">视频时长</div>
          <el-select v-model="form.duration" size="small">
            <el-option label="5 秒" :value="5" />
            <el-option label="10 秒" :value="10" />
          </el-select>
        </div>
        <div>
          <div class="text-xs text-[#5B6275] mb-1">清晰度</div>
          <el-select v-model="form.resolution" size="small">
            <el-option label="720p" value="720p" />
            <el-option label="1080p" value="1080p" />
          </el-select>
        </div>
      </div>

      <div>
        <div class="text-xs text-[#5B6275] mb-1">视频模型</div>
        <el-select v-model="form.model_id" class="w-full">
          <el-option v-for="m in videoModels" :key="m.id" :label="m.display_name" :value="m.id" />
        </el-select>
      </div>

      <el-button type="primary" size="large" class="w-full !rounded-xl font-semibold" :loading="submitting" @click="submitVideo">
        提交 AI 视频异步任务
      </el-button>
    </div>

    <div class="lg:col-span-7 tide-card p-5 space-y-4">
      <h3 class="text-base font-semibold">视频生成记录与预览</h3>
      <div v-if="history.length === 0">
        <el-empty description="暂无 AI 视频生成任务" />
      </div>
      <div v-else class="space-y-3">
        <div v-for="item in history" :key="item.task_no" class="p-4 rounded-xl border border-[#E8EAF0] space-y-2">
          <div class="flex items-center justify-between">
            <span class="font-semibold text-sm">{{ item.title }}</span>
            <el-tag size="small" :type="item.status === 'succeeded' ? 'success' : item.status === 'failed' ? 'danger' : 'primary'">
              {{ item.status }}
            </el-tag>
          </div>
          <div class="text-xs text-[#666E80]">{{ item.prompt }}</div>
          <div v-if="item.error_message" class="text-xs text-red-600 bg-red-50 p-2 rounded">
            {{ item.error_message }}（已自动退还 {{ item.refunded_credits }} 积分）
          </div>
          <video v-if="item.results?.[0]?.file_url" :src="item.results[0].file_url" controls class="w-full max-h-64 rounded-lg bg-black" />
        </div>
      </div>
    </div>

    <AssetPickerDialog v-model="pickerVisible" :max-select="2" @confirm="(l: any[]) => (refAssets = l)" />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { generationApi, modelApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'

const authStore = useAuthStore()
const pickerVisible = ref(false)
const refAssets = ref<any[]>([])
const videoModels = ref<any[]>([])
const history = ref<any[]>([])
const submitting = ref(false)

const form = reactive({
  model_id: 0,
  video_mode: 'image_to_video',
  prompt: '',
  aspect_ratio: '9:16',
  duration: 5,
  resolution: '720p',
})

const selectedModel = computed(() => videoModels.value.find((m) => m.id === form.model_id))

function generateScript() {
  form.prompt = '0-2s：缓慢环绕推近展示商品核心质感与高光细节；2-4s：柔和自然光切换展示使用场景与动态垂坠感；4-5s：定格居中构图，留出顶部营销标语展示空间。'
}

async function submitVideo() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请填写视频分镜描述')
    return
  }
  submitting.value = true
  try {
    await generationApi.video({
      ...form,
      input_asset_ids: refAssets.value.map((a) => a.id),
    })
    ElMessage.success('视频任务已提交异步队列')
    await authStore.fetchProfile()
    setTimeout(loadHistory, 1800)
  } finally {
    submitting.value = false
  }
}

async function loadHistory() {
  const res = await generationApi.history({ task_type: 'video_gen', page: 1, page_size: 10 })
  history.value = res.items || []
}

onMounted(async () => {
  videoModels.value = await modelApi.available('video_gen')
  if (videoModels.value.length) form.model_id = videoModels.value[0].id
  loadHistory()
})
</script>

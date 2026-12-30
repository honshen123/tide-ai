<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
    <!-- 左侧套图配置卡（高保真还原参考截图2：套图素材三方格 + 目标平台 + 目标市场/文案语言 + 商品卖点AI帮写 + 商品标题 + 智能/自定义配置 + 设计风格） -->
    <div class="lg:col-span-6 bg-white rounded-2xl border border-[#ECEEF4] p-6 space-y-5 shadow-[0_2px_10px_rgba(32,35,43,0.02)]">
      <!-- 1. 套图素材三方格 -->
      <div>
        <div class="flex items-center justify-between mb-3">
          <div class="flex items-center gap-1.5 text-[14.5px] font-semibold text-[#1A1D24]">
            <TideIcon name="image" :size="16" />
            <span>套图素材</span>
            <span class="text-red-500">*</span>
          </div>
          <span class="text-xs text-[#9096A5]">最多 10 张，单张不超过 30M ({{ totalAssetsCount }}/10)</span>
        </div>

        <div class="flex flex-wrap gap-3">
          <div
            v-for="slot in assetSlotTypes"
            :key="slot.key"
            class="w-[106px] h-[112px] rounded-2xl border border-dashed border-[#DDE2EE] hover:border-[#3E5BFF] bg-[#FAFBFD] hover:bg-[#F3F5FF] flex flex-col items-center justify-center gap-1.5 cursor-pointer transition relative"
            @click="openPicker(slot.key)"
          >
            <TideIcon name="plus" :size="18" class="text-[#5B6275]" />
            <span class="text-xs text-[#6D7485]">{{ slot.label }}</span>
            <span
              v-if="slotAssets[slot.key].length > 0"
              class="absolute top-1.5 right-1.5 px-1.5 py-0.5 rounded-full bg-[#3E5BFF] text-white text-[10px] font-bold"
            >
              {{ slotAssets[slot.key].length }}
            </span>
          </div>
        </div>

        <!-- 已选素材缩略预览条 -->
        <div v-if="totalAssetsCount > 0" class="flex flex-wrap gap-2 mt-3">
          <template v-for="slot in assetSlotTypes" :key="slot.key">
            <div
              v-for="(a, i) in slotAssets[slot.key]"
              :key="a.id"
              class="relative w-14 h-14 rounded-xl overflow-hidden border border-[#E5E8F0]"
            >
              <img :src="a.thumbnail_url || a.file_url" class="w-full h-full object-cover" />
              <span class="absolute bottom-0 inset-x-0 bg-black/55 text-white text-[9px] text-center">{{ slot.label }}</span>
              <button
                class="absolute top-0.5 right-0.5 w-4 h-4 rounded-full bg-black/65 text-white flex items-center justify-center"
                @click="slotAssets[slot.key].splice(i, 1)"
              >
                <TideIcon name="x" :size="10" />
              </button>
            </div>
          </template>
        </div>
      </div>

      <!-- 2. 目标平台 -->
      <div>
        <div class="text-[13.5px] font-semibold text-[#1A1D24] mb-2">目标平台</div>
        <el-select v-model="form.platform" size="large" class="w-full">
          <el-option v-for="p in platforms" :key="p" :label="p" :value="p" />
        </el-select>
      </div>

      <!-- 3. 目标市场 & 文案语言 -->
      <div class="grid grid-cols-2 gap-3">
        <div>
          <div class="text-[13.5px] font-semibold text-[#1A1D24] mb-2">目标市场</div>
          <el-select v-model="form.market" size="large" class="w-full">
            <el-option v-for="m in markets" :key="m.name" :label="`${m.name}`" :value="m.name" />
          </el-select>
        </div>
        <div>
          <div class="text-[13.5px] font-semibold text-[#1A1D24] mb-2">文案语言</div>
          <el-select v-model="form.language" size="large" class="w-full">
            <el-option v-for="l in languages" :key="l" :label="l" :value="l" />
          </el-select>
        </div>
      </div>

      <!-- 4. 商品卖点 + AI 帮写 -->
      <div>
        <div class="flex items-center justify-between mb-2">
          <div class="flex items-center gap-1.5 text-[13.5px] font-semibold text-[#1A1D24]">
            <TideIcon name="align-left" :size="15" />
            <span>商品卖点</span>
            <span class="text-red-500">*</span>
          </div>
          <button
            class="text-xs font-semibold text-[#3E5BFF] hover:underline flex items-center gap-1 disabled:opacity-50"
            :disabled="writingCopy"
            @click="aiWriteSellingPoints"
          >
            <TideIcon name="sparkles" :size="13" />
            <span>{{ writingCopy ? '生成中...' : 'AI帮写' }}</span>
          </button>
        </div>
        <textarea
          v-model="form.selling_points"
          rows="6"
          :placeholder="sellingPointsPlaceholder"
          class="w-full rounded-2xl border border-[#E5E8F0] focus:border-[#3E5BFF] outline-none p-3.5 text-[13.5px] leading-relaxed text-[#20232B] placeholder:text-[#A3AAB9] resize-none transition"
        />
      </div>

      <!-- 5. 商品标题勾选 -->
      <div class="space-y-2">
        <el-checkbox v-model="form.generate_title">
          <span class="text-[13.5px] font-semibold text-[#1A1D24]">商品标题</span>
        </el-checkbox>
        <el-input
          v-if="form.generate_title"
          v-model="generatedTitle"
          placeholder="输入或点击上方 AI帮写 自动生成高搜索权重电商标题"
        />
      </div>

      <!-- 6. 套图结构配置：智能配置 / 自定义配置 -->
      <div class="space-y-3">
        <div class="text-[13.5px] font-semibold text-[#1A1D24]">套图结构配置</div>
        <div class="grid grid-cols-2 p-1 rounded-xl bg-[#EFF1F6]">
          <button
            class="py-2 rounded-lg text-[13px] font-semibold transition"
            :class="configMode === 'smart' ? 'bg-white text-[#1A1D24] shadow-2xs' : 'text-[#6D7485]'"
            @click="configMode = 'smart'"
          >
            智能配置
          </button>
          <button
            class="py-2 rounded-lg text-[13px] font-semibold transition"
            :class="configMode === 'custom' ? 'bg-white text-[#1A1D24] shadow-2xs' : 'text-[#6D7485]'"
            @click="configMode = 'custom'"
          >
            自定义配置
          </button>
        </div>

        <div v-if="configMode === 'smart'" class="p-3 rounded-xl bg-[#F8F9FC] text-xs text-[#6D7485]">
          AI 将自动结合 {{ form.platform }} · {{ form.market }} 消费习惯生成 5 张标准套图（主图、卖点图、场景图、模特图、促销图）。
        </div>
        <div v-else class="space-y-2">
          <div class="text-[11px] text-[#9096A5]">提示：按住左侧拖拽手柄可调整套图输出顺序</div>
          <div
            v-for="(slot, idx) in customSlots"
            :key="idx"
            draggable="true"
            class="p-2.5 rounded-xl border border-[#E8EAF0] bg-[#FAFBFD] space-y-1.5 cursor-move transition"
            :class="dragIndex === idx ? 'opacity-50 border-[#3E5BFF]' : ''"
            @dragstart="dragIndex = idx"
            @dragover.prevent
            @drop="onDropSlot(idx)"
            @dragend="dragIndex = null"
          >
            <div class="flex items-center justify-between gap-2">
              <div class="flex items-center gap-2">
                <span class="text-[#9096A5] select-none cursor-grab inline-flex items-center">
                  <TideIcon name="grip" :size="14" />
                </span>
                <span class="text-xs font-bold text-[#3E5BFF]">#{{ idx + 1 }}</span>
                <el-select v-model="slot.slot_type" size="small" style="width: 112px">
                  <el-option label="主图" value="main" />
                  <el-option label="卖点图" value="selling_point" />
                  <el-option label="场景图" value="scene" />
                  <el-option label="模特图" value="model" />
                  <el-option label="功能展示图" value="feature" />
                  <el-option label="促销图" value="promo" />
                </el-select>
                <el-input v-model="slot.slot_label" size="small" style="width: 115px" />
              </div>
              <el-button text type="danger" size="small" :disabled="customSlots.length <= 1" @click="customSlots.splice(idx, 1)">删除</el-button>
            </div>
            <el-input v-model="slot.prompt" size="small" placeholder="独立提示词（留空自动组合卖点）" />
          </div>
          <el-button size="small" plain class="w-full" @click="addCustomSlot">+ 新增套图槽位</el-button>
        </div>
      </div>

      <!-- 7. 设计风格 + AI推荐配色 -->
      <div class="space-y-2.5">
        <div class="flex items-center justify-between">
          <span class="inline-flex items-center gap-1.5 text-[13.5px] font-semibold text-[#1A1D24]">
            <TideIcon name="palette" :size="15" />
            <span>设计风格</span>
          </span>
          <el-checkbox v-model="aiAutoColor" size="small">AI推荐配色</el-checkbox>
        </div>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="st in styles"
            :key="st"
            class="px-3 py-1.5 rounded-xl border text-xs transition"
            :class="form.style === st ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-semibold' : 'border-[#E5E8F0] text-[#5B6275]'"
            @click="form.style = st"
          >
            {{ st }}
          </button>
        </div>
      </div>

      <!-- 模型与提交 -->
      <div class="grid grid-cols-3 gap-2 pt-1">
        <el-select v-model="form.model_id" placeholder="选择模型" @change="refreshEstimate">
          <el-option v-for="m in models" :key="m.id" :label="m.display_name" :value="m.id" />
        </el-select>
        <el-select v-model="form.resolution" @change="refreshEstimate">
          <el-option label="1K" value="1K" />
          <el-option label="2K" value="2K" />
          <el-option label="4K" value="4K" />
        </el-select>
        <el-select v-model="form.aspect_ratio">
          <el-option v-for="ar in ['1:1', '3:4', '4:3', '9:16', '16:9']" :key="ar" :label="ar" :value="ar" />
        </el-select>
      </div>

      <div v-if="estimateError" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800">
        {{ estimateError }}
      </div>

      <button
        class="w-full h-12 rounded-xl text-[14.5px] font-semibold flex items-center justify-center gap-2 transition"
        :class="
          form.selling_points.trim() && !submitting && !estimating && (estimateCredits ?? 0) > 0
            ? 'bg-[#3E5BFF] text-white hover:bg-[#314CE0] shadow-[0_4px_14px_rgba(62,91,255,0.28)] cursor-pointer'
            : 'bg-[#ECEEF4] text-[#9AA1B2] cursor-not-allowed'
        "
        :disabled="!form.selling_points.trim() || submitting || estimating || !((estimateCredits ?? 0) > 0)"
        @click="submitProductSet"
      >
        <span>{{ submitting ? '正在生成套图...' : estimating ? '正在计算积分...' : `生成商品套图（${currentSlotCount} 张）` }}</span>
        <span class="inline-flex items-center gap-1 text-xs opacity-90">
          <TideIcon name="bolt" :size="13" />
          <span>{{ estimating ? '估价中' : (estimateCredits ?? 0) > 0 ? `${estimateCredits} 积分` : '待估价' }}</span>
        </span>
      </button>
    </div>

    <!-- 右侧套图结果画布 -->
    <div class="lg:col-span-6 bg-white rounded-2xl border border-[#ECEEF4] p-6 min-h-[600px] flex flex-col">
      <div class="flex items-center justify-between mb-4">
        <h3 class="text-[15px] font-semibold text-[#1A1D24]">商品套图生成结果</h3>
        <div v-if="activeTask" class="flex items-center gap-2">
          <el-button v-if="(activeTask.results?.length || 0) >= 2" size="small" plain @click="compareVisible = true">
            多图对比
          </el-button>
          <el-button v-if="activeTask.results?.length" size="small" type="primary" @click="downloadZip(activeTask.task_no)">
            整套 ZIP 下载
          </el-button>
          <el-button v-if="['failed', 'partial_success'].includes(activeTask.status)" size="small" type="warning" plain @click="retryTask">
            重试失败图片
          </el-button>
        </div>
      </div>

      <div v-if="activeTask" class="space-y-4">
        <el-progress
          v-if="['queued', 'processing'].includes(activeTask.status)"
          :percentage="activeTask.progress || 10"
          :format="() => `${activeTask.completed_count}/${activeTask.total_count}`"
        />
        <el-alert
          v-if="activeTask.error_message"
          type="warning"
          show-icon
          :closable="false"
          :title="activeTask.error_message"
          :description="`已退还失败子任务积分：${activeTask.refunded_credits}`"
        />
        <el-alert
          v-if="activeTask.status === 'succeeded' && !(activeTask.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次套图任务暂未获取到可预览的生成图片，请稍后刷新或重新生成。"
        />
        <div v-if="activeTask.results?.length" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div v-for="(r, idx) in activeTask.results" :key="r.id" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white">
            <el-image
              :src="r.preview_url || r.file_url"
              :preview-src-list="activeTask.results.map((x: any) => x.file_url)"
              :initial-index="Number(idx)"
              preview-teleported
              fit="cover"
              class="w-full h-48"
            />
            <div class="p-2.5 flex flex-wrap items-center justify-between text-xs gap-x-2 gap-y-1">
              <span class="font-medium min-w-0 flex-1 truncate" :title="r.slot_label">{{ r.slot_label }}</span>
              <div class="flex items-center gap-2 shrink-0 whitespace-nowrap">
                <button class="text-amber-600 hover:underline" @click="regenSingle(r)">单张重绘</button>
                <a :href="r.file_url" target="_blank" download class="text-[#3E5BFF] font-medium hover:underline">下载</a>
              </div>
            </div>
          </div>
        </div>
      </div>

      <el-empty v-else description="上传商品/场景/角色图并填写卖点，一键产出高转化电商套图" class="my-auto" />
    </div>

    <el-dialog v-model="compareVisible" title="套图多图并排对比" width="880px">
      <div class="grid grid-cols-2 md:grid-cols-3 gap-4 max-h-[65vh] overflow-y-auto">
        <div v-for="r in activeTask?.results || []" :key="r.id" class="rounded-xl border overflow-hidden">
          <img :src="r.preview_url || r.file_url" class="w-full h-64 object-contain bg-[#F5F6F9]" />
          <div class="p-2 text-xs text-center font-medium">{{ r.slot_label }} ({{ r.width }}×{{ r.height }})</div>
        </div>
      </div>
    </el-dialog>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="onPickAssets" />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { creditApi, generationApi, taskApi } from '@/api'
import { openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import TideIcon from '@/components/TideIcon.vue'

const props = defineProps<{ models: any[] }>()
const authStore = useAuthStore()

const platforms = ['TikTok Shop', '淘宝', '天猫', '拼多多', '京东', '抖音', 'Shopee', 'Lazada', '自定义']
const markets = [
  { name: '印尼', code: 'ID' },
  { name: '中国', code: 'CN' },
  { name: '泰国', code: 'TH' },
  { name: '越南', code: 'VN' },
  { name: '马来西亚', code: 'MY' },
  { name: '菲律宾', code: 'PH' },
  { name: '新加坡', code: 'SG' },
  { name: '美国', code: 'US' },
]
const languages = ['中文', '英文', '印尼语', '泰语', '越南语', '马来语']
const styles = ['极简商务', '高级轻奢', '电商促销', '科技未来', 'ins 风', '日系清新', '欧美时尚', '生活场景']
const assetSlotTypes = [
  { key: 'product', label: '商品图' },
  { key: 'scene', label: '场景图' },
  { key: 'character', label: '角色图' },
] as const

const sellingPointsPlaceholder =
  '建议包含以下信息生成更精准：\n1.产品名称\n2.核心卖点\n3.适用人群\n4.期望场景\n5.具体参数'

const slotAssets = reactive<Record<string, any[]>>({ product: [], scene: [], character: [] })
const activePickerSlot = ref<string>('product')
const pickerVisible = ref(false)
const configMode = ref<'smart' | 'custom'>('smart')
const aiAutoColor = ref(true)
const writingCopy = ref(false)
const submitting = ref(false)
const generatedTitle = ref('')
const estimateCredits = ref<number | null>(null)
const estimating = ref(false)
const estimateError = ref('')
let estimateSeq = 0
const activeTask = ref<any>(null)
const dragIndex = ref<number | null>(null)
const compareVisible = ref(false)
let timer: any = null

const prefKey = `tide_ps_pref_${authStore.tenant?.id || 'default'}`
const savedPref = (() => {
  try {
    return JSON.parse(localStorage.getItem(prefKey) || '{}') || {}
  } catch {
    return {}
  }
})()

const form = reactive({
  model_id: undefined as number | undefined,
  platform: String(savedPref.platform || '淘宝'),
  market: String(savedPref.market || '中国'),
  language: String(savedPref.language || '中文'),
  selling_points: '',
  generate_title: false,
  style: String(savedPref.style || '高级轻奢'),
  resolution: String(savedPref.resolution || '1K'),
  aspect_ratio: String(savedPref.aspect_ratio || '3:4'),
})

watch(
  () => [form.platform, form.market, form.language, form.style, form.resolution, form.aspect_ratio],
  () => {
    try {
      localStorage.setItem(
        prefKey,
        JSON.stringify({
          platform: form.platform,
          market: form.market,
          language: form.language,
          style: form.style,
          resolution: form.resolution,
          aspect_ratio: form.aspect_ratio,
        })
      )
    } catch {
      // ignore storage quota errors
    }
  }
)

const customSlots = ref([
  { slot_type: 'main', slot_label: '主图', prompt: '' },
  { slot_type: 'selling_point', slot_label: '卖点图', prompt: '' },
  { slot_type: 'scene', slot_label: '场景图', prompt: '' },
  { slot_type: 'model', slot_label: '模特图', prompt: '' },
  { slot_type: 'promo', slot_label: '促销图', prompt: '' },
])

const totalAssetsCount = computed(() => slotAssets.product.length + slotAssets.scene.length + slotAssets.character.length)
const currentSlotCount = computed(() => (configMode.value === 'smart' ? 5 : customSlots.value.length))

watch(
  () => [props.models, currentSlotCount.value, form.model_id, form.resolution],
  () => {
    if (props.models?.length && !form.model_id) form.model_id = props.models[0].id
    refreshEstimate()
  },
  { immediate: true }
)

async function refreshEstimate() {
  const seq = ++estimateSeq
  if (!form.model_id) {
    estimating.value = false
    estimateCredits.value = null
    estimateError.value = ''
    return
  }
  estimating.value = true
  estimateError.value = ''
  estimateCredits.value = null
  try {
    const est = await creditApi.estimate({
      model_id: form.model_id,
      task_type: 'product_set',
      resolution: form.resolution,
      quantity: currentSlotCount.value,
    })
    if (seq !== estimateSeq) return
    if (est && Number(est.total_credits) > 0) {
      estimateCredits.value = Number(est.total_credits)
    } else {
      estimateCredits.value = null
      estimateError.value = '暂无法获取最新积分报价，请稍后重试'
    }
  } catch {
    if (seq !== estimateSeq) return
    estimateCredits.value = null
    estimateError.value = '暂无法获取最新积分报价，请稍后重试'
  } finally {
    if (seq === estimateSeq) estimating.value = false
  }
}

function openPicker(key: string) {
  activePickerSlot.value = key
  pickerVisible.value = true
}

function onPickAssets(list: any[]) {
  for (const a of list) {
    if (totalAssetsCount.value >= 10) {
      ElMessage.warning('套图素材最多 10 张')
      break
    }
    if (!slotAssets[activePickerSlot.value].some((x) => x.id === a.id)) {
      slotAssets[activePickerSlot.value].push(a)
    }
  }
}

function addCustomSlot() {
  customSlots.value.push({ slot_type: 'feature', slot_label: `扩展图_${customSlots.value.length + 1}`, prompt: '' })
}

function onDropSlot(targetIdx: number) {
  if (dragIndex.value === null || dragIndex.value === targetIdx) return
  const moved = customSlots.value.splice(dragIndex.value, 1)[0]
  customSlots.value.splice(targetIdx, 0, moved)
  dragIndex.value = null
}

async function regenSingle(resItem: any) {
  if (!activeTask.value || !resItem.subtask_id) return
  const refCount = Array.isArray(activeTask.value.input_assets) ? activeTask.value.input_assets.length : 0
  if (refCount > 4) {
    try {
      await ElMessageBox.confirm(
        `原套图包含 ${refCount} 张参考图，单张重绘最多支持 4 张。继续提交将优先保留商品主体图并自动裁剪其余参考图，是否确认提交？`,
        '确认参考图数量变更',
        { confirmButtonText: '确认提交', cancelButtonText: '取消', type: 'warning' }
      )
    } catch {
      return
    }
  }
  const res = await taskApi.regenerateSubtask(activeTask.value.task_no, resItem.subtask_id)
  if (Number(res?.trimmed_ref_count || 0) > 0) {
    ElMessage.warning(`已提交单张重绘任务 ${res.task.task_no}（已优先保留商品主体图）`)
  } else {
    ElMessage.success(`已提交单张重新生成任务 ${res.task.task_no}`)
  }
  await authStore.fetchProfile()
}

async function aiWriteSellingPoints() {
  writingCopy.value = true
  try {
    const firstLine = form.selling_points.split('\n')[0]?.trim() || '跨境热销时尚商品'
    const res = await generationApi.assist({
      action: 'write_selling_points',
      product_name: firstLine,
      platform: form.platform,
      market: form.market,
      language: form.language,
    })
    if (res.title) {
      generatedTitle.value = res.title
      form.generate_title = true
    }
    if (Array.isArray(res.selling_points)) {
      form.selling_points = res.selling_points.map((s: string, i: number) => `${i + 1}.${s}`).join('\n')
    }
    ElMessage.success('AI 帮写完成')
  } finally {
    writingCopy.value = false
  }
}

async function submitProductSet() {
  if (!form.selling_points.trim() || estimating.value || !((estimateCredits.value ?? 0) > 0)) return
  submitting.value = true
  try {
    const allIds = [...slotAssets.product, ...slotAssets.scene, ...slotAssets.character].map((a) => a.id)
    const masterPrompt = `${form.selling_points}${aiAutoColor.value ? '，AI智能协调高级商业配色' : ''}`
    const slotsPayload =
      configMode.value === 'custom'
        ? customSlots.value.map((s) => ({
            ...s,
            prompt: s.prompt.trim() || `${masterPrompt}。${s.slot_label}，${form.style}风格，适配${form.platform} ${form.market}市场`,
          }))
        : []

    const res = await generationApi.productSet({
      model_id: form.model_id,
      title: `[商品套图] ${generatedTitle.value || form.selling_points.slice(0, 24)} (${form.platform}-${form.market})`,
      prompt: masterPrompt,
      input_asset_ids: allIds,
      platform: form.platform,
      market: form.market,
      language: form.language,
      style: form.style,
      resolution: form.resolution,
      aspect_ratio: form.aspect_ratio,
      slots: slotsPayload,
    })
    activeTask.value = res.task
    ElMessage.success(`套图任务 ${res.task.task_no} 已入队！`)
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

async function retryTask() {
  if (!activeTask.value) return
  activeTask.value = await taskApi.retry(activeTask.value.task_no)
  pollTask(activeTask.value.task_no)
}

function downloadZip(taskNo: string) {
  openSignedTaskZip(taskNo)
}

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

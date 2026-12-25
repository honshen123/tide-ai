<template>
  <div class="space-y-3.5">
    <!-- 顶部范围切换 + 搜索 + 存为我的模版 -->
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div class="flex items-center gap-1 bg-[#F4F6FA] p-1 rounded-xl text-xs">
        <button
          v-for="tab in scopeTabs"
          :key="tab.value"
          type="button"
          class="px-2.5 py-1 rounded-lg transition"
          :class="
            scope === tab.value
              ? 'bg-white text-[#1A1D24] font-semibold shadow-2xs'
              : 'text-[#6D7485] hover:text-[#1A1D24]'
          "
          @click="onScopeChange(tab.value)"
        >
          {{ tab.label }}
        </button>
      </div>

      <div class="flex items-center gap-2">
        <el-button size="small" type="primary" plain @click="openSaveModal(null)">
          存为模版
        </el-button>
      </div>
    </div>

    <!-- 搜索 + 平台筛选 -->
    <div class="flex flex-wrap items-center gap-2">
      <el-input
        v-model="keyword"
        size="small"
        clearable
        placeholder="搜索模版标题、风格或适用场景"
        class="flex-1 min-w-[160px]"
      />
      <el-select v-model="selectedPlatform" size="small" clearable placeholder="全部平台" style="width: 118px">
        <el-option v-for="p in platformOptions" :key="p" :label="p" :value="p" />
      </el-select>
    </div>

    <!-- 风格筛选胶囊 -->
    <div v-if="styleTags.length > 1" class="flex flex-wrap gap-1.5">
      <button
        type="button"
        class="px-2.5 py-1 rounded-full text-[11.5px] border transition"
        :class="
          selectedStyle === ''
            ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-medium'
            : 'border-[#E5E8F0] bg-white text-[#5B6275] hover:border-[#3E5BFF]/50'
        "
        @click="selectedStyle = ''"
      >
        全部风格 ({{ filteredList.length }})
      </button>
      <button
        v-for="tag in styleTags"
        :key="tag"
        type="button"
        class="px-2.5 py-1 rounded-full text-[11.5px] border transition"
        :class="
          selectedStyle === tag
            ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-medium'
            : 'border-[#E5E8F0] bg-white text-[#5B6275] hover:border-[#3E5BFF]/50'
        "
        @click="selectedStyle = tag"
      >
        {{ tag }}
      </button>
    </div>

    <!-- 模版卡片列表 -->
    <div v-loading="loading" class="min-h-[160px]">
      <el-empty
        v-if="!loading && pagedTemplates.length === 0"
        :description="scope === 'mine' ? '还没有自定义模版，点击右上角「存为模版」保存常用提示词' : scope === 'favorites' ? '暂无收藏模版，点击卡片右上角星标即可收藏' : '暂无匹配的模版'"
        :image-size="64"
      />

      <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div
          v-for="tpl in pagedTemplates"
          :key="tpl.id"
          class="group rounded-2xl border border-[#ECEEF4] hover:border-[#3E5BFF] bg-white overflow-hidden cursor-pointer transition flex flex-col justify-between shadow-[0_1px_3px_rgba(16,24,40,0.03)]"
          @click="handleApply(tpl)"
        >
          <div>
            <!-- 顶部视觉封面区 -->
            <div class="relative h-28 overflow-hidden" :class="tpl.cover_url ? 'bg-[#F2F4F8]' : coverGradient(tpl.style_tag)">
              <img
                v-if="tpl.cover_url && !brokenCovers[tpl.id]"
                :src="tpl.cover_url"
                :alt="tpl.title"
                class="w-full h-full object-cover group-hover:scale-[1.03] transition duration-300"
                @error="brokenCovers[tpl.id] = true"
              />
              <div v-else class="w-full h-full p-3.5 flex flex-col justify-between">
                <div class="flex items-center gap-1.5">
                  <span class="px-2 py-0.5 rounded-full bg-white/85 text-[10.5px] font-medium text-[#20232B]">
                    {{ tpl.style_tag || (category === 'video' ? '视频脚本' : '商业视觉') }}
                  </span>
                  <span v-if="tpl.default_params?.aspect_ratio" class="px-2 py-0.5 rounded-full bg-black/25 text-[10.5px] text-white">
                    {{ tpl.default_params.aspect_ratio }}
                  </span>
                </div>
                <div class="text-xs font-semibold text-white/95 line-clamp-1 drop-shadow-xs">
                  {{ tpl.description || tpl.title }}
                </div>
              </div>

              <!-- 顶部角标：我的/精选 + 收藏按钮 -->
              <div class="absolute top-2 left-2 flex items-center gap-1">
                <span
                  v-if="tpl.is_mine"
                  class="px-2 py-0.5 rounded-full bg-[#3E5BFF] text-white text-[10px] font-medium shadow-xs"
                >
                  我的
                </span>
                <span
                  v-else-if="tpl.style_tag && tpl.cover_url && !brokenCovers[tpl.id]"
                  class="px-2 py-0.5 rounded-full bg-black/55 backdrop-blur-xs text-white text-[10px] font-medium"
                >
                  {{ tpl.style_tag }}
                </span>
              </div>

              <button
                type="button"
                class="absolute top-2 right-2 w-7 h-7 rounded-full flex items-center justify-center transition shadow-xs"
                :class="tpl.is_favorited ? 'bg-amber-400 text-white' : 'bg-white/90 text-[#6D7485] hover:text-amber-500'"
                :title="tpl.is_favorited ? '取消收藏' : '收藏模版'"
                @click.stop="toggleFavorite(tpl)"
              >
                <el-icon :size="14">
                  <StarFilled v-if="tpl.is_favorited" />
                  <Star v-else />
                </el-icon>
              </button>

              <!-- 底部规格角标（视频/比例） -->
              <div
                v-if="tpl.cover_url && !brokenCovers[tpl.id] && (tpl.default_params?.aspect_ratio || tpl.default_params?.duration)"
                class="absolute bottom-2 left-2 flex items-center gap-1"
              >
                <span v-if="tpl.default_params?.aspect_ratio" class="px-1.5 py-0.5 rounded bg-black/55 text-white text-[10px]">
                  {{ tpl.default_params.aspect_ratio }}
                </span>
                <span v-if="tpl.default_params?.duration" class="px-1.5 py-0.5 rounded bg-black/55 text-white text-[10px]">
                  {{ tpl.default_params.duration }}s
                </span>
                <span v-if="tpl.default_params?.with_audio" class="px-1.5 py-0.5 rounded bg-emerald-600/85 text-white text-[10px]">
                  含音效
                </span>
              </div>

              <!-- 悬浮一键同款提示 -->
              <div class="pointer-events-none absolute inset-0 bg-[#0F172A]/0 group-hover:bg-[#0F172A]/18 transition flex items-center justify-center">
                <span class="opacity-0 translate-y-1 group-hover:opacity-100 group-hover:translate-y-0 transition px-3 py-1 rounded-full bg-white/95 text-[#3E5BFF] text-[11px] font-semibold shadow-sm">
                  一键同款
                </span>
              </div>
            </div>

            <!-- 卡片正文 -->
            <div class="p-3.5 space-y-2">
              <div class="flex items-start justify-between gap-2">
                <div class="font-semibold text-[13.5px] text-[#1A1D24] leading-snug line-clamp-1">
                  {{ tpl.title }}
                </div>
                <span v-if="tpl.platform_tag" class="text-[10.5px] px-1.5 py-0.5 rounded bg-[#F4F6FA] text-[#5B6275] shrink-0">
                  {{ tpl.platform_tag }}
                </span>
              </div>

              <p class="text-xs text-[#6D7485] line-clamp-2 leading-relaxed">
                {{ tpl.prompt_content }}
              </p>

              <!-- 视频分镜节奏标签 -->
              <div v-if="category === 'video' && Array.isArray(tpl.default_params?.shots) && tpl.default_params.shots.length" class="flex flex-wrap gap-1 pt-0.5">
                <span
                  v-for="(shot, i) in tpl.default_params.shots.slice(0, 3)"
                  :key="i"
                  class="px-1.5 py-0.5 rounded bg-[#F5F7FF] text-[#3E5BFF] text-[10px]"
                >
                  {{ shot }}
                </span>
              </div>
            </div>
          </div>

          <!-- 卡片底栏 -->
          <div class="px-3.5 py-2.5 border-t border-[#F2F4F8] bg-[#FAFBFD] flex items-center justify-between text-[11px]">
            <span class="text-[#9096A5]">引用 {{ tpl.usage_count || 0 }} 次</span>
            <div class="flex items-center gap-2">
              <template v-if="tpl.is_mine">
                <button type="button" class="text-[#5B6275] hover:text-[#3E5BFF]" @click.stop="openSaveModal(tpl)">编辑</button>
                <button type="button" class="text-[#5B6275] hover:text-red-500" @click.stop="removeTemplate(tpl)">删除</button>
              </template>
              <span class="inline-flex items-center gap-1 text-[#3E5BFF] font-medium">
                <span>套用</span>
                <TideIcon name="arrow-right" :size="11" />
              </span>
            </div>
          </div>
        </div>
      </div>

      <div v-if="filteredList.length > pageSize" class="flex justify-end pt-3">
        <el-pagination
          v-model:current-page="page"
          :page-size="pageSize"
          :total="filteredList.length"
          layout="total, prev, pager, next"
          small
        />
      </div>
    </div>

    <!-- 保存 / 编辑我的私有模版弹窗 -->
    <el-dialog v-model="saveDialog" :title="saveForm.id ? '编辑我的模版' : '保存为我的模版'" width="520px">
      <el-form :model="saveForm" label-position="top">
        <el-form-item label="模版名称 *">
          <el-input v-model="saveForm.title" placeholder="例如：夏季连衣裙韩系街拍主图" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="风格分类">
            <el-input v-model="saveForm.style_tag" :placeholder="category === 'video' ? '如：爆款带货、口播开箱' : '如：奶油居家风、极简棚拍'" />
          </el-form-item>
          <el-form-item label="适用平台">
            <el-select v-model="saveForm.platform_tag" clearable class="w-full" placeholder="选填">
              <el-option v-for="p in platformOptions" :key="p" :label="p" :value="p" />
            </el-select>
          </el-form-item>
        </div>
        <el-form-item label="提示词 / 脚本内容 *（支持 {{商品名称}} 等变量占位符）">
          <el-input v-model="saveForm.prompt_content" type="textarea" :rows="4" placeholder="输入可复用的提示词或视频分镜脚本" />
        </el-form-item>
        <el-form-item label="一句话说明（选填）">
          <el-input v-model="saveForm.description" placeholder="说明适用商品或拍摄特点" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="saveDialog = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="submitSaveTemplate">保存模版</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Star, StarFilled } from '@element-plus/icons-vue'
import { generationApi } from '@/api'
import TideIcon from '@/components/TideIcon.vue'

const props = defineProps<{
  category: 'image_gen' | 'video'
  currentPrompt?: string
  currentParams?: Record<string, any>
}>()

const emit = defineEmits<{
  (e: 'apply', tpl: any): void
}>()

const scopeTabs = [
  { label: '全部', value: 'all' },
  { label: '官方精选', value: 'official' },
  { label: '我的模版', value: 'mine' },
  { label: '我的收藏', value: 'favorites' },
]

const platformOptions = ['天猫', '淘宝', '抖音', '京东', 'TikTok Shop', 'Shopee', 'Lazada']

const scope = ref('all')
const keyword = ref('')
const selectedPlatform = ref('')
const selectedStyle = ref('')
const page = ref(1)
const pageSize = 6
const loading = ref(false)
const list = ref<any[]>([])
const brokenCovers = reactive<Record<number, boolean>>({})

const saveDialog = ref(false)
const saving = ref(false)
const saveForm = reactive({
  id: 0,
  title: '',
  style_tag: '',
  platform_tag: '',
  description: '',
  prompt_content: '',
})

const styleTags = computed(() => {
  const set = new Set<string>()
  for (const item of list.value) {
    const t = String(item.style_tag || '').trim()
    if (t) set.add(t)
  }
  return Array.from(set)
})

const filteredList = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  return list.value.filter((item) => {
    if (selectedStyle.value && String(item.style_tag || '').trim() !== selectedStyle.value) return false
    if (selectedPlatform.value && String(item.platform_tag || '').trim() !== selectedPlatform.value) return false
    if (kw) {
      const hay = `${item.title || ''} ${item.description || ''} ${item.prompt_content || ''} ${item.style_tag || ''} ${item.platform_tag || ''}`.toLowerCase()
      if (!hay.includes(kw)) return false
    }
    return true
  })
})

const pagedTemplates = computed(() => {
  const start = (page.value - 1) * pageSize
  return filteredList.value.slice(start, start + pageSize)
})

watch([keyword, selectedPlatform, selectedStyle], () => {
  page.value = 1
})

function coverGradient(styleTag?: string): string {
  const tag = String(styleTag || '')
  if (tag.includes('暗调') || tag.includes('黑金') || tag.includes('科技')) {
    return 'bg-gradient-to-br from-[#161E31] via-[#263352] to-[#3E5BFF]'
  }
  if (tag.includes('美食') || tag.includes('暖调') || tag.includes('户外')) {
    return 'bg-gradient-to-br from-[#9A3412] via-[#EA580C] to-[#F59E0B]'
  }
  if (tag.includes('水光') || tag.includes('清透') || tag.includes('治愈')) {
    return 'bg-gradient-to-br from-[#0284C7] via-[#38BDF8] to-[#818CF8]'
  }
  if (tag.includes('国潮') || tag.includes('中式')) {
    return 'bg-gradient-to-br from-[#134E4A] via-[#0F766E] to-[#B45309]'
  }
  return 'bg-gradient-to-br from-[#3E5BFF] via-[#5C72FF] to-[#818CF8]'
}

async function loadTemplates() {
  loading.value = true
  try {
    list.value = await generationApi.templates(props.category, { scope: scope.value })
    page.value = 1
  } finally {
    loading.value = false
  }
}

function onScopeChange(nextScope: string) {
  scope.value = nextScope
  selectedStyle.value = ''
  loadTemplates()
}

async function handleApply(tpl: any) {
  emit('apply', tpl)
  try {
    await generationApi.recordTemplateUse(Number(tpl.id))
    tpl.usage_count = Number(tpl.usage_count || 0) + 1
  } catch {
    // 忽略统计异常
  }
}

async function toggleFavorite(tpl: any) {
  const res = await generationApi.toggleTemplateFavorite(Number(tpl.id))
  tpl.is_favorited = Boolean(res?.is_favorited)
  ElMessage.success(tpl.is_favorited ? '已收藏模版' : '已取消收藏')
  if (scope.value === 'favorites' && !tpl.is_favorited) {
    list.value = list.value.filter((x) => x.id !== tpl.id)
  }
}

function openSaveModal(tpl: any | null) {
  if (tpl) {
    saveForm.id = Number(tpl.id)
    saveForm.title = String(tpl.title || '')
    saveForm.style_tag = String(tpl.style_tag || '')
    saveForm.platform_tag = String(tpl.platform_tag || '')
    saveForm.description = String(tpl.description || '')
    saveForm.prompt_content = String(tpl.prompt_content || '')
  } else {
    saveForm.id = 0
    saveForm.title = ''
    saveForm.style_tag = props.category === 'video' ? '爆款带货' : '我的模版'
    saveForm.platform_tag = ''
    saveForm.description = ''
    saveForm.prompt_content = String(props.currentPrompt || '').trim()
  }
  saveDialog.value = true
}

async function submitSaveTemplate() {
  if (!saveForm.title.trim()) {
    ElMessage.warning('请填写模版名称')
    return
  }
  if (!saveForm.prompt_content.trim()) {
    ElMessage.warning('请填写提示词或脚本内容')
    return
  }
  saving.value = true
  try {
    const payload = {
      category: props.category,
      title: saveForm.title.trim(),
      style_tag: saveForm.style_tag.trim() || '我的模版',
      platform_tag: saveForm.platform_tag,
      description: saveForm.description.trim(),
      prompt_content: saveForm.prompt_content.trim(),
      default_params: props.currentParams || {},
    }
    if (saveForm.id > 0) {
      await generationApi.updateTemplate(saveForm.id, payload)
      ElMessage.success('模版已更新')
    } else {
      await generationApi.createTemplate(payload)
      ElMessage.success('已保存至我的模版')
    }
    saveDialog.value = false
    await loadTemplates()
  } finally {
    saving.value = false
  }
}

async function removeTemplate(tpl: any) {
  await ElMessageBox.confirm(`确认删除私有模版「${tpl.title}」？`, '删除确认', { type: 'warning' })
  await generationApi.deleteTemplate(Number(tpl.id))
  ElMessage.success('模版已删除')
  await loadTemplates()
}

defineExpose({ openSaveModal, loadTemplates })

onMounted(loadTemplates)
</script>

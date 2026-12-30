<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
    <!-- 左侧主创作卡片（高保真还原参考截图1：商品素材上传区 + 提示词描述 + 模型与1K·1:1·1双胶囊 + 生成图片积分按钮） -->
    <div class="lg:col-span-6 space-y-5">
      <div class="bg-white rounded-2xl border border-[#ECEEF4] p-6 space-y-5 shadow-[0_2px_10px_rgba(32,35,43,0.02)]">
        <!-- 1. 商品素材 -->
        <div>
          <div class="flex items-center justify-between mb-3">
            <div class="flex items-center gap-2 text-[14.5px] font-semibold text-[#1A1D24]">
              <TideIcon name="image" :size="16" />
              <span>商品素材</span>
            </div>
            <span v-if="refAssets.length > 0" class="text-xs text-[#9096A5]">{{ refAssets.length }} / 4</span>
          </div>

          <div
            class="rounded-2xl border border-dashed border-[#DDE2EE] bg-[#F8F9FC] py-7 px-4 text-center transition"
            :class="{ '!border-[#3E5BFF] !bg-[#F2F5FF]': dragging }"
            @dragover.prevent="dragging = true"
            @dragleave.prevent="dragging = false"
            @drop.prevent="onDrop"
          >
            <input ref="fileInput" type="file" accept=".png,.jpg,.jpeg,.webp" multiple class="hidden" @change="onFileChange" />
            <div class="flex justify-center mb-2 text-[#20232B]">
              <TideIcon name="upload-cloud" :size="30" :stroke-width="1.6" />
            </div>
            <div class="text-xs text-[#8C93A4] mb-4">图片最多 4 张，单张不超过 30M</div>
            <div class="flex items-center justify-center gap-3">
              <button
                class="px-4 py-2 rounded-xl bg-white border border-[#E5E8F0] hover:border-[#3E5BFF] text-xs font-medium text-[#20232B] shadow-2xs transition"
                @click="fileInput?.click()"
              >
                本地上传
              </button>
              <button
                class="px-4 py-2 rounded-xl bg-white border border-[#E5E8F0] hover:border-[#3E5BFF] text-xs font-medium text-[#20232B] shadow-2xs transition flex items-center gap-1.5"
                @click="pickerVisible = true"
              >
                <TideIcon name="folder-open" :size="14" />
                <span>从资产库选择</span>
              </button>
            </div>
          </div>

          <div v-if="refAssets.length > 0" class="grid grid-cols-4 gap-2.5 mt-3">
            <div v-for="(asset, idx) in refAssets" :key="asset.id" class="relative group rounded-xl overflow-hidden border border-[#E8EAF0]">
              <img :src="asset.thumbnail_url || asset.file_url" class="w-full h-20 object-cover" />
              <div class="absolute inset-0 bg-black/50 opacity-0 group-hover:opacity-100 transition flex items-center justify-center gap-1">
                <button class="text-[11px] text-white bg-[#3E5BFF] px-1.5 py-0.5 rounded" @click.stop="insertMention(asset)">@引用</button>
                <button class="text-[11px] text-white bg-red-500 px-1.5 py-0.5 rounded" @click.stop="refAssets.splice(idx, 1)">删</button>
              </div>
            </div>
          </div>
        </div>

        <!-- 2. 提示词描述 -->
        <div>
          <div class="flex items-center justify-between mb-2.5">
            <div class="flex items-center gap-2 text-[14.5px] font-semibold text-[#1A1D24]">
              <TideIcon name="align-left" :size="16" />
              <span>提示词描述</span>
              <span class="text-red-500">*</span>
            </div>
            <button
              class="text-xs font-medium text-[#3E5BFF] hover:underline flex items-center gap-1 disabled:opacity-50"
              :disabled="optimizing"
              @click="optimizePrompt"
            >
              <TideIcon name="sparkles" :size="13" />
              <span>{{ optimizing ? '优化中...' : 'AI 提示词优化' }}</span>
            </button>
          </div>
          <textarea
            v-model="form.prompt"
            rows="5"
            placeholder="描述生成图片的内容，可使用 @ 指定素材图"
            class="w-full rounded-2xl border border-[#E5E8F0] focus:border-[#3E5BFF] outline-none p-3.5 text-[13.5px] leading-relaxed text-[#20232B] placeholder:text-[#A3AAB9] resize-none transition"
          />

          <!-- 模版变量快捷替换条（仅当提示词包含 {{变量}} 时出现） -->
          <div
            v-if="promptVariables.length > 0"
            class="mt-2.5 p-3 rounded-xl bg-[#F5F7FF] border border-[#DCE3FF] space-y-2"
          >
            <div class="flex items-center justify-between">
              <span class="text-xs font-medium text-[#3E5BFF]">模版变量快捷替换</span>
              <el-button size="small" type="primary" @click="applyPromptVariables">一键替换</el-button>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <el-input
                v-for="v in promptVariables"
                :key="v"
                v-model="variableValues[v]"
                size="small"
                :placeholder="`输入 ${v}`"
              >
                <template #prepend>{{ v }}</template>
              </el-input>
            </div>
          </div>
        </div>

        <!-- 3. 双胶囊参数选择行：模型 + 1K·1:1·1 -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-select v-model="form.model_id" placeholder="选择模型" size="large" class="w-full" @change="refreshEstimate">
            <el-option v-for="m in models" :key="m.id" :label="m.display_name" :value="m.id">
              <div class="flex items-center justify-between w-full gap-2">
                <span class="truncate">{{ m.display_name }}</span>
                <el-tag v-if="m.is_sandbox" size="small" type="warning">测试模式</el-tag>
                <el-tag v-else-if="m.is_configured" size="small" type="success">已就绪</el-tag>
                <el-tag v-else size="small" type="info">暂未开放</el-tag>
              </div>
            </el-option>
          </el-select>

          <el-popover placement="bottom-end" :width="300" trigger="click">
            <template #reference>
              <button class="w-full h-10 px-4 rounded-xl border border-[#E5E8F0] hover:border-[#3E5BFF] bg-white flex items-center justify-between text-[13.5px] text-[#20232B] transition">
                <span class="font-medium">{{ form.resolution }} · {{ form.aspect_ratio }} · {{ form.count }}</span>
                <TideIcon name="chevron-down" :size="14" class="text-[#9096A5]" />
              </button>
            </template>
            <div class="space-y-3.5 text-xs">
              <div>
                <div class="text-[#666E80] font-medium mb-1.5">输出分辨率</div>
                <el-radio-group v-model="form.resolution" size="small" @change="refreshEstimate">
                  <el-radio-button v-for="r in supportedResolutions" :key="r" :value="r">{{ r }}</el-radio-button>
                </el-radio-group>
              </div>
              <div>
                <div class="text-[#666E80] font-medium mb-1.5">画面比例</div>
                <div class="grid grid-cols-5 gap-1.5">
                  <button
                    v-for="ar in ['1:1', '3:4', '4:3', '9:16', '16:9']"
                    :key="ar"
                    class="py-1.5 rounded-lg border text-xs transition"
                    :class="form.aspect_ratio === ar ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-semibold' : 'border-[#E5E8F0] text-[#5B6275]'"
                    @click="form.aspect_ratio = ar"
                  >
                    {{ ar }}
                  </button>
                </div>
              </div>
              <div class="flex items-center justify-between">
                <span class="text-[#666E80] font-medium">生成数量</span>
                <el-input-number v-model="form.count" :min="1" :max="4" size="small" @change="refreshEstimate" />
              </div>
            </div>
          </el-popover>
        </div>

        <div v-if="selectedModel && !selectedModel.is_configured && !selectedModel.is_sandbox" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800">
          当前模型暂未开放，请选择其他可用模型；如生成失败，积分将自动退回。
        </div>

        <div class="text-[11.5px] text-[#8C93A4]">
          提交后，模型服务会处理本次提示词和所选素材。
          <button class="text-[#3E5BFF] underline ml-1" @click="noticeVisible = true">素材处理说明</button>
        </div>

        <div v-if="estimateError" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800">
          {{ estimateError }}
        </div>

        <!-- 生成图片主按钮（还原截图1） -->
        <button
          class="w-full h-12 rounded-xl text-[14.5px] font-semibold flex items-center justify-center gap-2.5 tide-btn-press"
          :class="
            form.prompt.trim() && !submitting && !estimating && estimateInfo?.total_credits > 0
              ? 'bg-[#3E5BFF] text-white hover:bg-[#314CE0] shadow-[0_6px_18px_rgba(62,91,255,0.28)] cursor-pointer'
              : 'bg-[#ECEEF4] text-[#9AA1B2] cursor-not-allowed'
          "
          :disabled="!form.prompt.trim() || submitting || estimating || !(estimateInfo?.total_credits > 0)"
          @click="submitGeneration"
        >
          <span>{{ submitting ? '正在提交任务...' : estimating ? '正在计算积分...' : '生成图片' }}</span>
          <span
            class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded-full tide-num"
            :class="form.prompt.trim() && !submitting && !estimating && estimateInfo?.total_credits > 0 ? 'bg-white/18 text-white' : 'bg-[#DFE3EC] text-[#7D8496]'"
          >
            <TideIcon name="bolt" :size="12" />
            <span>{{ estimating ? '估价中' : estimateInfo?.total_credits > 0 ? `${estimateInfo.total_credits} 积分` : '待估价' }}</span>
          </span>
        </button>
      </div>
    </div>

    <!-- 右侧实时生成画布 + 模版/历史区（还原截图1下方模版/历史切换） -->
    <div class="lg:col-span-6 space-y-5">
      <!-- 实时任务结果卡片 -->
      <div v-if="activeTask" class="bg-white rounded-2xl border border-[#ECEEF4] p-5 space-y-4">
        <div class="flex items-center justify-between">
          <div class="flex items-center gap-2">
            <span class="text-sm font-semibold text-[#1A1D24]">本次生成结果</span>
            <el-tag :type="statusTagType(activeTask.status)" size="small">{{ statusLabel(activeTask.status) }}</el-tag>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" plain @click="versionDrawer = true">历史版本 ({{ historyList.length }})</el-button>
            <el-button v-if="(activeTask.results?.length || 0) >= 2" size="small" plain @click="compareVisible = true">多图对比</el-button>
            <el-button v-if="activeTask.results?.length" size="small" type="primary" plain @click="downloadZip(activeTask.task_no)">
              打包下载 ZIP
            </el-button>
          </div>
        </div>

        <div v-if="['queued', 'processing'].includes(activeTask.status)" class="space-y-3">
          <div class="p-3.5 rounded-xl bg-[#F4F6FF] border border-[#DCE3FF]">
            <div class="flex justify-between text-xs mb-1.5 text-[#3E5BFF] font-medium">
              <span>正在渲染电商视觉（任务 {{ activeTask.task_no }}）</span>
              <span class="tide-num">{{ activeTask.completed_count }}/{{ activeTask.total_count }}</span>
            </div>
            <el-progress :percentage="activeTask.progress || 15" :indeterminate="activeTask.progress === 0" />
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div v-for="n in Math.min(4, Math.max(1, activeTask.total_count || 1))" :key="n" class="h-44 rounded-xl tide-skeleton border border-[#E4E9F7] flex flex-col items-center justify-center gap-2 text-xs text-[#6B7694]">
              <span class="w-5 h-5 rounded-full border-2 border-[#3E5BFF]/40 border-t-[#3E5BFF] animate-spin" />
              <span>生成中 {{ n }}/{{ activeTask.total_count || 1 }}</span>
            </div>
          </div>
        </div>

        <el-alert
          v-if="activeTask.status === 'failed'"
          type="error"
          show-icon
          :closable="false"
          :title="`生成失败 (${activeTask.error_code || 'ERROR'})：${activeTask.error_message}`"
          :description="`系统已自动退还 ${activeTask.refunded_credits} 积分至您的账户。`"
        />

        <el-alert
          v-if="activeTask.status === 'succeeded' && !(activeTask.results?.length)"
          type="warning"
          show-icon
          :closable="false"
          title="本次任务暂未获取到可预览的生成图片，请稍后刷新或重新生成。"
        />

        <div v-if="activeTask.results?.length" class="grid grid-cols-1 xl:grid-cols-2 gap-3">
          <div v-for="(res, idx) in activeTask.results" :key="res.id" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white">
            <div class="relative">
              <el-image
                :src="res.preview_url || res.file_url"
                :preview-src-list="activeTask.results.map((r: any) => r.file_url)"
                :initial-index="Number(idx)"
                preview-teleported
                fit="cover"
                class="w-full h-56 bg-slate-50"
              />
              <el-tag v-if="res.is_sandbox_output" size="small" type="warning" class="absolute top-2 left-2">测试样例</el-tag>
            </div>
            <div class="p-2.5 space-y-1.5 text-xs">
              <div class="flex items-center justify-between gap-2">
                <span class="text-[#5B6275] min-w-0 truncate">{{ res.width }}×{{ res.height }}</span>
                <a :href="res.file_url" target="_blank" download class="text-[#3E5BFF] font-medium shrink-0 whitespace-nowrap hover:underline">下载</a>
              </div>
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1 pt-1 border-t border-[#F2F4F8]">
                <button class="text-emerald-600 hover:underline whitespace-nowrap" @click="openTextEditor(res)">文字排版</button>
                <button class="text-[#3E5BFF] hover:underline whitespace-nowrap" @click="openInpaint(res)">局部重绘</button>
                <button class="text-amber-600 hover:underline whitespace-nowrap" @click="regenSingleImage(res)">单张重绘</button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- 模版 / 历史 切换卡片（对齐参考截图1下部） -->
      <div class="bg-white rounded-2xl border border-[#ECEEF4] p-5 space-y-4">
        <div class="flex items-center justify-between">
          <div class="inline-flex p-1 rounded-xl bg-[#EFF1F6]">
            <button
              class="px-4 py-1.5 rounded-lg text-xs font-semibold transition"
              :class="bottomTab === 'templates' ? 'bg-white text-[#1A1D24] shadow-2xs' : 'text-[#6D7485]'"
              @click="bottomTab = 'templates'"
            >
              模版
            </button>
            <button
              class="px-4 py-1.5 rounded-lg text-xs font-semibold transition"
              :class="bottomTab === 'history' ? 'bg-white text-[#1A1D24] shadow-2xs' : 'text-[#6D7485]'"
              @click="bottomTab = 'history'"
            >
              历史 ({{ historyList.length }})
            </button>
          </div>
        </div>

        <div v-if="bottomTab === 'templates'">
          <StudioTemplateGallery
            category="image_gen"
            :current-prompt="form.prompt"
            :current-params="{ aspect_ratio: form.aspect_ratio, resolution: form.resolution }"
            @apply="applyTemplate"
          />
        </div>

        <div v-else class="space-y-3">
          <div class="grid grid-cols-2 gap-3">
            <div v-for="item in historyPager.paged.value" :key="item.task_no" class="rounded-xl border border-[#E8EAF0] overflow-hidden bg-white flex flex-col">
              <div class="h-36 bg-[#F5F6F9] flex items-center justify-center relative overflow-hidden">
                <img
                  v-if="item.results?.[0]"
                  :src="item.results[0].thumbnail_url || item.results[0].file_url"
                  class="w-full h-full object-cover cursor-pointer"
                  @click="activeTask = item"
                />
                <span v-else class="text-xs text-[#9096A5]">{{ statusLabel(item.status) }}</span>
                <el-tag size="small" :type="statusTagType(item.status)" class="absolute top-2 right-2">{{ statusLabel(item.status) }}</el-tag>
              </div>
              <div class="p-2.5 space-y-1.5">
                <div class="text-xs text-[#20232B] line-clamp-1">{{ item.prompt }}</div>
                <div class="flex items-center justify-between text-[11px] text-[#9096A5]">
                  <span>实扣 {{ item.actual_credits }} 积分</span>
                  <div class="flex gap-2">
                    <button class="text-[#3E5BFF]" @click="reusePrompt(item)">编辑</button>
                    <button v-if="item.status === 'failed'" class="text-amber-600" @click="retryHistory(item.task_no)">重试</button>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <el-empty v-if="historyList.length === 0" description="暂无生成历史" />
          <div v-if="historyPager.total.value > 6" class="flex justify-end pt-1">
            <el-pagination
              v-model:current-page="historyPager.page.value"
              v-model:page-size="historyPager.pageSize.value"
              :page-sizes="[6, 12, 24]"
              :total="historyPager.total.value"
              layout="total, prev, pager, next"
              small
            />
          </div>
        </div>
      </div>
    </div>

    <el-dialog v-model="noticeVisible" title="素材处理说明" width="440px">
      <p class="text-xs text-[#5B6275] leading-relaxed">
        提交任务后，您选择的商品参考图与提示词将通过加密通道提交给所选 AI 模型服务商处理，生成结果自动归档至您专属的租户资产库；若模型执行失败，冻结积分将自动全额退还。
      </p>
    </el-dialog>

    <!-- 多图并排对比弹窗 -->
    <el-dialog v-model="compareVisible" title="多图并排对比" width="860px">
      <div class="grid grid-cols-2 gap-4 max-h-[65vh] overflow-y-auto">
        <div v-for="res in activeTask?.results || []" :key="res.id" class="rounded-xl border overflow-hidden">
          <img :src="res.preview_url || res.file_url" class="w-full h-72 object-contain bg-[#F5F6F9]" />
          <div class="p-2 text-xs text-center font-medium">{{ res.slot_label }} · {{ res.width }}×{{ res.height }}</div>
        </div>
      </div>
    </el-dialog>

    <!-- 交互式 Canvas 局部重绘组件（支持画笔/橡皮擦/撤销/反选/自然分辨率黑白蒙版导出） -->
    <CanvasInpaintMaskEditor
      v-model="inpaintVisible"
      :asset-id="inpaintTarget?.asset_file_id"
      :image-url="inpaintTarget?.preview_url || inpaintTarget?.file_url"
      :submitting="submittingInpaint"
      @submit="submitInpaint"
    />

    <!-- 在线文字图层排版编辑器 -->
    <DetailTextLayerEditor
      v-model="textEditorVisible"
      :asset-id="textEditorTarget?.asset_file_id"
      :image-url="textEditorTarget?.preview_url || textEditorTarget?.file_url"
    />

    <!-- 历史版本抽屉（支持版本回溯恢复与跨版本对比） -->
    <el-drawer v-model="versionDrawer" title="创作历史版本记录" size="420px">
      <div class="space-y-3">
        <div
          v-for="(item, idx) in historyList"
          :key="item.task_no"
          class="p-3 rounded-xl border border-[#E8EAF0] bg-[#FAFBFD] space-y-2"
        >
          <div class="flex items-center justify-between">
            <el-tag size="small" type="primary">v{{ historyList.length - idx }}</el-tag>
            <span class="text-[11px] text-[#9096A5]">{{ item.created_at }}</span>
          </div>
          <div class="flex gap-2.5 items-start">
            <img
              v-if="item.results?.[0]"
              :src="item.results[0].thumbnail_url || item.results[0].file_url"
              class="w-16 h-16 rounded-lg object-cover border shrink-0"
            />
            <div class="min-w-0 flex-1 text-xs space-y-1">
              <div class="font-medium text-[#20232B] line-clamp-2">{{ item.prompt }}</div>
              <div class="text-[11px] text-[#9096A5]">{{ item.model_code }} · {{ statusLabel(item.status) }}</div>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <el-button size="small" plain @click="restoreVersion(item)">恢复此版本参数</el-button>
            <el-button size="small" type="primary" plain @click="viewVersion(item)">切换画布查看</el-button>
          </div>
        </div>
        <el-empty v-if="historyList.length === 0" description="暂无历史版本" />
      </div>
    </el-drawer>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="onPickAssets" />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { assetApi, creditApi, generationApi, taskApi } from '@/api'
import { openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import CanvasInpaintMaskEditor from '@/components/CanvasInpaintMaskEditor.vue'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'
import StudioTemplateGallery from '@/components/StudioTemplateGallery.vue'
import TideIcon from '@/components/TideIcon.vue'
import { useClientPager } from '@/composables/usePager'

const props = defineProps<{ models: any[] }>()
const authStore = useAuthStore()

const fileInput = ref<HTMLInputElement>()
const dragging = ref(false)
const pickerVisible = ref(false)
const noticeVisible = ref(false)
const optimizing = ref(false)
const submitting = ref(false)
const bottomTab = ref<'templates' | 'history'>('templates')

const refAssets = ref<any[]>([])
const restoreWarning = ref('')
const estimateInfo = ref<any>(null)
const estimating = ref(false)
const estimateError = ref('')
let estimateSeq = 0
const activeTask = ref<any>(null)
const historyList = ref<any[]>([])
const historyPager = useClientPager(historyList, 6)
const variableValues = reactive<Record<string, string>>({})
const promptVariables = computed<string[]>(() => {
  const matches = form.prompt.matchAll(/\{\{\s*([^{}\s][^{}]{0,24})\s*\}\}/g)
  const set = new Set<string>()
  for (const m of matches) {
    if (m[1]) set.add(m[1].trim())
  }
  return Array.from(set)
})

function applyPromptVariables() {
  let next = form.prompt
  let replaced = 0
  for (const key of promptVariables.value) {
    const val = (variableValues[key] || '').trim()
    if (!val) continue
    const re = new RegExp(`\\{\\{\\s*${key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*\\}\\}`, 'g')
    next = next.replace(re, val)
    replaced++
  }
  if (replaced === 0) {
    ElMessage.warning('请先填写至少一个变量内容')
    return
  }
  form.prompt = next
  ElMessage.success('已替换模版变量')
}
const compareVisible = ref(false)
const versionDrawer = ref(false)
const inpaintVisible = ref(false)
const inpaintTarget = ref<any>(null)
const submittingInpaint = ref(false)
const textEditorVisible = ref(false)
const textEditorTarget = ref<any>(null)
let pollTimer: any = null

const form = reactive({
  model_id: undefined as number | undefined,
  prompt: '',
  resolution: '1K',
  aspect_ratio: '1:1',
  count: 1,
  quality: 'high',
})

const selectedModel = computed(() => props.models.find((m) => m.id === form.model_id))
const supportedResolutions = computed(() => selectedModel.value?.capabilities?.resolutions || ['1K', '2K'])

watch(
  () => props.models,
  (list) => {
    if (list?.length && !form.model_id) {
      form.model_id = list[0].id
      refreshEstimate()
    }
  },
  { immediate: true }
)

async function refreshEstimate() {
  const seq = ++estimateSeq
  if (!form.model_id) {
    estimating.value = false
    estimateInfo.value = null
    estimateError.value = ''
    return
  }
  estimating.value = true
  estimateError.value = ''
  // 参数变化立即使旧报价失效，避免异步乱序响应误导用户
  estimateInfo.value = null
  try {
    const res = await creditApi.estimate({
      model_id: form.model_id,
      task_type: 'image_gen',
      resolution: form.resolution,
      quantity: form.count,
    })
    if (seq !== estimateSeq) return
    if (res && Number(res.total_credits) > 0) {
      estimateInfo.value = res
    } else {
      estimateInfo.value = null
      estimateError.value = '暂无法获取最新积分报价，请稍后重试'
    }
  } catch {
    if (seq !== estimateSeq) return
    estimateInfo.value = null
    estimateError.value = '暂无法获取最新积分报价，请稍后重试'
  } finally {
    if (seq === estimateSeq) {
      estimating.value = false
    }
  }
}

async function handleFiles(files: FileList | File[]) {
  for (const file of Array.from(files)) {
    if (refAssets.value.length >= 4) {
      ElMessage.warning('图片最多 4 张')
      break
    }
    if (file.size > 30 * 1024 * 1024) {
      ElMessage.error(`${file.name} 超过 30M 限制`)
      continue
    }
    const asset = await assetApi.upload(file, 'product')
    refAssets.value.push(asset)
  }
}

function onFileChange(e: Event) {
  const input = e.target as HTMLInputElement
  if (input.files?.length) handleFiles(input.files)
  input.value = ''
}

function onDrop(e: DragEvent) {
  dragging.value = false
  if (e.dataTransfer?.files?.length) handleFiles(e.dataTransfer.files)
}

function onPickAssets(list: any[]) {
  for (const a of list) {
    if (refAssets.value.length < 4 && !refAssets.value.some((x) => x.id === a.id)) refAssets.value.push(a)
  }
}

function insertMention(asset: any) {
  form.prompt = `${form.prompt} @${asset.original_name} `.trimStart()
}

async function optimizePrompt() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请先输入基础描述再优化')
    return
  }
  optimizing.value = true
  try {
    const res = await generationApi.assist({ action: 'optimize_prompt', prompt: form.prompt })
    if (res.optimized_prompt) {
      form.prompt = res.optimized_prompt
      ElMessage.success('提示词已优化')
    }
  } finally {
    optimizing.value = false
  }
}

async function submitGeneration() {
  if (!form.prompt.trim() || estimating.value || !(estimateInfo.value?.total_credits > 0)) return
  // P1-10: 提交收费任务前拦截未替换的模版占位符，避免浪费积分
  if (promptVariables.value.length > 0) {
    ElMessage.warning(`请先填写并替换提示词变量：${promptVariables.value.join('、')}`)
    return
  }
  if (restoreWarning.value) {
    try {
      await ElMessageBox.confirm(
        `当前参数恢复自历史版本，存在变更：${restoreWarning.value}。本次预计消耗 ${estimateInfo.value.total_credits} 积分，是否确认继续生成？`,
        '确认参数与参考图变更',
        { confirmButtonText: '确认生成', cancelButtonText: '返回检查', type: 'warning' }
      )
    } catch {
      return
    }
  }
  submitting.value = true
  try {
    const res = await generationApi.image({
      model_id: form.model_id,
      prompt: form.prompt,
      input_asset_ids: refAssets.value.map((a) => a.id),
      resolution: form.resolution,
      aspect_ratio: form.aspect_ratio,
      count: form.count,
      quality: form.quality,
    })
    restoreWarning.value = ''
    activeTask.value = res.task
    ElMessage.success('生成任务已提交，正在处理中')
    await authStore.fetchProfile()
    startPolling(res.task.task_no)
    loadHistory()
  } catch {
    // 业务拦截（如内容安全审核 422）已由请求拦截器统一提示，此处消化异常避免控制台未捕获报错
  } finally {
    submitting.value = false
  }
}

function startPolling(taskNo: string) {
  if (pollTimer) clearInterval(pollTimer)
  pollTimer = setInterval(async () => {
    try {
      const detail = await taskApi.detail(taskNo)
      activeTask.value = detail
      if (['succeeded', 'partial_success', 'failed', 'cancelled'].includes(detail.status)) {
        clearInterval(pollTimer)
        pollTimer = null
        await authStore.fetchProfile()
        loadHistory()
      }
    } catch {
      clearInterval(pollTimer)
    }
  }, 1500)
}

async function loadHistory() {
  const res = await generationApi.history({ task_type: 'image_gen', page: 1, page_size: 12 })
  historyList.value = res.items || []
}

function reusePrompt(item: any) {
  form.prompt = item.prompt
  activeTask.value = item
}

async function retryHistory(taskNo: string) {
  activeTask.value = await taskApi.retry(taskNo)
  startPolling(taskNo)
}

function applyTemplate(tpl: any) {
  form.prompt = tpl.prompt_content || ''
  if (tpl.default_params?.aspect_ratio) form.aspect_ratio = tpl.default_params.aspect_ratio
  if (tpl.default_params?.resolution && supportedResolutions.value.includes(tpl.default_params.resolution)) {
    form.resolution = tpl.default_params.resolution
    refreshEstimate()
  }
  ElMessage.success(`已应用模版：${tpl.title}`)
}

function downloadZip(taskNo: string) {
  openSignedTaskZip(taskNo)
}

async function regenSingleImage(resItem: any) {
  if (!activeTask.value || !resItem.subtask_id) return
  const res = await taskApi.regenerateSubtask(activeTask.value.task_no, resItem.subtask_id)
  activeTask.value = res.task
  startPolling(res.task.task_no)
  ElMessage.success('已提交单张重新生成任务')
}

function openInpaint(resItem: any) {
  inpaintTarget.value = resItem
  inpaintVisible.value = true
}

function openTextEditor(resItem: any) {
  textEditorTarget.value = resItem
  textEditorVisible.value = true
}

async function submitInpaint(payload: { maskFile: File; prompt: string }) {
  submittingInpaint.value = true
  try {
    const uploadedMask = await assetApi.upload(payload.maskFile, 'upload')
    const res = await generationApi.image({
      model_id: form.model_id,
      title: `[局部重绘] ${payload.prompt.slice(0, 24)}`,
      prompt: `基于原图进行局部重绘，仅修改指定蒙版区域：${payload.prompt}，保持未涂抹区域商品主体完全一致`,
      input_asset_ids: inpaintTarget.value?.asset_file_id ? [inpaintTarget.value.asset_file_id] : [],
      mask_asset_id: uploadedMask.id,
      resolution: form.resolution,
      aspect_ratio: form.aspect_ratio,
      count: 1,
      inpaint_mode: true,
    })
    inpaintVisible.value = false
    activeTask.value = res.task
    startPolling(res.task.task_no)
    ElMessage.success('局部重绘任务（含高清蒙版文件）已提交队列')
    await authStore.fetchProfile()
  } finally {
    submittingInpaint.value = false
  }
}

function restoreVersion(item: any) {
  form.prompt = item.prompt
  const missing: string[] = []
  if (item.model_id) {
    const exists = props.models.some((m) => Number(m.id) === Number(item.model_id))
    if (exists) {
      form.model_id = Number(item.model_id)
    } else {
      missing.push('原模型已不可用')
    }
  }
  if (item.params?.resolution) form.resolution = item.params.resolution
  if (item.params?.aspect_ratio) form.aspect_ratio = item.params.aspect_ratio
  if (item.params?.count) form.count = Math.max(1, Math.min(4, Number(item.params.count)))
  if (item.params?.quality) form.quality = item.params.quality
  if (Array.isArray(item.input_assets) && item.input_assets.length > 0) {
    const validAssets = item.input_assets.filter((a: any) => !a.missing && a.id && (a.thumbnail_url || a.file_url))
    const missingCount = item.input_assets.length - validAssets.length
    refAssets.value = validAssets.slice(0, 4)
    if (missingCount > 0) {
      missing.push(`${missingCount} 张参考图已不可用，请重新确认`)
    }
  } else {
    refAssets.value = []
  }
  refreshEstimate()
  versionDrawer.value = false
  if (missing.length > 0) {
    restoreWarning.value = missing.join('；')
    ElMessage.warning(`已恢复历史参数；注意：${missing.join('，')}`)
  } else {
    restoreWarning.value = ''
    ElMessage.success('已完整恢复该历史版本的提示词与生成参数')
  }
}

function viewVersion(item: any) {
  activeTask.value = item
  versionDrawer.value = false
}

function statusLabel(s: string) {
  const map: Record<string, string> = {
    queued: '排队中',
    processing: '生成中',
    succeeded: '已完成',
    partial_success: '部分成功',
    failed: '已失败',
    cancelled: '已取消',
  }
  return map[s] || s
}

function statusTagType(s: string) {
  if (s === 'succeeded') return 'success'
  if (s === 'failed') return 'danger'
  if (s === 'partial_success') return 'warning'
  return 'primary'
}

const route = useRoute()

onMounted(async () => {
  if (typeof route.query.prompt === 'string' && route.query.prompt.trim()) {
    form.prompt = route.query.prompt.trim()
  }
  loadHistory()
})

onBeforeUnmount(() => {
  if (pollTimer) clearInterval(pollTimer)
})
</script>

<template>
  <div class="space-y-5 max-w-[1360px] mx-auto">
    <!-- 顶部胶囊分段 Tab 栏（与 AI 图片工作台视觉完全统一） -->
    <div class="inline-flex flex-wrap items-center gap-1 p-1.5 bg-[#EFF1F6] rounded-2xl">
      <button
        v-for="item in modeTabs"
        :key="item.value"
        class="px-5 py-2 rounded-xl text-[13.5px] font-medium flex items-center gap-2 transition"
        :class="
          form.video_mode === item.value
            ? 'bg-white text-[#1A1D24] font-semibold shadow-[0_2px_6px_rgba(32,35,43,0.06)]'
            : 'text-[#6D7485] hover:text-[#1A1D24]'
        "
        @click="form.video_mode = item.value"
      >
        <el-icon :size="15"><component :is="item.icon" /></el-icon>
        <span>{{ item.label }}</span>
      </button>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <!-- 左侧主创作卡片（与 AI 图片页面统一：商品素材拖拽区 + 提示词描述 + 选择模型与参数双胶囊 + 生成视频积分按钮） -->
      <div class="lg:col-span-6 space-y-5">
        <div class="bg-white rounded-2xl border border-[#ECEEF4] p-6 space-y-5 shadow-[0_2px_10px_rgba(32,35,43,0.02)]">
          <!-- 1. 商品首帧素材 -->
          <div>
            <div class="flex items-center justify-between mb-3">
              <div class="flex items-center gap-2 text-[14.5px] font-semibold text-[#1A1D24]">
                <TideIcon name="image" :size="16" />
                <span>商品素材</span>
              </div>
              <span v-if="refAssets.length > 0" class="text-xs text-[#9096A5]">{{ refAssets.length }} / 2</span>
            </div>

            <div
              class="rounded-2xl border border-dashed border-[#DDE2EE] bg-[#F8F9FC] py-7 px-4 text-center transition"
              :class="{ '!border-[#3E5BFF] !bg-[#F2F5FF]': dragging }"
              @dragover.prevent="dragging = true"
              @dragleave.prevent="dragging = false"
              @drop.prevent="onDrop"
            >
              <input
                ref="fileInputRef"
                type="file"
                accept=".png,.jpg,.jpeg,.webp"
                class="hidden"
                @change="onLocalFileChange"
              />
              <div class="flex justify-center mb-2 text-[#20232B]">
                <TideIcon name="upload-cloud" :size="30" :stroke-width="1.6" />
              </div>
              <div class="text-xs text-[#8C93A4] mb-4">首帧 / 尾帧参考图最多 2 张，单张不超过 30M</div>
              <div class="flex items-center justify-center gap-3">
                <button
                  class="px-4 py-2 rounded-xl bg-white border border-[#E5E8F0] hover:border-[#3E5BFF] text-xs font-medium text-[#20232B] shadow-2xs transition"
                  @click="triggerLocalUpload"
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

            <div v-if="refAssets.length > 0" class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 mt-3">
              <div
                v-for="(asset, idx) in refAssets"
                :key="asset.id"
                class="relative group rounded-xl overflow-hidden border border-[#E8EAF0] h-20 bg-[#F8F9FC]"
              >
                <PrivateAssetImage :asset-id="asset.id" fit="cover" />
                <span class="absolute top-1 left-1 rounded bg-black/60 px-1.5 py-0.5 text-[10px] text-white">
                  {{ idx === 0 ? '首帧' : '尾帧' }}
                </span>
                <div class="absolute inset-0 bg-black/50 opacity-0 group-hover:opacity-100 transition flex items-center justify-center gap-1">
                  <button class="text-[11px] text-white bg-red-500 px-2 py-0.5 rounded" @click.stop="refAssets.splice(idx, 1)">
                    删除
                  </button>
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
              <div class="flex items-center gap-3">
                <button
                  class="text-xs font-medium text-[#6D7485] hover:text-[#1A1D24] transition"
                  @click="applyModeScript"
                >
                  一键填充脚本
                </button>
                <button
                  class="text-xs font-medium text-[#3E5BFF] hover:underline flex items-center gap-1 disabled:opacity-50"
                  :disabled="optimizing"
                  @click="optimizeScript"
                >
                  <TideIcon name="sparkles" :size="13" />
                  <span>{{ optimizing ? '优化中...' : 'AI 提示词优化' }}</span>
                </button>
              </div>
            </div>

            <textarea
              v-model="form.prompt"
              rows="5"
              placeholder="描述视频分镜、镜头运动、商品高光质感、模特动作与光影节奏（例如：Sora 2 镜头缓慢推近展示材质纹理...）"
              class="w-full rounded-2xl border border-[#E5E8F0] focus:border-[#3E5BFF] outline-none p-3.5 text-[13.5px] leading-relaxed text-[#20232B] placeholder:text-[#A3AAB9] resize-none transition"
            />

            <!-- 模版变量快捷替换条 -->
            <div
              v-if="promptVariables.length > 0"
              class="mt-2.5 p-3 rounded-xl bg-[#F5F7FF] border border-[#DCE3FF] space-y-2"
            >
              <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-[#3E5BFF]">脚本变量快捷替换</span>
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

            <div class="flex flex-wrap gap-1.5 mt-2.5">
              <button
                v-for="tag in cameraTags"
                :key="tag"
                class="rounded-lg border border-[#E5E8F0] bg-[#FAFBFD] px-2.5 py-1 text-[11px] text-[#5B6275] transition hover:border-[#3E5BFF] hover:text-[#3E5BFF]"
                @click="appendTag(tag)"
              >
                + {{ tag }}
              </button>
            </div>
          </div>

          <!-- 3. 双胶囊参数选择行：选择模型 + 分辨率·比例·时长 -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <div class="text-xs font-medium text-[#5B6275] mb-1.5">选择模型</div>
              <el-select
                v-model="form.model_id"
                placeholder="选择模型"
                size="large"
                class="w-full"
                @change="onModelChange"
              >
                <el-option v-for="m in videoModels" :key="m.id" :label="m.display_name" :value="m.id">
                  <div class="flex items-center justify-between w-full gap-2">
                    <span class="truncate">{{ m.display_name }}</span>
                    <el-tag v-if="m.is_configured" size="small" type="success">已就绪</el-tag>
                    <el-tag v-else size="small" type="info">暂未开放</el-tag>
                  </div>
                </el-option>
              </el-select>
            </div>

            <div>
              <div class="text-xs font-medium text-[#5B6275] mb-1.5">输出规格</div>
              <el-popover placement="bottom-end" :width="310" trigger="click">
                <template #reference>
                  <button class="w-full h-10 px-4 rounded-xl border border-[#E5E8F0] hover:border-[#3E5BFF] bg-white flex items-center justify-between text-[13.5px] text-[#20232B] transition">
                    <span class="font-medium truncate">
                      {{ form.resolution }} · {{ form.aspect_ratio }} · {{ form.duration }}s{{ selectedModel?.capabilities?.supports_audio && form.with_audio ? ' · 音效' : '' }}
                    </span>
                    <TideIcon name="chevron-down" :size="14" class="text-[#9096A5] ml-2" />
                  </button>
                </template>
                <div class="space-y-3.5 text-xs">
                  <div>
                    <div class="text-[#666E80] font-medium mb-1.5">输出清晰度</div>
                    <el-radio-group v-model="form.resolution" size="small" @change="refreshEstimate">
                      <el-radio-button value="720p">720p</el-radio-button>
                      <el-radio-button value="1080p">1080p</el-radio-button>
                    </el-radio-group>
                  </div>
                  <div>
                    <div class="text-[#666E80] font-medium mb-1.5">画面比例</div>
                  <div class="grid grid-cols-3 gap-1.5">
                    <button
                      v-for="ar in ['9:16', '16:9', '1:1']"
                      :key="ar"
                      class="py-1.5 rounded-lg border text-xs transition"
                      :class="
                        form.aspect_ratio === ar
                          ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-semibold'
                          : 'border-[#E5E8F0] text-[#5B6275]'
                      "
                      @click="form.aspect_ratio = ar"
                    >
                      {{ ar }}
                    </button>
                  </div>
                </div>
                <div>
                  <div class="text-[#666E80] font-medium mb-1.5">视频时长</div>
                  <div class="grid grid-cols-3 gap-1.5">
                    <button
                      v-for="sec in availableDurations"
                      :key="sec"
                      class="py-1.5 rounded-lg border text-xs transition"
                      :class="
                        form.duration === sec
                          ? 'border-[#3E5BFF] bg-[#EEF1FF] text-[#3E5BFF] font-semibold'
                          : 'border-[#E5E8F0] text-[#5B6275]'
                      "
                      @click="selectDuration(sec)"
                    >
                      {{ sec }} 秒
                    </button>
                  </div>
                </div>
                <div
                  v-if="selectedModel?.capabilities?.supports_audio"
                  class="flex items-center justify-between pt-2 border-t border-[#ECEEF4]"
                >
                  <div>
                    <div class="text-[#20232B] font-medium">原生声画同步音效</div>
                    <div class="text-[11px] text-[#8C93A4]">Sora 2 自动匹配环境与节奏声效</div>
                  </div>
                  <el-switch v-model="form.with_audio" size="small" />
                </div>
              </div>
            </el-popover>
            </div>
          </div>

          <div
            v-if="selectedModel && !selectedModel.is_configured"
            class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800 leading-relaxed"
          >
            当前视频模型暂未开放，请选择其他可用模型；如生成失败，积分将自动退回。
          </div>

          <div class="text-[11.5px] text-[#8C93A4]">
            提交后，模型服务会处理本次提示词和所选素材。
            <button class="text-[#3E5BFF] underline ml-1" @click="noticeVisible = true">素材处理说明</button>
          </div>

          <!-- 生成视频主按钮（与 AI 图片主按钮完全一致） -->
          <button
            class="w-full h-12 rounded-xl text-[14.5px] font-semibold flex items-center justify-center gap-2.5 tide-btn-press"
            :class="
              form.prompt.trim() && !submitting && !estimating && estimatedCredits !== null
                ? 'bg-[#3E5BFF] text-white hover:bg-[#314CE0] shadow-[0_6px_18px_rgba(62,91,255,0.28)] cursor-pointer'
                : 'bg-[#ECEEF4] text-[#9AA1B2] cursor-not-allowed'
            "
            :disabled="!form.prompt.trim() || submitting || estimating || estimatedCredits === null"
            @click="submitVideo"
          >
            <span>{{ submitting ? '正在提交任务...' : estimating ? '正在计算积分...' : '生成视频' }}</span>
            <span
              class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded-full tide-num"
              :class="form.prompt.trim() && !submitting && !estimating && estimatedCredits !== null ? 'bg-white/18 text-white' : 'bg-[#DFE3EC] text-[#7D8496]'"
            >
              <TideIcon name="bolt" :size="12" />
              <span>{{ estimating ? '估价中' : estimatedCredits !== null ? `${estimatedCredits} 积分` : '待估价' }}</span>
            </span>
          </button>
        </div>
      </div>

      <!-- 右侧实时视频成片区 + 模版/历史切换卡片（与 AI 图片页面完全一致） -->
      <div class="lg:col-span-6 space-y-5">
        <!-- 实时任务结果卡片 -->
        <div v-if="activeTask" class="bg-white rounded-2xl border border-[#ECEEF4] p-5 space-y-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0 flex-1">
              <span class="text-sm font-semibold text-[#1A1D24] shrink-0 whitespace-nowrap">本次生成结果</span>
              <el-tag :type="statusType(activeTask.status)" size="small" class="shrink-0">{{ statusLabel(activeTask.status) }}</el-tag>
              <el-tag size="small" effect="plain" class="max-w-[160px] min-w-0">
                <span class="block truncate" :title="modelDisplayName(activeTask.model_code)">{{ modelDisplayName(activeTask.model_code) }}</span>
              </el-tag>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <el-button size="small" plain @click="reuseVideoPrompt(activeTask)">复用脚本</el-button>
              <el-button
                v-if="activeTask.status === 'failed'"
                size="small"
                type="warning"
                plain
                @click="retryVideoTask(activeTask.task_no)"
              >
                重试
              </el-button>
            </div>
          </div>

          <div v-if="['queued', 'processing'].includes(activeTask.status)" class="space-y-3">
            <div class="p-3.5 rounded-xl bg-[#F4F6FF] border border-[#DCE3FF]">
              <div class="flex justify-between text-xs mb-1.5 text-[#3E5BFF] font-medium">
                <span>视频渲染中（任务 {{ activeTask.task_no }}）</span>
                <span class="tide-num">{{ activeTask.progress || 15 }}%</span>
              </div>
              <el-progress :percentage="activeTask.progress || 15" :indeterminate="activeTask.progress === 0" />
            </div>
            <div class="h-52 rounded-xl tide-skeleton border border-[#E4E9F7] flex flex-col items-center justify-center gap-2 text-xs text-[#6B7694]">
              <span class="w-5 h-5 rounded-full border-2 border-[#3E5BFF]/40 border-t-[#3E5BFF] animate-spin" />
              <span>正在合成镜头画面与转场，预计 30–90 秒</span>
            </div>
          </div>

          <el-alert
            v-if="activeTask.status === 'failed'"
            type="error"
            show-icon
            :closable="false"
            :title="`生成失败：${activeTask.error_message || '视频模型执行失败'}`"
            :description="`系统已自动退还 ${activeTask.refunded_credits ?? 0} 积分至您的账户。`"
          />

          <div v-if="activeTask.results?.[0]?.file_url" class="space-y-2.5">
            <video :src="activeTask.results[0].file_url" controls class="w-full max-h-72 rounded-xl bg-black" />
            <div class="flex items-center justify-between text-xs text-[#6D7485]">
              <span>实扣 {{ activeTask.actual_credits }} 积分 · {{ activeTask.created_at }}</span>
              <button
                type="button"
                class="inline-flex items-center gap-1 text-[#3E5BFF] font-medium hover:underline"
                @click="downloadVideoResult(activeTask.results[0])"
              >
                <span>下载高清 MP4</span>
                <TideIcon name="arrow-right" :size="12" />
              </button>
            </div>
          </div>
        </div>

        <!-- 模版 / 历史 切换卡片（对齐 AI 图片右侧卡片） -->
        <div class="bg-white rounded-2xl border border-[#ECEEF4] p-5 space-y-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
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
                历史 ({{ history.length }})
              </button>
            </div>

            <div v-if="bottomTab === 'history'" class="flex items-center gap-2">
              <el-select v-model="statusFilter" size="small" style="width: 105px">
                <el-option label="全部状态" value="" />
                <el-option label="生成中" value="processing" />
                <el-option label="已完成" value="succeeded" />
                <el-option label="已失败" value="failed" />
              </el-select>
              <el-button size="small" plain @click="loadHistory">刷新</el-button>
            </div>
          </div>

          <!-- 精选视频脚本模版（入库 + 收藏 + 私有模版 + 多维筛选） -->
          <div v-if="bottomTab === 'templates'">
            <StudioTemplateGallery
              category="video"
              :current-prompt="form.prompt"
              :current-params="{
                aspect_ratio: form.aspect_ratio,
                resolution: form.resolution,
                duration: form.duration,
                with_audio: form.with_audio,
                recommended_model: selectedModel?.model_code,
              }"
              @apply="applyTemplate"
            />
          </div>

          <!-- 生成历史 -->
          <div v-else class="space-y-3">
            <div v-if="filteredHistory.length === 0" class="py-10">
              <el-empty description="暂无 AI 视频生成历史" />
            </div>

            <div v-else class="space-y-3">
              <div
                v-for="item in historyPager.paged.value"
                :key="item.task_no"
                class="p-3.5 rounded-xl border border-[#E8EAF0] bg-[#FAFBFD] hover:border-[#3E5BFF]/40 transition space-y-2.5 cursor-pointer"
                @click="activeTask = item"
              >
                <div class="space-y-1.5">
                  <div class="flex items-center justify-between gap-2">
                    <span
                      class="text-xs font-semibold text-[#1A1D24] min-w-0 flex-1 truncate"
                      :title="item.title || item.task_no"
                    >
                      {{ item.title || item.task_no }}
                    </span>
                    <div class="flex items-center gap-2 text-[11px] shrink-0" @click.stop>
                      <button class="text-[#3E5BFF] hover:underline whitespace-nowrap" @click="reuseVideoPrompt(item)">编辑</button>
                      <button
                        v-if="item.status === 'failed'"
                        class="text-amber-600 hover:underline whitespace-nowrap"
                        @click="retryVideoTask(item.task_no)"
                      >
                        重试
                      </button>
                    </div>
                  </div>
                  <div class="flex flex-wrap items-center gap-1.5">
                    <el-tag size="small" effect="plain" class="max-w-[180px] overflow-hidden">
                      <span class="block max-w-full truncate" :title="modelDisplayName(item.model_code)">
                        {{ modelDisplayName(item.model_code) }}
                      </span>
                    </el-tag>
                    <el-tag size="small" :type="statusType(item.status)" class="shrink-0">{{ statusLabel(item.status) }}</el-tag>
                  </div>
                </div>

                <div class="text-xs text-[#4B5263] line-clamp-2 leading-relaxed">{{ item.prompt }}</div>

                <div class="flex items-center justify-between text-[11px] text-[#9096A5]">
                  <span>{{ item.created_at }}</span>
                  <span>实扣 {{ item.actual_credits }} 积分</span>
                </div>
              </div>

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
      </div>
    </div>

    <el-dialog v-model="noticeVisible" title="素材处理说明" width="440px">
      <p class="text-xs text-[#5B6275] leading-relaxed">
        提交任务后，您选择的商品首尾帧参考图与视频分镜脚本将通过加密通道提交给所选视频模型服务商处理，成片自动归档至您专属的租户资产库；若模型执行失败，冻结积分将自动全额退还。
      </p>
    </el-dialog>

    <AssetPickerDialog v-model="pickerVisible" :max-select="2" @confirm="(l: any[]) => (refAssets = l)" />
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import {
  Film,
  MagicStick,
  Promotion,
  VideoCamera,
} from '@element-plus/icons-vue'
import { assetApi, creditApi, generationApi, modelApi, taskApi } from '@/api'
import { openSignedAssetDownload, openSignedTaskZip } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import { useClientPager } from '@/composables/usePager'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'
import StudioTemplateGallery from '@/components/StudioTemplateGallery.vue'
import TideIcon from '@/components/TideIcon.vue'

const authStore = useAuthStore()

const pickerVisible = ref(false)
const noticeVisible = ref(false)
const dragging = ref(false)
const fileInputRef = ref<HTMLInputElement>()
const refAssets = ref<any[]>([])
const videoModels = ref<any[]>([])
const history = ref<any[]>([])
const activeTask = ref<any | null>(null)
const bottomTab = ref<'templates' | 'history'>('templates')
const statusFilter = ref('')
const submitting = ref(false)
const optimizing = ref(false)
const estimatedCredits = ref(80)

const modeTabs = [
  { value: 'image_to_video', label: '图生视频', icon: VideoCamera },
  { value: 'product_showcase', label: '商品展示', icon: Film },
  { value: 'model_walk', label: '模特走秀', icon: MagicStick },
  { value: 'marketing', label: '营销广告', icon: Promotion },
]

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
  image_to_video:
    '0-2s：基于商品首帧实拍图，镜头缓慢平滑推近，突出商品精致纹理与自然高光反射；2-4s：柔和暖阳光影掠过商品表面，展现高级商业棚拍质感；结尾稳定居中构图，留出营销标语展示空间。',
  product_showcase:
    '电影级商业产品展示视频：镜头以 360° 缓慢环绕商品主体，依次特写材质工艺、边缘细节与结构质感，背景为极简高级大理石展台，柔光氛围与清晰景深，物理光影真实自然。',
  model_walk:
    '电商模特穿搭/手持演绎视频：时尚模特在自然光现代极简空间中从容转身并微笑展示商品，面料动态垂坠感真实自然，镜头平稳跟拍，突出上身/使用效果与高级氛围感。',
  marketing:
    '高转化电商信息流广告视频：开场 1 秒快速动态切入吸引注意力，中段多角度微距特写展示核心卖点与真实使用场景，画面明亮通透，结尾定格产品主视觉并预留大促价格贴纸位置。',
}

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
  ElMessage.success('已替换脚本变量')
}

const selectedModel = computed(() => videoModels.value.find((m) => m.id === form.model_id))

function modelDisplayName(code: string): string {
  if (!code) return '默认视频模型'
  const hit = videoModels.value.find((m) => m.model_code === code)
  return hit?.display_name || code
}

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

const historyPager = useClientPager(() => filteredHistory.value, 6)

function selectModel(m: any) {
  form.model_id = m.id
  const durs: number[] = Array.isArray(m.capabilities?.durations) ? m.capabilities.durations : [4, 8, 12]
  if (!durs.includes(form.duration)) {
    form.duration = durs[0]
  }
  refreshEstimate()
}

function onModelChange(modelId: number) {
  const hit = videoModels.value.find((m) => m.id === modelId)
  if (hit) selectModel(hit)
}

function selectDuration(sec: number) {
  form.duration = sec
  refreshEstimate()
}

function applyModeScript() {
  form.prompt = modeScripts[form.video_mode] || modeScripts.image_to_video
}

function applyTemplate(tpl: any) {
  const dp = tpl.default_params || {}
  if (dp.recommended_model) {
    const matched = videoModels.value.find((m) => m.model_code === dp.recommended_model)
    if (matched) form.model_id = matched.id
  }
  if (dp.aspect_ratio) form.aspect_ratio = dp.aspect_ratio
  if (dp.resolution) form.resolution = dp.resolution
  if (dp.duration) {
    const d = Number(dp.duration)
    const allowed = availableDurations.value
    form.duration = allowed.includes(d) ? d : allowed[0]
  }
  if (typeof dp.with_audio === 'boolean') form.with_audio = dp.with_audio
  form.prompt = tpl.prompt_content || tpl.prompt || ''
  refreshEstimate()
  ElMessage.success(`已套用模版「${tpl.title}」`)
}

async function downloadVideoResult(resItem: any) {
  if (resItem?.asset_file_id) {
    await openSignedAssetDownload(Number(resItem.asset_file_id))
  } else if (activeTask.value?.task_no) {
    await openSignedTaskZip(activeTask.value.task_no)
  }
}

function appendTag(tag: string) {
  form.prompt = form.prompt.trim() ? `${form.prompt.trim()}，${tag}` : tag
}

async function optimizeScript() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请先输入基础视频想法，再点击 AI 提示词优化')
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

async function uploadFile(file: File) {
  if (refAssets.value.length >= 2) {
    ElMessage.warning('最多选择 2 张首尾帧商品参考图')
    return
  }
  if (file.size > 30 * 1024 * 1024) {
    ElMessage.warning('单张图片不能超过 30MB')
    return
  }
  const uploaded = await assetApi.upload(file, 'product')
  refAssets.value.push(uploaded)
  ElMessage.success('参考商品图已上传')
}

async function onLocalFileChange(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  await uploadFile(file)
}

async function onDrop(e: DragEvent) {
  dragging.value = false
  const file = e.dataTransfer?.files?.[0]
  if (file) {
    await uploadFile(file)
  }
}

let estimateSeq = 0
const estimating = ref(false)
const estimateError = ref('')

async function refreshEstimate() {
  if (!form.model_id) {
    estimatedCredits.value = null as any
    return
  }
  const seq = ++estimateSeq
  estimating.value = true
  estimateError.value = ''
  // 参数变化立即使旧报价失效，避免异步乱序响应误导用户
  estimatedCredits.value = null as any
  try {
    const res = await creditApi.estimate({
      model_id: form.model_id,
      task_type: 'video_gen',
      resolution: form.resolution,
      quantity: 1,
      duration: form.duration,
    })
    if (seq !== estimateSeq) return
    estimatedCredits.value = Number(res?.total_credits ?? 0)
  } catch {
    if (seq !== estimateSeq) return
    estimateError.value = '暂无法获取最新积分报价，请稍后重试'
    estimatedCredits.value = null as any
  } finally {
    if (seq === estimateSeq) {
      estimating.value = false
    }
  }
}

let pollTimer: ReturnType<typeof setInterval> | null = null
const TERMINAL_STATUSES = ['succeeded', 'failed', 'cancelled']

function stopPolling() {
  if (pollTimer !== null) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

function startPolling(taskNo: string) {
  if (!taskNo) return
  stopPolling()
  const pollOnce = async () => {
    try {
      const detail = await taskApi.detail(taskNo)
      const task = detail?.task || detail
      if (task?.task_no) {
        activeTask.value = task
      }
      if (task && TERMINAL_STATUSES.includes(task.status)) {
        stopPolling()
        await authStore.fetchProfile()
        await loadHistory()
      }
    } catch {
      // 单次查询波动时等待下个周期继续
    }
  }
  pollTimer = setInterval(pollOnce, 2000)
}

async function submitVideo() {
  if (!form.prompt.trim()) {
    ElMessage.warning('请填写提示词描述')
    return
  }
  submitting.value = true
  try {
    const res = await generationApi.video({
      ...form,
      input_asset_ids: refAssets.value.map((a) => a.id),
    })
    ElMessage.success('生成任务已提交，正在处理中')
    const task = res?.task || res
    if (task?.task_no) {
      activeTask.value = task
      startPolling(task.task_no)
    }
    bottomTab.value = 'history'
    await authStore.fetchProfile()
    await loadHistory()
  } finally {
    submitting.value = false
  }
}

function reuseVideoPrompt(item: any) {
  form.prompt = item.prompt || ''
  ElMessage.success('已复用该历史任务的提示词脚本')
}

async function retryVideoTask(taskNo: string) {
  const res = await taskApi.retry(taskNo)
  ElMessage.success('已重新提交该视频任务')
  const task = res?.task || res
  if (task?.task_no) {
    activeTask.value = task
  }
  startPolling(task?.task_no || taskNo)
  await loadHistory()
}

async function loadHistory() {
  const res = await generationApi.history({ task_type: 'video_gen', page: 1, page_size: 50 })
  history.value = res.items || []
  if (!activeTask.value && history.value.length > 0) {
    activeTask.value = history.value[0]
  } else if (activeTask.value) {
    const updated = history.value.find((i) => i.task_no === activeTask.value.task_no)
    if (updated) activeTask.value = updated
  }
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

onBeforeUnmount(() => {
  stopPolling()
})
</script>

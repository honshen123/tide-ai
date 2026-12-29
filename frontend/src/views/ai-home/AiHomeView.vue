<template>
  <div class="relative min-h-[calc(100vh-110px)] rounded-2xl overflow-hidden px-4 py-8 tide-home-aura">
    <div class="relative z-10 max-w-3xl mx-auto space-y-6">
      <!-- 顶部居中主标语与模式切换（高保真还原参考截图3） -->
      <div class="text-center pt-6 pb-2 space-y-3">
        <h1 class="text-[34px] md:text-[38px] font-bold tracking-tight text-[#1A1D24]">{{ siteStore.siteSlogan }}</h1>
        <p class="text-[14px] text-[#7D8496]">描述你的想法，开启视频 / 图片创作 / 分析提示词等</p>

        <div class="pt-3 flex justify-center">
          <div class="inline-flex items-center p-1 bg-[#ECEEF4] rounded-full">
            <button
              class="px-5 py-1.5 rounded-full text-[13px] font-semibold transition"
              :class="workMode === 'create' ? 'bg-white text-[#1A1D24] shadow-sm' : 'text-[#6D7485] hover:text-[#1A1D24]'"
              @click="workMode = 'create'"
            >
              创作模式
            </button>
            <button
              class="px-5 py-1.5 rounded-full text-[13px] font-semibold transition"
              :class="workMode === 'operate' ? 'bg-white text-[#1A1D24] shadow-sm' : 'text-[#6D7485] hover:text-[#1A1D24]'"
              @click="workMode = 'operate'"
            >
              运营模式
            </button>
          </div>
        </div>
      </div>

      <!-- 商家状态引导（仅在待审核/已拒绝/余额为 0 时提示） -->
      <el-alert
        v-if="!authStore.isAdmin && authStore.tenant?.audit_status === 'pending'"
        type="warning"
        show-icon
        :closable="false"
        title="商家资料审核中"
        description="您可以先熟悉工作台与创作模版，审核通过后即可正式提交生成任务。"
      />
      <el-alert
        v-else-if="!authStore.isAdmin && authStore.tenant?.audit_status === 'rejected'"
        type="error"
        show-icon
        :closable="false"
        title="商家资料未通过审核"
        description="请联系平台客服补充主体信息后重新提交审核。"
      />
      <el-alert
        v-else-if="!authStore.isAdmin && (authStore.credits.available_credits || 0) <= 0"
        type="info"
        show-icon
        :closable="false"
        title="当前可用积分为 0"
      >
        <template #default>
          <span class="text-xs">前往</span>
          <button class="text-xs text-[#3E5BFF] font-medium hover:underline mx-1" @click="router.push('/billing')">套餐与积分</button>
          <span class="text-xs">开通套餐或充值积分后即可开始出图。</span>
        </template>
      </el-alert>

      <!-- 中央白色圆角 Agent 创作对话卡片 -->
      <div class="bg-white rounded-[22px] border border-[#E7EAF2] shadow-[0_8px_32px_rgba(62,91,255,0.06)] p-5 space-y-3">
        <!-- 已引用素材胶囊 -->
        <div v-if="attachedAssets.length > 0" class="flex flex-wrap gap-2">
          <div
            v-for="(asset, idx) in attachedAssets"
            :key="asset.id"
            class="flex items-center gap-2 bg-[#F4F6FB] border border-[#E5E9F2] rounded-xl px-2.5 py-1 text-xs"
          >
            <img :src="asset.thumbnail_url || asset.file_url" class="w-6 h-6 rounded object-cover" />
            <span class="max-w-[130px] truncate text-[#20232B]">@{{ asset.original_name }}</span>
            <button class="text-[#9096A5] hover:text-red-500 inline-flex items-center" @click="attachedAssets.splice(idx, 1)">
              <TideIcon name="x" :size="12" />
            </button>
          </div>
        </div>

        <textarea
          v-model="promptInput"
          rows="4"
          placeholder="说说想让Agent做什么，生成视频 / 图片 / 分析提示词等（例如：帮我为这款女士服装制作一套 TikTok Shop 印尼市场的商品宣传图片，包含主图、卖点图、场景图、模特展示图和促销图，采用高级简约风格）"
          class="w-full resize-none border-0 outline-none bg-transparent text-[14.5px] leading-relaxed text-[#20232B] placeholder:text-[#A3AAB9]"
          @keydown.ctrl.enter="sendChat"
        />

        <!-- 底部胶囊工具栏与圆形发送按钮 -->
        <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
          <div class="flex flex-wrap items-center gap-2">
            <!-- + 上传/引用素材 -->
            <el-dropdown trigger="click" @command="onPlusCommand">
              <button
                class="w-9 h-9 rounded-full border border-[#E5E8F0] hover:border-[#3E5BFF] hover:text-[#3E5BFF] flex items-center justify-center text-[#4A5060] transition bg-white"
                title="添加商品图片或引用资产库素材"
              >
                <TideIcon name="plus" :size="16" />
              </button>
              <template #dropdown>
                <el-dropdown-menu>
                  <el-dropdown-item command="upload">本地上传商品图片</el-dropdown-item>
                  <el-dropdown-item command="library">@ 从资产库选择素材</el-dropdown-item>
                </el-dropdown-menu>
              </template>
            </el-dropdown>
            <input ref="fileInput" type="file" accept=".png,.jpg,.jpeg,.webp" class="hidden" @change="onLocalFileChange" />

            <!-- Agent 模式下拉胶囊 -->
            <el-popover placement="bottom-start" :width="240" trigger="click">
              <template #reference>
                <button
                  class="px-3.5 h-9 rounded-full border text-xs font-medium flex items-center gap-1.5 transition"
                  :class="agentMode ? 'border-[#3E5BFF]/40 bg-[#F3F5FF] text-[#3E5BFF]' : 'border-[#E5E8F0] bg-white text-[#4A5060]'"
                >
                  <TideIcon name="grid-agent" :size="14" />
                  <span>Agent 模式</span>
                  <TideIcon name="chevron-down" :size="13" class="opacity-70" />
                </button>
              </template>
              <div class="space-y-3 text-xs">
                <div class="flex items-center justify-between">
                  <span class="font-medium text-[#20232B]">启用电商 Agent 规划</span>
                  <el-switch v-model="agentMode" size="small" />
                </div>
                <div class="flex items-center justify-between">
                  <span class="font-medium text-[#20232B]">规划后自动创建生图任务</span>
                  <el-switch v-model="autoCreateTask" size="small" />
                </div>
              </div>
            </el-popover>

            <!-- 技能下拉胶囊 -->
            <el-dropdown trigger="click" @command="(c: string) => (selectedSkill = c)">
              <button
                class="px-3.5 h-9 rounded-full border text-xs font-medium flex items-center gap-1.5 transition"
                :class="selectedSkill ? 'border-[#3E5BFF]/40 bg-[#F3F5FF] text-[#3E5BFF]' : 'border-[#E5E8F0] bg-white text-[#4A5060]'"
              >
                <TideIcon name="book-open" :size="14" />
                <span>{{ selectedSkillName || '技能' }}</span>
                <TideIcon name="chevron-down" :size="13" class="opacity-70" />
              </button>
              <template #dropdown>
                <el-dropdown-menu>
                  <el-dropdown-item command="">智能自动识别技能</el-dropdown-item>
                  <el-dropdown-item v-for="sk in skills" :key="sk.code" :command="sk.code">
                    {{ sk.name }}
                  </el-dropdown-item>
                </el-dropdown-menu>
              </template>
            </el-dropdown>

            <!-- 创作偏好下拉胶囊（选择模型） -->
            <el-popover placement="bottom-start" :width="260" trigger="click">
              <template #reference>
                <button class="px-3.5 h-9 rounded-full border border-[#E5E8F0] bg-white hover:border-[#3E5BFF]/40 text-xs font-medium text-[#4A5060] flex items-center gap-1.5 transition">
                  <TideIcon name="sparkles" :size="14" />
                  <span>创作偏好</span>
                  <TideIcon name="chevron-down" :size="13" class="opacity-70" />
                </button>
              </template>
              <div class="space-y-2.5 text-xs">
                <div class="font-semibold text-[#20232B]">默认执行生图模型</div>
                <el-select v-model="selectedModelId" size="small" placeholder="选择模型" class="w-full">
                  <el-option
                    v-for="m in imageModels"
                    :key="m.id"
                    :label="m.is_sandbox ? m.display_name : `${m.display_name}${m.is_configured ? '' : ' (未配置Key)'}`"
                    :value="m.id"
                  />
                </el-select>
              </div>
            </el-popover>
          </div>

          <!-- 圆形向上发送按钮 -->
          <button
            class="w-9 h-9 rounded-full flex items-center justify-center text-base font-bold transition"
            :class="
              promptInput.trim() && !sending
                ? 'bg-[#3E5BFF] text-white shadow-sm hover:bg-[#314CE0] cursor-pointer'
                : 'bg-[#ECEEF4] text-[#A3AAB9] cursor-not-allowed'
            "
            :disabled="!promptInput.trim() || sending"
            @click="sendChat"
          >
            <span v-if="sending" class="w-3.5 h-3.5 rounded-full border-2 border-current border-t-transparent animate-spin" />
            <TideIcon v-else name="arrow-up" :size="16" />
          </button>
        </div>

        <div class="text-[11.5px] text-[#9096A5] pt-1">
          发送后，模型服务会处理本次消息和所附素材。
          <button class="text-[#3E5BFF] hover:underline ml-1" @click="noticeDialog = true">素材处理说明</button>
        </div>
      </div>

      <!-- 对话历史入口（居中，还原截图3） -->
      <div class="text-center">
        <button class="inline-flex items-center gap-1 text-[13px] text-[#7D8496] hover:text-[#3E5BFF] transition font-medium" @click="historyDrawer = true">
          <span>对话历史</span>
          <TideIcon name="arrow-right" :size="13" />
        </button>
      </div>

      <!-- 电商高频快捷场景卡（降低新商家首屏冷启动门槛） -->
      <div v-if="messages.length === 0" class="grid grid-cols-2 md:grid-cols-4 gap-3 pt-1">
        <button
          v-for="sc in quickScenarios"
          :key="sc.title"
          class="text-left p-3.5 rounded-2xl bg-white/90 border border-[#E7EAF2] tide-card-hover cursor-pointer group"
          @click="promptInput = sc.prompt"
        >
          <div class="w-8 h-8 rounded-xl bg-[#F0F3FF] text-[#3E5BFF] flex items-center justify-center mb-2.5 group-hover:bg-[#3E5BFF] group-hover:text-white transition">
            <TideIcon :name="sc.icon" :size="16" />
          </div>
          <div class="text-[13px] font-semibold text-[#1A1D24]">{{ sc.title }}</div>
          <div class="text-[11px] text-[#848B9D] mt-0.5 line-clamp-1">{{ sc.desc }}</div>
        </button>
      </div>

      <!-- 对话与 Agent 结构化编排输出区 -->
      <div v-if="messages.length > 0" class="space-y-4 pt-2">
        <div v-for="(msg, i) in messages" :key="i" class="bg-white rounded-2xl border border-[#E8EAF0] p-5 shadow-xs">
          <div class="flex items-center justify-between mb-2">
            <span
              class="px-2.5 py-0.5 rounded-full text-xs font-semibold"
              :class="msg.role === 'user' ? 'bg-[#F4F5F9] text-[#20232B]' : 'bg-[#EEF1FF] text-[#3E5BFF]'"
            >
              {{ msg.role === 'user' ? '我的需求' : 'TIDE 潮汐 Agent' }}
            </span>
            <el-tag v-if="msg.linked_task_no" size="small" type="success" class="cursor-pointer" @click="router.push('/tasks')">
              <span class="inline-flex items-center gap-1">
                <span>已创建任务: {{ msg.linked_task_no }}</span>
                <TideIcon name="arrow-right" :size="11" />
              </span>
            </el-tag>
          </div>

          <div class="text-sm text-[#20232B] leading-relaxed space-y-1" v-html="formatReply(msg.content)" />

          <div v-if="msg.structured_plan" class="mt-4 p-4 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="font-semibold text-sm text-[#20232B]">Agent 智能识别方案</div>
              <el-button type="primary" size="small" round :loading="launchingPlan" @click="launchPlanAsTask(msg.structured_plan)">
                一键按此方案创建生成任务
              </el-button>
            </div>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs">
              <div class="bg-white p-2.5 rounded-lg border border-[#E8EAF0]">
                <div class="text-[#9096A5]">商品类型</div>
                <div class="font-semibold mt-0.5">{{ msg.structured_plan.product_type }}</div>
              </div>
              <div class="bg-white p-2.5 rounded-lg border border-[#E8EAF0]">
                <div class="text-[#9096A5]">目标平台 / 市场</div>
                <div class="font-semibold mt-0.5">{{ msg.structured_plan.platform }} · {{ msg.structured_plan.market }}</div>
              </div>
              <div class="bg-white p-2.5 rounded-lg border border-[#E8EAF0]">
                <div class="text-[#9096A5]">视觉风格 / 比例</div>
                <div class="font-semibold mt-0.5">{{ msg.structured_plan.style }} · {{ msg.structured_plan.aspect_ratio }}</div>
              </div>
              <div class="bg-white p-2.5 rounded-lg border border-[#E8EAF0]">
                <div class="text-[#9096A5]">规划张数 / 推荐模型</div>
                <div class="font-semibold mt-0.5">{{ msg.structured_plan.image_count }} 张 · {{ msg.structured_plan.recommended_model_name }}</div>
              </div>
            </div>
            <div v-if="msg.structured_plan.slots?.length" class="space-y-1.5">
              <div
                v-for="(sl, sIdx) in msg.structured_plan.slots"
                :key="sIdx"
                class="text-xs bg-white px-3 py-2 rounded-lg border border-[#E8EAF0] flex items-start gap-2"
              >
                <el-tag size="small" effect="plain">{{ sIdx + 1 }}. {{ sl.slot_label }}</el-tag>
                <span class="text-[#4B5263] leading-relaxed">{{ sl.prompt }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- 底部精选创作模板（保持页面轻盈） -->
      <div class="pt-6 space-y-3">
        <div class="flex items-center justify-between">
          <span class="text-xs font-semibold text-[#7D8496]">灵感模板 · 点击一键填入</span>
          <button class="inline-flex items-center gap-1 text-xs text-[#3E5BFF] hover:underline" @click="router.push('/ai-image')">
            <span>进入 AI 图片工作台</span>
            <TideIcon name="arrow-right" :size="12" />
          </button>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
          <div
            v-for="tpl in templates.slice(0, 6)"
            :key="tpl.id"
            class="bg-white/90 backdrop-blur rounded-xl border border-[#ECEEF4] p-3.5 hover:border-[#3E5BFF]/50 cursor-pointer transition"
            @click="applyTemplate(tpl)"
          >
            <div class="flex items-center justify-between gap-2 mb-1">
              <span class="font-semibold text-xs text-[#20232B] truncate">{{ tpl.title }}</span>
              <span class="text-[10px] px-2 py-0.5 rounded-full bg-[#F3F5FA] text-[#666E80] shrink-0">{{ tpl.platform_tag || tpl.style_tag }}</span>
            </div>
            <p class="text-[11.5px] text-[#9096A5] line-clamp-2 leading-relaxed">{{ tpl.description }}</p>
          </div>
        </div>
      </div>
    </div>

    <!-- 对话历史抽屉 -->
    <el-drawer v-model="historyDrawer" title="AI 对话历史" size="380px">
      <div class="space-y-2">
        <el-button type="primary" plain class="w-full mb-2" @click="startNewChat">+ 开启新对话</el-button>
        <div
          v-for="c in conversations"
          :key="c.conversation_no"
          class="p-3 rounded-xl border border-[#E8EAF0] hover:border-[#3E5BFF] cursor-pointer flex items-center justify-between gap-2"
          @click="loadConversation(c.conversation_no)"
        >
          <div class="min-w-0">
            <div class="text-sm font-medium truncate text-[#20232B]">{{ c.title }}</div>
            <div class="text-[11px] text-[#9096A5] mt-0.5">{{ c.updated_at }}</div>
          </div>
          <el-button text type="danger" size="small" @click.stop="removeConversation(c.conversation_no)">删除</el-button>
        </div>
        <el-empty v-if="conversations.length === 0" description="暂无对话历史" />
      </div>
    </el-drawer>

    <el-dialog v-model="noticeDialog" title="素材处理与隐私合规说明" width="460px">
      <div class="text-xs text-[#4B5263] leading-relaxed space-y-2">
        <p>1. 您上传的商品参考图与提示词仅归属于您的独立商家租户空间，跨租户完全隔离，仅用于本次 AI 内容创作与分析。</p>
        <p>2. 请确保上传的素材为您自有或已获得合法授权，平台不提供去除第三方水印或仿冒受保护品牌商标的能力。</p>
        <p>3. 任务失败或取消时，未使用的冻结积分将按平台规则自动全额退还至您的积分账户。</p>
      </div>
    </el-dialog>

    <AssetPickerDialog v-model="pickerVisible" :max-select="4" @confirm="onPickAssets" />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { agentApi, assetApi, generationApi, modelApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useSiteStore } from '@/stores/site'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import TideIcon from '@/components/TideIcon.vue'

const router = useRouter()
const authStore = useAuthStore()
const siteStore = useSiteStore()

const workMode = ref<'create' | 'operate'>('create')
const promptInput = ref('')
const selectedSkill = ref('')
const agentMode = ref(true)
const autoCreateTask = ref(false)
const attachedAssets = ref<any[]>([])
const pickerVisible = ref(false)
const noticeDialog = ref(false)

const quickScenarios = [
  {
    icon: 'image',
    title: '淘宝爆款主图',
    desc: '棚拍光影 + 高点击构图',
    prompt: '为这款商品制作淘宝/天猫高点击白底与场景主图，自然棚拍柔光，主体居中占比 65%，顶部留白方便排版卖点',
  },
  {
    icon: 'sparkles',
    title: 'TikTok 模特套图',
    desc: '东南亚多平台风格套图',
    prompt: '为这款商品制作一套 TikTok Shop 印尼市场的宣传套图，包含主图、卖点图、生活场景图和模特展示图，清新高级简约风格',
  },
  {
    icon: 'book-open',
    title: '详情长图策划',
    desc: '分屏卖点与材质拆解',
    prompt: '规划一套 5 屏商品详情长图，依次覆盖首屏痛点、核心卖点、材质微距特写、使用场景对比和品质售后保障',
  },
  {
    icon: 'grid-agent',
    title: 'SKU 批量换色',
    desc: '锁定版型统一规格',
    prompt: '严格锁定原商品轮廓与细节材质，按统一光影背景批量生成多颜色 SKU 展示图，适配电商规格选择页',
  },
] as const
const fileInput = ref<HTMLInputElement>()
const sending = ref(false)
const launchingPlan = ref(false)

const skills = ref<any[]>([])
const templates = ref<any[]>([])
const imageModels = ref<any[]>([])
const selectedModelId = ref<number | undefined>(undefined)
const conversations = ref<any[]>([])
const currentConvNo = ref('')
const messages = ref<any[]>([])
const historyDrawer = ref(false)

const selectedSkillName = computed(() => skills.value.find((s) => s.code === selectedSkill.value)?.name || '')

async function init() {
  const [sk, tpls, models, convs] = await Promise.all([
    agentApi.skills(),
    generationApi.templates(),
    modelApi.available('image_gen'),
    agentApi.conversations(),
  ])
  skills.value = sk || []
  templates.value = tpls || []
  imageModels.value = models || []
  conversations.value = convs || []
  if (imageModels.value.length > 0) selectedModelId.value = imageModels.value[0].id
}

function onPlusCommand(cmd: string) {
  if (cmd === 'upload') fileInput.value?.click()
  else if (cmd === 'library') pickerVisible.value = true
}

async function onLocalFileChange(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  input.value = ''
  if (file.size > 30 * 1024 * 1024) {
    ElMessage.error('图片大小不能超过 30MB')
    return
  }
  const asset = await assetApi.upload(file, 'product')
  attachedAssets.value.push(asset)
  ElMessage.success('参考图已上传并引用')
}

function onPickAssets(list: any[]) {
  for (const a of list) {
    if (!attachedAssets.value.some((x) => x.id === a.id)) attachedAssets.value.push(a)
  }
}

function applyTemplate(tpl: any) {
  promptInput.value = tpl.prompt_content
  ElMessage.success(`已填入模板：${tpl.title}`)
}

async function sendChat() {
  if (!promptInput.value.trim()) return
  const text = promptInput.value.trim()
  messages.value.push({ role: 'user', content: text })
  promptInput.value = ''
  sending.value = true
  try {
    const res = await agentApi.chat({
      conversation_no: currentConvNo.value || undefined,
      message: text,
      mode: workMode.value,
      agent_mode: agentMode.value,
      auto_create_task: autoCreateTask.value,
      skill_code: selectedSkill.value || undefined,
      model_id: selectedModelId.value || undefined,
      asset_ids: attachedAssets.value.map((a) => a.id),
    })
    currentConvNo.value = res.conversation_no
    messages.value.push({
      role: 'assistant',
      content: res.reply,
      structured_plan: res.plan,
      linked_task_no: res.created_task?.task_no || null,
    })
    conversations.value = await agentApi.conversations()
    if (res.created_task) {
      ElMessage.success(`Agent 已自动创建异步生成任务 ${res.created_task.task_no}`)
      await authStore.fetchProfile()
    }
  } finally {
    sending.value = false
  }
}

async function launchPlanAsTask(plan: any) {
  launchingPlan.value = true
  try {
    const payload = {
      model_id: selectedModelId.value || undefined,
      prompt: plan.master_prompt,
      title: plan.task_title,
      input_asset_ids: attachedAssets.value.map((a) => a.id),
      resolution: plan.resolution || '1K',
      aspect_ratio: plan.aspect_ratio || '3:4',
      count: plan.image_count || 1,
      platform: plan.platform,
      market: plan.market,
      language: plan.language,
      style: plan.style,
      slots: plan.slots || [],
    }
    const taskType = plan.recommended_task_type || 'image_gen'
    const res =
      taskType === 'product_set'
        ? await generationApi.productSet(payload)
        : taskType === 'detail_page'
          ? await generationApi.detailPage(payload)
          : await generationApi.image(payload)
    ElMessage.success(`任务 ${res.task.task_no} 已提交队列！`)
    await authStore.fetchProfile()
    router.push('/tasks')
  } finally {
    launchingPlan.value = false
  }
}

function startNewChat() {
  currentConvNo.value = ''
  messages.value = []
  historyDrawer.value = false
}

async function loadConversation(no: string) {
  const detail = await agentApi.conversationDetail(no)
  currentConvNo.value = detail.conversation_no
  messages.value = detail.messages || []
  historyDrawer.value = false
}

async function removeConversation(no: string) {
  await agentApi.deleteConversation(no)
  conversations.value = conversations.value.filter((c) => c.conversation_no !== no)
  if (currentConvNo.value === no) {
    currentConvNo.value = ''
    messages.value = []
  }
}

function formatReply(text: string) {
  const escaped = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  return escaped
    .replace(/^###\s+(.+)$/gm, '<div class="font-semibold text-[#20232B] mt-2">$1</div>')
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/^&gt;\s*(.+)$/gm, '<div class="text-xs text-[#666E80] bg-[#F5F6F9] px-3 py-1.5 rounded-lg mt-2">$1</div>')
    .replace(/\n/g, '<br />')
}

onMounted(init)
</script>

<style scoped>
.tide-home-aura {
  background:
    radial-gradient(circle at 82% 24%, rgba(168, 178, 255, 0.22) 0%, rgba(255, 255, 255, 0) 42%),
    radial-gradient(circle at 60% 92%, rgba(126, 152, 255, 0.18) 0%, rgba(255, 255, 255, 0) 46%),
    radial-gradient(circle at 18% 72%, rgba(235, 198, 255, 0.16) 0%, rgba(255, 255, 255, 0) 40%),
    #fafbfd;
}
</style>

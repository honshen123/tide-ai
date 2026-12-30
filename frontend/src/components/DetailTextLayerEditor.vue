<template>
  <el-dialog
    :model-value="modelValue"
    title="详情长图 & 营销图在线文字图层编辑器"
    width="1060px"
    top="4vh"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
      <!-- 左侧：快捷添加 + 实时 Canvas 拖拽画布 -->
      <div class="lg:col-span-8 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 p-2.5 rounded-xl bg-[#F5F6F9] border border-[#E8EAF0]">
          <div class="flex flex-wrap items-center gap-1.5">
            <el-button size="small" type="primary" plain @click="addPresetLayer('title')">+ 主标题</el-button>
            <el-button size="small" plain @click="addPresetLayer('subtitle')">+ 卖点副标</el-button>
            <el-button size="small" plain @click="addPresetLayer('badge')">+ 促销角标</el-button>
            <el-button size="small" plain @click="addPresetLayer('price')">+ 价格贴纸</el-button>
          </div>
          <div class="flex items-center gap-1.5">
            <el-button size="small" text type="primary" @click="applyLayoutPreset('hero')">套用首屏排版</el-button>
            <el-button size="small" text type="primary" @click="applyLayoutPreset('promo')">套用大促排版</el-button>
          </div>
        </div>

        <div class="rounded-xl border border-[#E8EAF0] bg-[#1E222B] p-3 flex items-center justify-center min-h-[460px] max-h-[64vh] overflow-auto">
          <div v-if="loadingBg" class="text-xs text-slate-300">正在加载高清底图...</div>
          <canvas
            v-else
            ref="canvasRef"
            class="max-w-full max-h-[58vh] shadow-xl rounded cursor-move touch-none bg-white"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointerleave="onPointerUp"
          />
        </div>

        <div class="flex items-center justify-between text-[11px] text-[#6D7485]">
          <span>提示：点击画布中的文字即可选中并拖动位置；AI 只负责出干净底图，中文卖点与价格由矢量图层精准叠加，彻底杜绝乱码。</span>
          <span class="font-mono">画布：{{ canvasW }}×{{ canvasH }}px</span>
        </div>
      </div>

      <!-- 右侧：图层列表 + 属性面板 -->
      <div class="lg:col-span-4 space-y-3">
        <div class="rounded-xl border border-[#E8EAF0] bg-[#FAFBFD] p-3 space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-[#20232B]">文字图层 ({{ layers.length }})</span>
            <el-button v-if="layers.length > 0" size="small" text type="danger" @click="clearLayers">清空全部</el-button>
          </div>
          <div class="max-h-[120px] overflow-y-auto space-y-1">
            <div
              v-for="(layer, idx) in layers"
              :key="layer.id"
              class="flex items-center justify-between px-2.5 py-1.5 rounded-lg text-xs cursor-pointer border transition"
              :class="selectedId === layer.id ? 'bg-[#EEF2FF] border-[#405CFF] text-[#20232B]' : 'bg-white border-[#E8EAF0] text-[#5B6275]'"
              @click="selectLayer(layer.id)"
            >
              <span class="truncate flex-1">{{ idx + 1 }}. {{ layer.text.replace(/\n/g, ' ') }}</span>
              <el-button link type="danger" size="small" @click.stop="removeLayer(layer.id)">删</el-button>
            </div>
            <div v-if="layers.length === 0" class="text-[11px] text-[#9096A5] text-center py-3">
              点击左上角按钮添加主标题、卖点或价格贴纸
            </div>
          </div>
        </div>

        <div v-if="activeLayer" class="rounded-xl border border-[#E8EAF0] bg-white p-3.5 space-y-3 text-xs">
          <div class="flex items-center justify-between">
            <span class="font-semibold text-[#20232B]">图层样式设置</span>
            <div class="flex gap-1">
              <el-button size="small" plain @click="duplicateActive">复制</el-button>
              <el-button size="small" plain @click="moveActiveZ(1)">置顶</el-button>
            </div>
          </div>

          <div>
            <div class="text-[#5B6275] mb-1">文字内容（支持回车换行）</div>
            <el-input v-model="activeLayer.text" type="textarea" :rows="2" @input="renderCanvas()" />
          </div>

          <div class="grid grid-cols-2 gap-2">
            <div>
              <div class="text-[#5B6275] mb-1">字号 ({{ activeLayer.fontSize }}px)</div>
              <el-slider v-model="activeLayer.fontSize" :min="14" :max="96" @input="renderCanvas()" />
            </div>
            <div>
              <div class="text-[#5B6275] mb-1">对齐方式</div>
              <el-radio-group v-model="activeLayer.align" size="small" @change="renderCanvas()">
                <el-radio-button value="left">左</el-radio-button>
                <el-radio-button value="center">中</el-radio-button>
                <el-radio-button value="right">右</el-radio-button>
              </el-radio-group>
            </div>
          </div>

          <div class="grid grid-cols-3 gap-2 items-center">
            <div>
              <div class="text-[#5B6275] mb-1">文字颜色</div>
              <input v-model="activeLayer.color" type="color" class="w-full h-7 rounded cursor-pointer border" @input="renderCanvas()" />
            </div>
            <div>
              <div class="text-[#5B6275] mb-1">底框背景</div>
              <input v-model="activeLayer.bgColor" type="color" class="w-full h-7 rounded cursor-pointer border" @input="renderCanvas()" />
            </div>
            <div>
              <div class="text-[#5B6275] mb-1">描边颜色</div>
              <input v-model="activeLayer.strokeColor" type="color" class="w-full h-7 rounded cursor-pointer border" @input="renderCanvas()" />
            </div>
          </div>

          <div class="flex flex-wrap gap-3 pt-1">
            <el-checkbox v-model="activeLayer.bold" @change="renderCanvas()">加粗</el-checkbox>
            <el-checkbox v-model="activeLayer.showBg" @change="renderCanvas()">显示圆角底框</el-checkbox>
            <el-checkbox v-model="activeLayer.showStroke" @change="renderCanvas()">文字描边</el-checkbox>
            <el-checkbox v-model="activeLayer.shadow" @change="renderCanvas()">投影增强</el-checkbox>
          </div>
        </div>
        <div v-else class="rounded-xl border border-dashed border-[#D8DCE6] p-6 text-center text-xs text-[#9096A5]">
          在左侧画布点击任意文字图层即可调整样式
        </div>
      </div>
    </div>

    <template #footer>
      <div class="flex flex-wrap items-center justify-between gap-2 w-full">
        <span v-if="originalLoadError" class="text-xs text-red-600">{{ originalLoadError }}</span>
        <span v-else class="text-xs text-[#9096A5]">导出为无损 PNG，可直接上传至淘宝/抖音/TikTok Shop 详情页</span>
        <div class="flex items-center gap-2">
          <el-button @click="emit('update:modelValue', false)">关闭</el-button>
          <el-button plain :disabled="loadingBg || Boolean(originalLoadError)" @click="downloadPng">下载高清 PNG</el-button>
          <el-button type="primary" :loading="saving" :disabled="loadingBg || Boolean(originalLoadError)" @click="saveToAssetLibrary">保存至资产库</el-button>
        </div>
      </div>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { assetApi } from '@/api'

export interface TextLayer {
  id: string
  text: string
  x: number
  y: number
  fontSize: number
  bold: boolean
  color: string
  align: 'left' | 'center' | 'right'
  showBg: boolean
  bgColor: string
  paddingX: number
  paddingY: number
  radius: number
  showStroke: boolean
  strokeColor: string
  shadow: boolean
}

const props = withDefaults(
  defineProps<{
    modelValue: boolean
    assetId?: number | null
    imageUrl?: string
    defaultTitle?: string
    defaultSubtitle?: string
    defaultWidth?: number
    defaultHeight?: number
  }>(),
  {
    defaultWidth: 750,
    defaultHeight: 1000,
  }
)

const emit = defineEmits<{
  (e: 'update:modelValue', v: boolean): void
  (e: 'saved', asset: any): void
}>()

const canvasRef = ref<HTMLCanvasElement | null>(null)
const loadingBg = ref(false)
const originalLoadError = ref('')
const saving = ref(false)
const canvasW = ref(750)
const canvasH = ref(1000)
const layers = ref<TextLayer[]>([])
const selectedId = ref<string>('')

let bgImage: HTMLImageElement | null = null
let objectUrl = ''
let loadSeq = 0
let dragging = false
let dragOffsetX = 0
let dragOffsetY = 0
const layerBoxes = new Map<string, { x: number; y: number; w: number; h: number }>()

const activeLayer = computed(() => layers.value.find((l) => l.id === selectedId.value) || null)

function revokeBg() {
  if (objectUrl) {
    URL.revokeObjectURL(objectUrl)
    objectUrl = ''
  }
}

async function initEditor() {
  const seq = ++loadSeq
  revokeBg()
  bgImage = null
  originalLoadError.value = ''
  loadingBg.value = false
  layers.value = []
  selectedId.value = ''
  canvasW.value = props.defaultWidth || 750
  canvasH.value = props.defaultHeight || 1000

  let src = ''
  if (props.assetId) {
    loadingBg.value = true
    try {
      const resp = await fetch(`/api/v1/assets/${props.assetId}/preview?variant=original`, {
        headers: { Authorization: `Bearer ${localStorage.getItem('tide_access_token') || ''}` },
        cache: 'no-store',
      })
      if (seq !== loadSeq) return
      if (resp.ok) {
        const blob = await resp.blob()
        if (seq !== loadSeq) return
        objectUrl = URL.createObjectURL(blob)
        src = objectUrl
      } else {
        originalLoadError.value = '高清原图加载失败，为避免低清覆盖原图，已禁止保存，请关闭重试'
      }
    } catch {
      if (seq !== loadSeq) return
      originalLoadError.value = '高清原图加载失败，为避免低清覆盖原图，已禁止保存，请关闭重试'
    } finally {
      if (seq === loadSeq) {
        loadingBg.value = false
      }
    }
  } else if (props.imageUrl) {
    src = props.imageUrl
  }

  if (seq !== loadSeq) return

  if (src) {
    loadingBg.value = true
    await new Promise<void>((resolve) => {
      const img = new Image()
      img.crossOrigin = 'anonymous'
      img.onload = () => {
        if (seq === loadSeq) {
          bgImage = img
          canvasW.value = img.naturalWidth || 750
          canvasH.value = img.naturalHeight || 1000
        }
        resolve()
      }
      img.onerror = () => {
        if (seq === loadSeq && (props.assetId || props.imageUrl)) {
          originalLoadError.value = '高清原图解码失败，已禁止导出与保存，请关闭重试'
        }
        resolve()
      }
      img.src = src
    })
    if (seq !== loadSeq) return
    loadingBg.value = false
  }

  // 初始化默认主标题（如有传入）
  if (props.defaultTitle) {
    addPresetLayer('title', props.defaultTitle)
  }
  if (props.defaultSubtitle) {
    addPresetLayer('subtitle', props.defaultSubtitle)
  }

  await nextTick()
  if (seq !== loadSeq) return
  renderCanvas()
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      initEditor()
    } else {
      loadSeq++
      revokeBg()
    }
  },
  { immediate: true }
)

onBeforeUnmount(() => {
  loadSeq++
  revokeBg()
})

function makeId() {
  return 'lyr_' + Math.random().toString(36).slice(2, 9)
}

function addPresetLayer(kind: 'title' | 'subtitle' | 'badge' | 'price', customText?: string) {
  const cx = Math.round(canvasW.value / 2)
  const scale = Math.max(0.7, canvasW.value / 750)
  let layer: TextLayer
  if (kind === 'title') {
    layer = {
      id: makeId(),
      text: customText || '匠心品质 · 爆款升级',
      x: cx,
      y: Math.round(canvasH.value * 0.14),
      fontSize: Math.round(48 * scale),
      bold: true,
      color: '#FFFFFF',
      align: 'center',
      showBg: false,
      bgColor: '#1A1D24',
      paddingX: 20,
      paddingY: 10,
      radius: 12,
      showStroke: true,
      strokeColor: '#1A1D24',
      shadow: true,
    }
  } else if (kind === 'subtitle') {
    layer = {
      id: makeId(),
      text: customText || '精选优质面料 · 透气舒适不闷热',
      x: cx,
      y: Math.round(canvasH.value * 0.23),
      fontSize: Math.round(28 * scale),
      bold: false,
      color: '#FFFFFF',
      align: 'center',
      showBg: true,
      bgColor: '#20232B',
      paddingX: 22,
      paddingY: 10,
      radius: 24,
      showStroke: false,
      strokeColor: '#000000',
      shadow: false,
    }
  } else if (kind === 'badge') {
    layer = {
      id: makeId(),
      text: customText || '限时买一送一',
      x: Math.round(canvasW.value * 0.22),
      y: Math.round(canvasH.value * 0.08),
      fontSize: Math.round(24 * scale),
      bold: true,
      color: '#FFFFFF',
      align: 'center',
      showBg: true,
      bgColor: '#EF4444',
      paddingX: 18,
      paddingY: 8,
      radius: 20,
      showStroke: false,
      strokeColor: '#000000',
      shadow: true,
    }
  } else {
    layer = {
      id: makeId(),
      text: customText || '到手价 ¥199',
      x: Math.round(canvasW.value * 0.78),
      y: Math.round(canvasH.value * 0.88),
      fontSize: Math.round(38 * scale),
      bold: true,
      color: '#FFFFFF',
      align: 'center',
      showBg: true,
      bgColor: '#405CFF',
      paddingX: 24,
      paddingY: 12,
      radius: 16,
      showStroke: false,
      strokeColor: '#000000',
      shadow: true,
    }
  }
  layers.value.push(layer)
  selectedId.value = layer.id
  nextTick(renderCanvas)
}

function applyLayoutPreset(type: 'hero' | 'promo') {
  layers.value = []
  if (type === 'hero') {
    addPresetLayer('badge', '官方正品保障')
    addPresetLayer('title', props.defaultTitle || '高质感春季爆款')
    addPresetLayer('subtitle', props.defaultSubtitle || '立体剪裁 · 显瘦百搭 · 48小时闪电发货')
  } else {
    addPresetLayer('badge', '大促直降')
    addPresetLayer('title', props.defaultTitle || '限时福利 满减叠加')
    addPresetLayer('price', '活动价 ¥169')
  }
}

function selectLayer(id: string) {
  selectedId.value = id
  renderCanvas()
}

function removeLayer(id: string) {
  layers.value = layers.value.filter((l) => l.id !== id)
  if (selectedId.value === id) selectedId.value = layers.value[0]?.id || ''
  renderCanvas()
}

function clearLayers() {
  layers.value = []
  selectedId.value = ''
  renderCanvas()
}

function duplicateActive() {
  if (!activeLayer.value) return
  const copy: TextLayer = { ...activeLayer.value, id: makeId(), x: activeLayer.value.x + 24, y: activeLayer.value.y + 24 }
  layers.value.push(copy)
  selectedId.value = copy.id
  renderCanvas()
}

function moveActiveZ(dir: number) {
  const idx = layers.value.findIndex((l) => l.id === selectedId.value)
  if (idx < 0) return
  const [item] = layers.value.splice(idx, 1)
  if (dir > 0) layers.value.push(item)
  else layers.value.unshift(item)
  renderCanvas()
}

function drawRoundedRect(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number) {
  const radius = Math.min(r, w / 2, h / 2)
  ctx.beginPath()
  ctx.moveTo(x + radius, y)
  ctx.arcTo(x + w, y, x + w, y + h, radius)
  ctx.arcTo(x + w, y + h, x, y + h, radius)
  ctx.arcTo(x, y + h, x, y, radius)
  ctx.arcTo(x, y, x + w, y, radius)
  ctx.closePath()
}

function renderCanvas(includeSelection = true) {
  const canvas = canvasRef.value
  if (!canvas) return
  canvas.width = canvasW.value
  canvas.height = canvasH.value
  const ctx = canvas.getContext('2d')
  if (!ctx) return

  // 1. 绘制背景图或纯色底
  ctx.clearRect(0, 0, canvasW.value, canvasH.value)
  if (bgImage) {
    ctx.drawImage(bgImage, 0, 0, canvasW.value, canvasH.value)
  } else {
    const grad = ctx.createLinearGradient(0, 0, 0, canvasH.value)
    grad.addColorStop(0, '#F4F6FF')
    grad.addColorStop(1, '#E8ECF8')
    ctx.fillStyle = grad
    ctx.fillRect(0, 0, canvasW.value, canvasH.value)
  }

  // 2. 逐层绘制文字与底框
  layerBoxes.clear()
  for (const l of layers.value) {
    ctx.save()
    ctx.font = `${l.bold ? '700' : '400'} ${l.fontSize}px "PingFang SC", "Microsoft YaHei", "Helvetica Neue", sans-serif`
    ctx.textBaseline = 'top'
    ctx.textAlign = l.align

    const lines = (l.text || ' ').split('\n')
    const lineHeight = Math.round(l.fontSize * 1.28)
    let maxW = 0
    for (const line of lines) {
      maxW = Math.max(maxW, ctx.measureText(line).width)
    }
    const textH = lines.length * lineHeight
    const boxW = maxW + (l.showBg ? l.paddingX * 2 : 16)
    const boxH = textH + (l.showBg ? l.paddingY * 2 : 10)

    let boxX = l.x - boxW / 2
    if (l.align === 'left') boxX = l.x - (l.showBg ? l.paddingX : 8)
    else if (l.align === 'right') boxX = l.x - boxW + (l.showBg ? l.paddingX : 8)
    const boxY = l.y - boxH / 2
    layerBoxes.set(l.id, { x: boxX, y: boxY, w: boxW, h: boxH })

    if (l.showBg) {
      if (l.shadow) {
        ctx.shadowColor = 'rgba(0,0,0,0.22)'
        ctx.shadowBlur = 14
        ctx.shadowOffsetY = 4
      }
      ctx.fillStyle = l.bgColor
      drawRoundedRect(ctx, boxX, boxY, boxW, boxH, l.radius)
      ctx.fill()
      ctx.shadowColor = 'transparent'
    }

    if (l.shadow && !l.showBg) {
      ctx.shadowColor = 'rgba(0,0,0,0.38)'
      ctx.shadowBlur = 10
      ctx.shadowOffsetY = 3
    }

    const startY = boxY + (l.showBg ? l.paddingY : 5)
    let textX = boxX + boxW / 2
    if (l.align === 'left') textX = boxX + (l.showBg ? l.paddingX : 8)
    else if (l.align === 'right') textX = boxX + boxW - (l.showBg ? l.paddingX : 8)

    lines.forEach((line, idx) => {
      const y = startY + idx * lineHeight
      if (l.showStroke) {
        ctx.lineWidth = Math.max(2, Math.round(l.fontSize * 0.08))
        ctx.strokeStyle = l.strokeColor
        ctx.lineJoin = 'round'
        ctx.strokeText(line, textX, y)
      }
      ctx.fillStyle = l.color
      ctx.fillText(line, textX, y)
    })

    if (includeSelection && l.id === selectedId.value) {
      ctx.shadowColor = 'transparent'
      ctx.strokeStyle = '#405CFF'
      ctx.lineWidth = 2
      ctx.setLineDash([6, 4])
      ctx.strokeRect(boxX - 4, boxY - 4, boxW + 8, boxH + 8)
    }
    ctx.restore()
  }
}

function getCanvasCoords(e: PointerEvent) {
  const canvas = canvasRef.value!
  const rect = canvas.getBoundingClientRect()
  return {
    x: ((e.clientX - rect.left) * canvas.width) / (rect.width || 1),
    y: ((e.clientY - rect.top) * canvas.height) / (rect.height || 1),
  }
}

function onPointerDown(e: PointerEvent) {
  const pt = getCanvasCoords(e)
  // 从顶层往下命中检测
  for (let i = layers.value.length - 1; i >= 0; i--) {
    const l = layers.value[i]
    const box = layerBoxes.get(l.id)
    if (box && pt.x >= box.x - 6 && pt.x <= box.x + box.w + 6 && pt.y >= box.y - 6 && pt.y <= box.y + box.h + 6) {
      selectedId.value = l.id
      dragging = true
      dragOffsetX = pt.x - l.x
      dragOffsetY = pt.y - l.y
      renderCanvas()
      return
    }
  }
  selectedId.value = ''
  renderCanvas()
}

function onPointerMove(e: PointerEvent) {
  if (!dragging || !activeLayer.value) return
  const pt = getCanvasCoords(e)
  activeLayer.value.x = Math.round(pt.x - dragOffsetX)
  activeLayer.value.y = Math.round(pt.y - dragOffsetY)
  renderCanvas()
}

function onPointerUp() {
  dragging = false
}

async function exportCleanPngBlob(): Promise<Blob | null> {
  const canvas = canvasRef.value
  if (!canvas) return null
  renderCanvas(false)
  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'))
  renderCanvas(true)
  return blob
}

async function downloadPng() {
  if (loadingBg.value || originalLoadError.value || ((props.assetId || props.imageUrl) && !bgImage)) {
    ElMessage.error(originalLoadError.value || '高清底图尚未就绪，暂不能导出')
    return
  }
  const blob = await exportCleanPngBlob()
  if (!blob) {
    ElMessage.error('导出 PNG 失败，请重试')
    return
  }
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `tide_detail_edited_${Date.now()}.png`
  a.click()
  URL.revokeObjectURL(url)
  ElMessage.success('高清图文 PNG 已开始下载')
}

async function saveToAssetLibrary() {
  if (loadingBg.value || originalLoadError.value || ((props.assetId || props.imageUrl) && !bgImage)) {
    ElMessage.error(originalLoadError.value || '高清原图尚未就绪，暂不能保存覆盖')
    return
  }
  saving.value = true
  try {
    const blob = await exportCleanPngBlob()
    if (!blob) {
      ElMessage.error('导出画布失败')
      return
    }
    const file = new File([blob], `tide_edited_${Date.now()}.png`, { type: 'image/png' })
    const saved = await assetApi.upload(file, 'detail_page')
    ElMessage.success('已保存至素材资产库（详情长图分类）')
    emit('saved', saved)
    emit('update:modelValue', false)
  } finally {
    saving.value = false
  }
}
</script>

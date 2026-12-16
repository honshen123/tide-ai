<template>
  <el-dialog
    :model-value="modelValue"
    title="局部重绘（Canvas 蒙版编辑器）"
    width="760px"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="space-y-3">
      <!-- 顶部画笔工具栏 -->
      <div class="flex flex-wrap items-center justify-between gap-2 p-2.5 rounded-xl bg-[#F5F6F9] border border-[#E8EAF0] text-xs">
        <div class="flex items-center gap-2">
          <el-radio-group v-model="toolMode" size="small">
            <el-radio-button value="brush">画笔涂抹</el-radio-button>
            <el-radio-button value="eraser">橡皮擦</el-radio-button>
          </el-radio-group>
          <span class="text-[#5B6275] ml-2">粗细</span>
          <el-slider v-model="brushSize" :min="8" :max="80" style="width: 110px" />
          <span class="font-mono text-[#20232B] w-8">{{ brushSize }}px</span>
        </div>
        <div class="flex items-center gap-1.5">
          <el-button size="small" plain :disabled="undoStack.length === 0" @click="undoStroke">撤销</el-button>
          <el-button size="small" plain @click="invertMask">反选区域</el-button>
          <el-button size="small" plain type="danger" @click="clearMask">清空蒙版</el-button>
        </div>
      </div>

      <!-- 画布区域：自动贴合图片真实比例 -->
      <div class="relative rounded-xl border border-[#E8EAF0] bg-[#1E222B] flex items-center justify-center min-h-[340px] max-h-[440px] overflow-hidden p-2">
        <div v-if="loadingImage" class="text-xs text-slate-300">正在加载高清原图...</div>
        <div v-else class="relative inline-block leading-none select-none">
          <img
            ref="imgRef"
            :src="resolvedSrc"
            class="max-h-[410px] max-w-[680px] block pointer-events-none select-none"
            @load="onImageLoaded"
          />
          <canvas
            ref="canvasRef"
            class="absolute inset-0 w-full h-full cursor-crosshair touch-none"
            @pointerdown="startDraw"
            @pointermove="onDraw"
            @pointerup="endDraw"
            @pointercancel="endDraw"
            @pointerleave="endDraw"
          />
        </div>
      </div>

      <div class="flex items-center justify-between text-[11px] text-[#6D7485]">
        <span>提示：红色半透明区域代表需要 AI 重绘的部分；点击「反选区域」可快速保护商品主体并替换整个背景。</span>
        <span v-if="naturalWidth > 0" class="font-mono">输出蒙版分辨率：{{ naturalWidth }}×{{ naturalHeight }}</span>
      </div>

      <el-input
        v-model="prompt"
        type="textarea"
        :rows="2"
        placeholder="描述涂抹区域要替换为的新内容（例如：将背景替换为柔和自然光大理石展台，保留商品主体与阴影细节）"
      />
    </div>

    <template #footer>
      <el-button @click="emit('update:modelValue', false)">取消</el-button>
      <el-button type="primary" :loading="submitting" @click="handleSubmit">提交局部重绘任务</el-button>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { ElMessage } from 'element-plus'

const props = defineProps<{
  modelValue: boolean
  assetId?: number | null
  imageUrl?: string
  defaultPrompt?: string
  submitting?: boolean
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', v: boolean): void
  (e: 'submit', payload: { maskFile: File; prompt: string }): void
}>()

const toolMode = ref<'brush' | 'eraser'>('brush')
const brushSize = ref(28)
const prompt = ref('')
const loadingImage = ref(false)
const resolvedSrc = ref('')
const naturalWidth = ref(0)
const naturalHeight = ref(0)

const imgRef = ref<HTMLImageElement | null>(null)
const canvasRef = ref<HTMLCanvasElement | null>(null)
const undoStack = ref<ImageData[]>([])
let drawing = false
let hasDrawn = false
let lastX = 0
let lastY = 0
let objectUrl = ''

function revokeObjectUrl() {
  if (objectUrl) {
    URL.revokeObjectURL(objectUrl)
    objectUrl = ''
  }
}

async function loadTargetImage() {
  revokeObjectUrl()
  resolvedSrc.value = ''
  undoStack.value = []
  hasDrawn = false
  naturalWidth.value = 0
  naturalHeight.value = 0
  prompt.value = props.defaultPrompt || ''

  if (props.assetId) {
    loadingImage.value = true
    try {
      const resp = await fetch(`/api/v1/assets/${props.assetId}/preview?variant=preview`, {
        headers: { Authorization: `Bearer ${localStorage.getItem('tide_access_token') || ''}` },
        cache: 'no-store',
      })
      if (resp.ok) {
        const blob = await resp.blob()
        objectUrl = URL.createObjectURL(blob)
        resolvedSrc.value = objectUrl
        return
      }
    } catch {
      // fallback to imageUrl
    } finally {
      loadingImage.value = false
    }
  }
  resolvedSrc.value = props.imageUrl || ''
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) loadTargetImage()
    else revokeObjectUrl()
  },
  { immediate: true }
)

onBeforeUnmount(revokeObjectUrl)

function onImageLoaded() {
  const img = imgRef.value
  const canvas = canvasRef.value
  if (!img || !canvas) return
  naturalWidth.value = img.naturalWidth || 1024
  naturalHeight.value = img.naturalHeight || 1024
  canvas.width = img.clientWidth || 480
  canvas.height = img.clientHeight || 360
  const ctx = canvas.getContext('2d')
  ctx?.clearRect(0, 0, canvas.width, canvas.height)
  undoStack.value = []
  hasDrawn = false
}

function pushUndoSnapshot() {
  const canvas = canvasRef.value
  const ctx = canvas?.getContext('2d')
  if (!canvas || !ctx || canvas.width === 0 || canvas.height === 0) return
  const snap = ctx.getImageData(0, 0, canvas.width, canvas.height)
  undoStack.value.push(snap)
  if (undoStack.value.length > 20) undoStack.value.shift()
}

function undoStroke() {
  const canvas = canvasRef.value
  const ctx = canvas?.getContext('2d')
  if (!canvas || !ctx || undoStack.value.length === 0) return
  const prev = undoStack.value.pop()!
  ctx.putImageData(prev, 0, 0)
}

function getCanvasPoint(e: PointerEvent) {
  const canvas = canvasRef.value!
  const rect = canvas.getBoundingClientRect()
  const scaleX = canvas.width / (rect.width || 1)
  const scaleY = canvas.height / (rect.height || 1)
  return {
    x: (e.clientX - rect.left) * scaleX,
    y: (e.clientY - rect.top) * scaleY,
  }
}

function drawSegment(x1: number, y1: number, x2: number, y2: number) {
  const canvas = canvasRef.value
  const ctx = canvas?.getContext('2d')
  if (!canvas || !ctx) return
  ctx.save()
  ctx.lineCap = 'round'
  ctx.lineJoin = 'round'
  ctx.lineWidth = brushSize.value
  if (toolMode.value === 'eraser') {
    ctx.globalCompositeOperation = 'destination-out'
    ctx.strokeStyle = 'rgba(0,0,0,1)'
  } else {
    ctx.globalCompositeOperation = 'source-over'
    ctx.strokeStyle = 'rgba(239, 68, 68, 0.58)'
  }
  ctx.beginPath()
  ctx.moveTo(x1, y1)
  ctx.lineTo(x2, y2)
  ctx.stroke()
  ctx.restore()
}

function startDraw(e: PointerEvent) {
  const canvas = canvasRef.value
  if (!canvas) return
  pushUndoSnapshot()
  drawing = true
  hasDrawn = true
  const pt = getCanvasPoint(e)
  lastX = pt.x
  lastY = pt.y
  drawSegment(pt.x, pt.y, pt.x + 0.1, pt.y + 0.1)
}

function onDraw(e: PointerEvent) {
  if (!drawing) return
  const pt = getCanvasPoint(e)
  drawSegment(lastX, lastY, pt.x, pt.y)
  lastX = pt.x
  lastY = pt.y
}

function endDraw() {
  drawing = false
}

function clearMask() {
  const canvas = canvasRef.value
  const ctx = canvas?.getContext('2d')
  if (!canvas || !ctx) return
  pushUndoSnapshot()
  ctx.clearRect(0, 0, canvas.width, canvas.height)
  hasDrawn = false
}

function invertMask() {
  const canvas = canvasRef.value
  const ctx = canvas?.getContext('2d')
  if (!canvas || !ctx || canvas.width === 0 || canvas.height === 0) return
  pushUndoSnapshot()
  const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height)
  const d = imgData.data
  for (let i = 0; i < d.length; i += 4) {
    const painted = d[i + 3] > 20
    if (painted) {
      d[i] = 0
      d[i + 1] = 0
      d[i + 2] = 0
      d[i + 3] = 0
    } else {
      d[i] = 239
      d[i + 1] = 68
      d[i + 2] = 68
      d[i + 3] = 148
    }
  }
  ctx.putImageData(imgData, 0, 0)
  hasDrawn = true
}

/**
 * 导出标准黑白蒙版 PNG（白色=需要重绘区域，黑色=保持原图区域），尺寸严格对齐原图自然分辨率
 */
async function exportBinaryMaskFile(): Promise<File | null> {
  const srcCanvas = canvasRef.value
  if (!srcCanvas || srcCanvas.width === 0 || srcCanvas.height === 0) return null

  const outW = naturalWidth.value || srcCanvas.width
  const outH = naturalHeight.value || srcCanvas.height
  const out = document.createElement('canvas')
  out.width = outW
  out.height = outH
  const octx = out.getContext('2d')
  if (!octx) return null

  // 先将涂抹层缩放到自然分辨率，然后二值化为标准黑白蒙版
  octx.drawImage(srcCanvas, 0, 0, outW, outH)
  const data = octx.getImageData(0, 0, outW, outH)
  const px = data.data
  let paintedPixels = 0
  for (let i = 0; i < px.length; i += 4) {
    if (px[i + 3] > 16) {
      px[i] = 255
      px[i + 1] = 255
      px[i + 2] = 255
      px[i + 3] = 255
      paintedPixels++
    } else {
      px[i] = 0
      px[i + 1] = 0
      px[i + 2] = 0
      px[i + 3] = 255
    }
  }
  if (paintedPixels === 0) return null
  octx.putImageData(data, 0, 0)

  const blob = await new Promise<Blob | null>((resolve) => out.toBlob(resolve, 'image/png'))
  if (!blob) return null
  return new File([blob], `inpaint_mask_${Date.now()}.png`, { type: 'image/png' })
}

async function handleSubmit() {
  if (!prompt.value.trim()) {
    ElMessage.warning('请描述涂抹区域要替换为的新内容')
    return
  }
  const maskFile = await exportBinaryMaskFile()
  if (!maskFile || !hasDrawn) {
    ElMessage.warning('请先用画笔在图片上涂抹需要局部重绘的区域')
    return
  }
  emit('submit', { maskFile, prompt: prompt.value.trim() })
}
</script>

export type TextAlign = 'left' | 'center' | 'right'
export type TextLayerKind = 'title' | 'subtitle' | 'badge' | 'price' | 'custom'
export type OverflowSide = 'left' | 'right' | 'top' | 'bottom'

export interface TextLayer {
  id: string
  kind?: TextLayerKind
  text: string
  x: number
  y: number
  fontSize: number
  maxWidth?: number
  lineHeightRatio?: number
  bold: boolean
  color: string
  align: TextAlign
  showBg: boolean
  bgColor: string
  paddingX: number
  paddingY: number
  radius: number
  showStroke: boolean
  strokeColor: string
  shadow: boolean
}

export interface CanvasSafeArea {
  canvasWidth: number
  canvasHeight: number
  marginX: number
  marginY: number
  left: number
  top: number
  right: number
  bottom: number
  contentWidth: number
  contentHeight: number
}

export interface LayerLayoutMetrics {
  lines: string[]
  lineHeight: number
  maxLineWidth: number
  textHeight: number
  boxX: number
  boxY: number
  boxW: number
  boxH: number
  textX: number
  startY: number
  padX: number
  padY: number
  strokeExtra: number
  effectiveMaxWidth: number
  maxTextWidth: number
}

export interface LayerOverflowInfo {
  layerId: string
  layerIndex: number
  label: string
  previewText: string
  outOfSafeArea: boolean
  outOfCanvas: boolean
  overflowSides: OverflowSide[]
  box: { x: number; y: number; w: number; h: number }
}

export interface FitLayerOptions {
  minFontSize?: number
  maxLines?: number
  maxWidth?: number
}

export type TextMeasureFn = (text: string, fontSize: number, bold: boolean) => number

export const DEFAULT_FONT_FAMILY = '"PingFang SC", "Microsoft YaHei", "Helvetica Neue", sans-serif'

export const LAYER_KIND_DEFAULTS: Record<TextLayerKind, { label: string; minFontSize: number; maxLines: number; maxWidthRatio: number }> = {
  title: { label: '主标题', minFontSize: 24, maxLines: 3, maxWidthRatio: 1 },
  subtitle: { label: '卖点副标', minFontSize: 16, maxLines: 3, maxWidthRatio: 1 },
  badge: { label: '促销角标', minFontSize: 16, maxLines: 2, maxWidthRatio: 0.65 },
  price: { label: '价格贴纸', minFontSize: 20, maxLines: 2, maxWidthRatio: 0.65 },
  custom: { label: '文字图层', minFontSize: 16, maxLines: 4, maxWidthRatio: 1 },
}

export function buildCanvasFont(fontSize: number, bold: boolean): string {
  return `${bold ? '700' : '400'} ${fontSize}px ${DEFAULT_FONT_FAMILY}`
}

const TITLE_PREFIX_KEYWORDS = ['复验', '测试', '验证', '推荐', '爆款', '新品', '主图', '详情', '标题', '主题', '系列', '首屏', '活动', '热卖']

/**
 * 从较长的商品名+卖点描述中提取适合作为首屏主标题的精简短语。
 * 例如：「V3 商家复验：保温随行杯 500ml，双层隔热、通勤便携」 -> 「保温随行杯 500ml」
 */
export function extractConciseTitle(rawTitle: string, maxLength?: number): string {
  const cleaned = (rawTitle || '')
    .replace(/\r\n/g, '\n')
    .replace(/^\s*(?:\[[^\]]{1,16}\]|【[^】]{1,16}】)\s*/, '')
    .trim()

  if (!cleaned) return ''

  // 取首个非空行
  const firstLine =
    cleaned
      .split('\n')
      .map((s) => s.trim())
      .find(Boolean) || ''

  // 按卖点分隔符（逗号、顿号、分号、竖线、破折号等）截取核心短语
  const clauses = firstLine
    .split(/[，,、；;|｜]|——|--/)
    .map((s) => s.trim())
    .filter(Boolean)

  let candidate = clauses[0] || firstLine

  // 处理冒号前缀（如「V3 商家复验：保温随行杯 500ml」或「保温随行杯：双层隔热」）
  const colonMatch = candidate.match(/^([^：:]+)[：:](.+)$/)
  if (colonMatch) {
    const before = colonMatch[1].trim()
    const after = colonMatch[2].trim()
    const beforeLooksLikePrefix =
      before.length <= 8 ||
      TITLE_PREFIX_KEYWORDS.some((kw) => before.includes(kw)) ||
      /^[A-Za-z0-9\s_-]+$/.test(before)

    if (after && beforeLooksLikePrefix && after.length >= 2) {
      candidate = after
    } else if (before) {
      candidate = before
    }
  }

  // 合并多余空格
  candidate = candidate.replace(/\s+/g, ' ').trim()

  if (typeof maxLength !== 'number') {
    return candidate
  }

  const limit = Math.max(4, Math.round(maxLength))
  const chars = Array.from(candidate)
  if (chars.length <= limit) {
    return candidate
  }

  // 在不拆断末尾英文/数字单位的前提下裁剪
  let truncated = chars.slice(0, limit).join('').trim()
  const nextChar = chars[limit]
  if (nextChar && /[A-Za-z0-9]/.test(nextChar) && /[A-Za-z0-9]$/.test(truncated)) {
    const withoutPartialToken = truncated.replace(/[A-Za-z0-9._%+-]+$/, '').trim()
    if (Array.from(withoutPartialToken).length >= Math.max(4, Math.floor(limit * 0.5))) {
      truncated = withoutPartialToken
    }
  }

  return truncated.replace(/[：:，,、；;|｜·\-]+$/, '').trim() || chars.slice(0, limit).join('')
}

/**
 * 计算画布安全边距与可用内容区域：
 * - 左右安全边距 >= 40px 且不低于画布宽度的 6%
 * - 上下安全边距 >= 36px 且不低于画布高度的 4%
 */
export function getCanvasSafeArea(canvasWidth: number, canvasHeight: number): CanvasSafeArea {
  const safeW = Math.max(120, Math.round(canvasWidth || 750))
  const safeH = Math.max(120, Math.round(canvasHeight || 1000))

  const rawMarginX = Math.max(40, Math.round(safeW * 0.06))
  const rawMarginY = Math.max(36, Math.round(safeH * 0.04))

  const marginX = Math.min(rawMarginX, Math.floor(safeW * 0.2))
  const marginY = Math.min(rawMarginY, Math.floor(safeH * 0.2))

  const left = marginX
  const top = marginY
  const right = safeW - marginX
  const bottom = safeH - marginY

  return {
    canvasWidth: safeW,
    canvasHeight: safeH,
    marginX,
    marginY,
    left,
    top,
    right,
    bottom,
    contentWidth: Math.max(40, right - left),
    contentHeight: Math.max(40, bottom - top),
  }
}

/**
 * 无 Canvas measureText 或测试环境下的字符宽度估算回退
 */
export function estimateTextWidth(text: string, fontSize: number, bold: boolean): number {
  if (!text) return 0
  let units = 0
  for (const ch of text) {
    const code = ch.codePointAt(0) || 0
    if (ch === ' ' || ch === '\t') {
      units += 0.34
    } else if (
      (code >= 0x4e00 && code <= 0x9fff) ||
      (code >= 0x3000 && code <= 0x303f) ||
      (code >= 0xff00 && code <= 0xffef) ||
      (code >= 0x3400 && code <= 0x4dbf)
    ) {
      units += 1.0
    } else if (/[A-Z]/.test(ch)) {
      units += 0.68
    } else if (/[a-z0-9]/.test(ch)) {
      units += 0.56
    } else if (/[.,:;!|'"`()\[\]{}\/\\-]/.test(ch)) {
      units += 0.36
    } else {
      units += 0.72
    }
  }
  const boldFactor = bold ? 1.06 : 1
  return units * fontSize * boldFactor
}

/**
 * 构建文本宽度测量函数：优先使用真实 Canvas 2D measureText，
 * 若在无头测试环境中 measureText 不可用或返回 0，则自动回退到字符宽度估算。
 */
export function createTextMeasurer(ctx?: CanvasRenderingContext2D | null): TextMeasureFn {
  let canUseCanvasMeasure = false
  if (ctx && typeof ctx.measureText === 'function') {
    try {
      ctx.save()
      ctx.font = buildCanvasFont(24, false)
      const probe24 = ctx.measureText('测').width
      ctx.font = buildCanvasFont(48, false)
      const probe48 = ctx.measureText('测').width
      ctx.restore()
      canUseCanvasMeasure =
        Number.isFinite(probe24) &&
        Number.isFinite(probe48) &&
        probe24 >= 12 &&
        probe48 > probe24 * 1.4
    } catch {
      canUseCanvasMeasure = false
    }
  }

  if (!canUseCanvasMeasure || !ctx) {
    return estimateTextWidth
  }

  return (text: string, fontSize: number, bold: boolean): number => {
    if (!text) return 0
    ctx.save()
    ctx.font = buildCanvasFont(fontSize, bold)
    const width = ctx.measureText(text).width
    ctx.restore()
    if (!Number.isFinite(width) || width <= 0) {
      return estimateTextWidth(text, fontSize, bold)
    }
    return width
  }
}

function tokenizeForWrap(paragraph: string): string[] {
  const tokens: string[] = []
  let asciiBuf = ''

  const flushAscii = () => {
    if (asciiBuf) {
      tokens.push(asciiBuf)
      asciiBuf = ''
    }
  }

  for (const ch of paragraph) {
    if (/[A-Za-z0-9._%+-]/.test(ch)) {
      asciiBuf += ch
    } else {
      flushAscii()
      tokens.push(ch)
    }
  }
  flushAscii()
  return tokens
}

function breakLongTokenByChar(
  token: string,
  maxTextWidth: number,
  fontSize: number,
  bold: boolean,
  measure: TextMeasureFn
): string[] {
  const parts: string[] = []
  let current = ''
  for (const ch of token) {
    const next = current + ch
    if (current && measure(next, fontSize, bold) > maxTextWidth) {
      parts.push(current)
      current = ch
    } else {
      current = next
    }
  }
  if (current) parts.push(current)
  return parts
}

/**
 * 按最大像素宽度自动换行，兼容显式换行符 \n 与中英文混排
 */
export function wrapTextLines(
  text: string,
  maxTextWidth: number,
  fontSize: number,
  bold: boolean,
  measure: TextMeasureFn = estimateTextWidth
): string[] {
  const safeMaxWidth = Math.max(fontSize, maxTextWidth)
  const normalized = (text ?? '').replace(/\r\n/g, '\n')
  if (!normalized) return [' ']

  const paragraphs = normalized.split('\n')
  const result: string[] = []

  for (const paragraph of paragraphs) {
    if (paragraph.length === 0) {
      result.push('')
      continue
    }

    if (measure(paragraph, fontSize, bold) <= safeMaxWidth) {
      result.push(paragraph)
      continue
    }

    const tokens = tokenizeForWrap(paragraph)
    let currentLine = ''

    for (const token of tokens) {
      // 新行行首忽略纯空格
      if (!currentLine && token === ' ') {
        continue
      }

      const candidate = currentLine + token
      if (measure(candidate, fontSize, bold) <= safeMaxWidth) {
        currentLine = candidate
        continue
      }

      if (currentLine) {
        result.push(currentLine.trimEnd())
        currentLine = ''
      }

      if (token === ' ') {
        continue
      }

      if (measure(token, fontSize, bold) <= safeMaxWidth) {
        currentLine = token
      } else {
        const broken = breakLongTokenByChar(token, safeMaxWidth, fontSize, bold, measure)
        for (let i = 0; i < broken.length - 1; i++) {
          result.push(broken[i])
        }
        currentLine = broken[broken.length - 1] || ''
      }
    }

    if (currentLine) {
      result.push(currentLine.trimEnd())
    }
  }

  return result.length > 0 ? result : [' ']
}

export function getLayerKindLabel(kind?: TextLayerKind): string {
  return LAYER_KIND_DEFAULTS[kind || 'custom']?.label || '文字图层'
}

/**
 * 计算单个文字图层的统一排版结果（预览与导出必须共享此结果）
 */
export function computeLayerLayout(
  layer: TextLayer,
  canvasWidth: number,
  canvasHeight: number,
  measure: TextMeasureFn = estimateTextWidth
): LayerLayoutMetrics {
  const safeArea = getCanvasSafeArea(canvasWidth, canvasHeight)
  const padX = layer.showBg ? layer.paddingX : 8
  const padY = layer.showBg ? layer.paddingY : 5
  const strokeExtra = layer.showStroke ? Math.max(2, Math.round(layer.fontSize * 0.08)) : 0

  const requestedMaxBoxW = layer.maxWidth && layer.maxWidth > 0 ? layer.maxWidth : safeArea.contentWidth
  const effectiveMaxWidth = Math.max(
    Math.min(120, safeArea.contentWidth),
    Math.min(requestedMaxBoxW, safeArea.contentWidth)
  )
  const maxTextWidth = Math.max(layer.fontSize, effectiveMaxWidth - padX * 2 - strokeExtra)

  const lines = wrapTextLines(layer.text, maxTextWidth, layer.fontSize, layer.bold, measure)
  const lineHeight = Math.round(layer.fontSize * (layer.lineHeightRatio || 1.28))

  let maxLineWidth = 0
  for (const line of lines) {
    maxLineWidth = Math.max(maxLineWidth, measure(line, layer.fontSize, layer.bold))
  }

  const textHeight = Math.max(lineHeight, lines.length * lineHeight)
  const boxW = Math.ceil(maxLineWidth + padX * 2 + strokeExtra)
  const boxH = Math.ceil(textHeight + padY * 2)

  let boxX = layer.x - boxW / 2
  if (layer.align === 'left') {
    boxX = layer.x - padX - strokeExtra / 2
  } else if (layer.align === 'right') {
    boxX = layer.x - boxW + padX + strokeExtra / 2
  }
  const boxY = layer.y - boxH / 2
  const startY = boxY + padY
  let textX = boxX + boxW / 2
  if (layer.align === 'left') {
    textX = boxX + padX + strokeExtra / 2
  } else if (layer.align === 'right') {
    textX = boxX + boxW - padX - strokeExtra / 2
  }

  return {
    lines,
    lineHeight,
    maxLineWidth,
    textHeight,
    boxX,
    boxY,
    boxW,
    boxH,
    textX,
    startY,
    padX,
    padY,
    strokeExtra,
    effectiveMaxWidth,
    maxTextWidth,
  }
}

/**
 * 拖拽时将图层包围盒限位在画布可视范围内（避免拖丢出画布），
 * 并在接近安全区边缘时自动吸附至安全区边界。
 */
export function clampLayerPositionToCanvas(
  layer: TextLayer,
  canvasWidth: number,
  canvasHeight: number,
  measure: TextMeasureFn = estimateTextWidth,
  snapThreshold = 10
): TextLayer {
  const safeArea = getCanvasSafeArea(canvasWidth, canvasHeight)
  const metrics = computeLayerLayout(layer, canvasWidth, canvasHeight, measure)

  let nextX = layer.x
  let nextY = layer.y

  // 1. 严格限制不超出画布可视范围
  if (metrics.boxW >= safeArea.canvasWidth) {
    const targetBoxX = (safeArea.canvasWidth - metrics.boxW) / 2
    nextX += targetBoxX - metrics.boxX
  } else {
    let targetBoxX = metrics.boxX
    if (targetBoxX < 0) {
      targetBoxX = 0
    } else if (targetBoxX + metrics.boxW > safeArea.canvasWidth) {
      targetBoxX = safeArea.canvasWidth - metrics.boxW
    }

    // 接近安全区左右边界时自动吸附
    if (snapThreshold > 0 && metrics.boxW <= safeArea.contentWidth) {
      if (Math.abs(targetBoxX - safeArea.left) <= snapThreshold) {
        targetBoxX = safeArea.left
      } else if (Math.abs(targetBoxX + metrics.boxW - safeArea.right) <= snapThreshold) {
        targetBoxX = safeArea.right - metrics.boxW
      }
    }
    nextX += targetBoxX - metrics.boxX
  }

  if (metrics.boxH >= safeArea.canvasHeight) {
    const targetBoxY = (safeArea.canvasHeight - metrics.boxH) / 2
    nextY += targetBoxY - metrics.boxY
  } else {
    let targetBoxY = metrics.boxY
    if (targetBoxY < 0) {
      targetBoxY = 0
    } else if (targetBoxY + metrics.boxH > safeArea.canvasHeight) {
      targetBoxY = safeArea.canvasHeight - metrics.boxH
    }

    // 接近安全区上下边界时自动吸附
    if (snapThreshold > 0 && metrics.boxH <= safeArea.contentHeight) {
      if (Math.abs(targetBoxY - safeArea.top) <= snapThreshold) {
        targetBoxY = safeArea.top
      } else if (Math.abs(targetBoxY + metrics.boxH - safeArea.bottom) <= snapThreshold) {
        targetBoxY = safeArea.bottom - metrics.boxH
      }
    }
    nextY += targetBoxY - metrics.boxY
  }

  return {
    ...layer,
    x: Math.round(nextX),
    y: Math.round(nextY),
  }
}

/**
 * 将文字图层位置约束在画布安全区内（保持对齐锚点语义不变）
 */
export function clampLayerPositionToSafeArea(
  layer: TextLayer,
  canvasWidth: number,
  canvasHeight: number,
  measure: TextMeasureFn = estimateTextWidth
): TextLayer {
  const safeArea = getCanvasSafeArea(canvasWidth, canvasHeight)
  const metrics = computeLayerLayout(layer, canvasWidth, canvasHeight, measure)

  let nextX = layer.x
  let nextY = layer.y

  if (metrics.boxW >= safeArea.contentWidth) {
    const targetBoxX = safeArea.left + (safeArea.contentWidth - metrics.boxW) / 2
    nextX += targetBoxX - metrics.boxX
  } else {
    if (metrics.boxX < safeArea.left) {
      nextX += safeArea.left - metrics.boxX
    } else if (metrics.boxX + metrics.boxW > safeArea.right) {
      nextX -= metrics.boxX + metrics.boxW - safeArea.right
    }
  }

  if (metrics.boxH >= safeArea.contentHeight) {
    const targetBoxY = safeArea.top + (safeArea.contentHeight - metrics.boxH) / 2
    nextY += targetBoxY - metrics.boxY
  } else {
    if (metrics.boxY < safeArea.top) {
      nextY += safeArea.top - metrics.boxY
    } else if (metrics.boxY + metrics.boxH > safeArea.bottom) {
      nextY -= metrics.boxY + metrics.boxH - safeArea.bottom
    }
  }

  return {
    ...layer,
    x: Math.round(nextX),
    y: Math.round(nextY),
  }
}

/**
 * 字号自适应 + 最大宽度限制 + 安全区定位：
 * 若文案在当前字号下超出最大行数或安全区尺寸，逐步缩小字号至可读下限并结合自动换行。
 */
export function fitLayerToSafeArea(
  layer: TextLayer,
  canvasWidth: number,
  canvasHeight: number,
  measure: TextMeasureFn = estimateTextWidth,
  options: FitLayerOptions = {}
): TextLayer {
  const safeArea = getCanvasSafeArea(canvasWidth, canvasHeight)
  const kindMeta = LAYER_KIND_DEFAULTS[layer.kind || 'custom'] || LAYER_KIND_DEFAULTS.custom
  const minFontSize = Math.max(14, options.minFontSize ?? kindMeta.minFontSize)
  const maxLines = Math.max(1, options.maxLines ?? kindMeta.maxLines)

  const requestedMaxWidth = options.maxWidth ?? layer.maxWidth ?? Math.round(safeArea.contentWidth * kindMeta.maxWidthRatio)
  const clampedMaxWidth = Math.max(
    Math.min(140, safeArea.contentWidth),
    Math.min(requestedMaxWidth, safeArea.contentWidth)
  )

  let candidate: TextLayer = {
    ...layer,
    maxWidth: clampedMaxWidth,
  }

  // 第一阶段：在可读下限内逐步缩小字号，使行数与宽高均满足目标
  while (candidate.fontSize > minFontSize) {
    const metrics = computeLayerLayout(candidate, canvasWidth, canvasHeight, measure)
    const fitsWidth = metrics.boxW <= safeArea.contentWidth + 1
    const fitsHeight = metrics.boxH <= safeArea.contentHeight + 1
    const fitsLines = metrics.lines.length <= maxLines
    if (fitsWidth && fitsHeight && fitsLines) {
      break
    }
    candidate = {
      ...candidate,
      fontSize: Math.max(minFontSize, candidate.fontSize - 2),
    }
  }

  // 第二阶段：若达到常规下限后仍因极端超长文案超出画布高度或宽度，先放宽最大宽度至完整安全区宽度
  let finalMetrics = computeLayerLayout(candidate, canvasWidth, canvasHeight, measure)
  if ((finalMetrics.boxW > safeArea.contentWidth + 1 || finalMetrics.boxH > safeArea.contentHeight + 1) && candidate.maxWidth !== safeArea.contentWidth) {
    candidate = {
      ...candidate,
      maxWidth: safeArea.contentWidth,
    }
    finalMetrics = computeLayerLayout(candidate, canvasWidth, canvasHeight, measure)
  }

  // 若仍超出画布高度/宽度，允许继续微调至绝对可读底线 14px，确保不裁切
  while ((finalMetrics.boxW > safeArea.contentWidth + 1 || finalMetrics.boxH > safeArea.contentHeight + 1) && candidate.fontSize > 14) {
    candidate = {
      ...candidate,
      fontSize: Math.max(14, candidate.fontSize - 2),
    }
    finalMetrics = computeLayerLayout(candidate, canvasWidth, canvasHeight, measure)
  }

  return clampLayerPositionToSafeArea(candidate, canvasWidth, canvasHeight, measure)
}

/**
 * 导出前越界检测：检查所有可见文字图层实际排版后的外接矩形是否超出画布安全区或画布边缘
 */
export function detectTextLayersOverflow(
  layers: TextLayer[],
  canvasWidth: number,
  canvasHeight: number,
  measure: TextMeasureFn = estimateTextWidth
): LayerOverflowInfo[] {
  const safeArea = getCanvasSafeArea(canvasWidth, canvasHeight)
  const tolerance = 1
  const overflows: LayerOverflowInfo[] = []

  layers.forEach((layer, idx) => {
    const cleanText = (layer.text || '').replace(/\s+/g, ' ').trim()
    if (!cleanText) return

    const metrics = computeLayerLayout(layer, canvasWidth, canvasHeight, measure)
    const sides: OverflowSide[] = []

    if (metrics.boxX < safeArea.left - tolerance) sides.push('left')
    if (metrics.boxX + metrics.boxW > safeArea.right + tolerance) sides.push('right')
    if (metrics.boxY < safeArea.top - tolerance) sides.push('top')
    if (metrics.boxY + metrics.boxH > safeArea.bottom + tolerance) sides.push('bottom')

    const outOfCanvas =
      metrics.boxX < -tolerance ||
      metrics.boxX + metrics.boxW > safeArea.canvasWidth + tolerance ||
      metrics.boxY < -tolerance ||
      metrics.boxY + metrics.boxH > safeArea.canvasHeight + tolerance

    if (sides.length > 0 || outOfCanvas) {
      const previewText = cleanText.length > 16 ? `${cleanText.slice(0, 16)}...` : cleanText
      overflows.push({
        layerId: layer.id,
        layerIndex: idx,
        label: getLayerKindLabel(layer.kind),
        previewText,
        outOfSafeArea: sides.length > 0,
        outOfCanvas,
        overflowSides: sides,
        box: {
          x: metrics.boxX,
          y: metrics.boxY,
          w: metrics.boxW,
          h: metrics.boxH,
        },
      })
    }
  })

  return overflows
}

export function formatOverflowSides(sides: OverflowSide[]): string {
  const map: Record<OverflowSide, string> = {
    left: '左侧',
    right: '右侧',
    top: '顶部',
    bottom: '底部',
  }
  return sides.map((s) => map[s]).join('、')
}

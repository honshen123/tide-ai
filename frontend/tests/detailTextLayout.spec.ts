import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import ElementPlus, { ElMessageBox } from 'element-plus'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'
import {
  clampLayerPositionToCanvas,
  clampLayerPositionToSafeArea,
  computeLayerLayout,
  detectTextLayersOverflow,
  estimateTextWidth,
  extractConciseTitle,
  fitLayerToSafeArea,
  getCanvasSafeArea,
  wrapTextLines,
  type TextAlign,
  type TextLayer,
} from '@/utils/detailTextLayout'

function makeLayer(overrides: Partial<TextLayer> = {}): TextLayer {
  return {
    id: 'lyr_test',
    kind: 'title',
    text: 'V3 商家复验：保温随行杯 500ml，双层隔热、通勤便携',
    x: 375,
    y: 140,
    fontSize: 48,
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
    ...overrides,
  }
}

function getLineHorizontalRange(
  layer: TextLayer,
  line: string,
  textX: number,
  strokeExtra: number
): { left: number; right: number } {
  const width = estimateTextWidth(line, layer.fontSize, layer.bold)
  const halfStroke = strokeExtra / 2
  if (layer.align === 'left') {
    return { left: textX - halfStroke, right: textX + width + halfStroke }
  }
  if (layer.align === 'right') {
    return { left: textX - width - halfStroke, right: textX + halfStroke }
  }
  return { left: textX - width / 2 - halfStroke, right: textX + width / 2 + halfStroke }
}

describe('extractConciseTitle', () => {
  it('extracts concise product title from long merchant product name with prefix and selling points', () => {
    expect(extractConciseTitle('V3 商家复验：保温随行杯 500ml，双层隔热、通勤便携')).toBe('保温随行杯 500ml')
    expect(extractConciseTitle('[详情长图] 新品推荐：轻羽绒保暖外套 | 防风防水、轻盈保暖')).toBe('轻羽绒保暖外套')
    expect(extractConciseTitle('保温随行杯 500ml：双层隔热、通勤便携')).toBe('保温随行杯 500ml')
  })

  it('handles explicit newlines and keeps ascii units intact when truncating', () => {
    expect(extractConciseTitle('纯棉透气运动T恤\n多色可选，限时优惠')).toBe('纯棉透气运动T恤')
    const longNoPunct = extractConciseTitle('超长无标点高品质轻奢极简便携不锈钢真空保温随行杯 500ml', 16)
    expect(Array.from(longNoPunct).length).toBeLessThanOrEqual(16)
    expect(longNoPunct.length).toBeGreaterThanOrEqual(8)
  })
})

describe('detailTextLayout wrapping, alignment and safe-area fitting', () => {
  const canvases: Array<{ name: string; width: number; height: number }> = [
    { name: '750x1000 standard detail slice', width: 750, height: 1000 },
    { name: '800x1200 tall detail slice', width: 800, height: 1200 },
    { name: '420x800 narrow mobile canvas', width: 420, height: 800 },
  ]

  const sampleLongTitle = 'V3 商家复验：保温随行杯 500ml，双层隔热、通勤便携'

  for (const canvas of canvases) {
    it(`wraps and fits long mixed Chinese/English title within safe area on ${canvas.name}`, () => {
      const safeArea = getCanvasSafeArea(canvas.width, canvas.height)
      const layer = makeLayer({
        text: sampleLongTitle,
        x: Math.round(canvas.width / 2),
        y: Math.round(canvas.height * 0.15),
        fontSize: 48,
      })

      const fitted = fitLayerToSafeArea(layer, canvas.width, canvas.height, estimateTextWidth)
      const metrics = computeLayerLayout(fitted, canvas.width, canvas.height, estimateTextWidth)

      expect(metrics.lines.length).toBeGreaterThanOrEqual(1)
      expect(metrics.boxX).toBeGreaterThanOrEqual(safeArea.left - 1)
      expect(metrics.boxX + metrics.boxW).toBeLessThanOrEqual(safeArea.right + 1)
      expect(metrics.boxY).toBeGreaterThanOrEqual(safeArea.top - 1)
      expect(metrics.boxY + metrics.boxH).toBeLessThanOrEqual(safeArea.bottom + 1)

      // 确认每一行实际像素左右边缘都在安全边距内
      for (const line of metrics.lines) {
        const range = getLineHorizontalRange(fitted, line, metrics.textX, metrics.strokeExtra)
        expect(range.left).toBeGreaterThanOrEqual(safeArea.left - 1)
        expect(range.right).toBeLessThanOrEqual(safeArea.right + 1)
      }

      // 500ml 作为独立数字+单位 token 保持不被拆断
      expect(metrics.lines.some((l) => l.includes('500ml'))).toBe(true)
      expect(detectTextLayersOverflow([fitted], canvas.width, canvas.height, estimateTextWidth)).toHaveLength(0)
    })
  }

  it('preserves explicit newlines and breaks overly long continuous tokens without overflowing', () => {
    const lines = wrapTextLines(
      '第一行主标题\n第二行包含超长型号SUPERLONGCODE2026THERMOS500MLPROMAX',
      320,
      36,
      true,
      estimateTextWidth
    )
    expect(lines[0]).toBe('第一行主标题')
    expect(lines.length).toBeGreaterThanOrEqual(3)
    for (const line of lines) {
      expect(estimateTextWidth(line, 36, true)).toBeLessThanOrEqual(320 + 1)
    }
  })

  it('keeps all lines inside [safeMarginX, canvasWidth - safeMarginX] across font sizes and alignments', () => {
    const alignments: TextAlign[] = ['left', 'center', 'right']
    const fontSizes = [18, 40, 72]
    const width = 750
    const height = 1000
    const safeArea = getCanvasSafeArea(width, height)

    for (const align of alignments) {
      for (const fontSize of fontSizes) {
        const anchorX = align === 'left' ? safeArea.left : align === 'right' ? safeArea.right : Math.round(width / 2)
        const raw = makeLayer({
          text: `${sampleLongTitle}\n支持多行排版与安全区约束`,
          align,
          fontSize,
          x: anchorX,
          y: 260,
          showBg: align === 'left',
        })
        const fitted = fitLayerToSafeArea(raw, width, height, estimateTextWidth)
        const metrics = computeLayerLayout(fitted, width, height, estimateTextWidth)

        expect(metrics.boxX).toBeGreaterThanOrEqual(safeArea.left - 1)
        expect(metrics.boxX + metrics.boxW).toBeLessThanOrEqual(safeArea.right + 1)
        for (const line of metrics.lines) {
          const range = getLineHorizontalRange(fitted, line, metrics.textX, metrics.strokeExtra)
          expect(range.left).toBeGreaterThanOrEqual(safeArea.left - 1)
          expect(range.right).toBeLessThanOrEqual(safeArea.right + 1)
        }
        expect(detectTextLayersOverflow([fitted], width, height, estimateTextWidth)).toHaveLength(0)
      }
    }
  })

  it('clamps dragged layers within canvas bounds, detects near-edge overflow, and recovers via auto-fit', () => {
    const width = 750
    const height = 1000
    const safeArea = getCanvasSafeArea(width, height)

    // 1. 往画布外极端拖动时，clampLayerPositionToCanvas 限位在画布可视范围内不丢失
    const draggedFarLeft = clampLayerPositionToCanvas(
      makeLayer({ text: '保温随行杯 500ml', x: -300, y: -120, fontSize: 44 }),
      width,
      height,
      estimateTextWidth,
      10
    )
    const clampedMetrics = computeLayerLayout(draggedFarLeft, width, height, estimateTextWidth)
    expect(clampedMetrics.boxX).toBeGreaterThanOrEqual(0)
    expect(clampedMetrics.boxY).toBeGreaterThanOrEqual(0)

    // 2. 该图层贴着画布边缘（超出安全区 marginX/marginY），越界检测必须准确识别
    const overflows = detectTextLayersOverflow([draggedFarLeft], width, height, estimateTextWidth)
    expect(overflows).toHaveLength(1)
    expect(overflows[0].outOfSafeArea).toBe(true)
    expect(overflows[0].overflowSides).toContain('left')
    expect(overflows[0].overflowSides).toContain('top')

    // 3. 安全区保护模式下的拖拽限位，应将图层稳稳留在安全区内
    const safeDragged = clampLayerPositionToSafeArea(
      makeLayer({ text: '保温随行杯 500ml', x: 9999, y: 9999, fontSize: 44 }),
      width,
      height,
      estimateTextWidth
    )
    const safeMetrics = computeLayerLayout(safeDragged, width, height, estimateTextWidth)
    expect(safeMetrics.boxX + safeMetrics.boxW).toBeLessThanOrEqual(safeArea.right + 1)
    expect(safeMetrics.boxY + safeMetrics.boxH).toBeLessThanOrEqual(safeArea.bottom + 1)
    expect(detectTextLayersOverflow([safeDragged], width, height, estimateTextWidth)).toHaveLength(0)

    // 4. 一键自动适配恢复安全区
    const recovered = fitLayerToSafeArea(draggedFarLeft, width, height, estimateTextWidth)
    expect(detectTextLayersOverflow([recovered], width, height, estimateTextWidth)).toHaveLength(0)
  })
})

describe('DetailTextLayerEditor integration with concise title & export overflow guard', () => {
  it('extracts concise default title on open and blocks silent export when a layer overflows safe area', async () => {
    const confirmSpy = vi.spyOn(ElMessageBox, 'confirm').mockRejectedValue('cancel')

    const wrapper = mount(DetailTextLayerEditor, {
      props: {
        modelValue: true,
        defaultTitle: 'V3 商家复验：保温随行杯 500ml，双层隔热、通勤便携',
        defaultSubtitle: '品牌介绍与首屏海报',
        defaultWidth: 750,
        defaultHeight: 1000,
      },
      global: {
        plugins: [ElementPlus],
        stubs: { teleport: true },
      },
    })

    await nextTick()
    await nextTick()

    const vm = wrapper.vm as any
    expect(vm.layers.length).toBe(2)
    expect(vm.layers[0].text).toBe('保温随行杯 500ml')
    expect(vm.overflowLayers.length).toBe(0)

    // 模拟将主标题拖动至贴近左边缘（超出安全区）
    vm.layers[0].x = 40
    await nextTick()

    expect(vm.overflowLayers.length).toBe(1)
    expect(wrapper.html()).toContain('超出画布安全区')

    // 点击导出时必须触发二次确认弹窗，取消后不静默导出
    await vm.downloadPng()
    expect(confirmSpy).toHaveBeenCalledTimes(1)

    // 点击一键自动适配后，越界告警消失
    vm.fitAllLayersToSafeArea()
    await nextTick()
    expect(vm.overflowLayers.length).toBe(0)

    confirmSpy.mockRestore()
    wrapper.unmount()
  })
})

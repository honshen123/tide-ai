import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import ElementPlus, { ElMessageBox } from 'element-plus'
import CanvasInpaintMaskEditor from '@/components/CanvasInpaintMaskEditor.vue'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'
import {
  computeLayerLayout,
  detectTextLayersOverflow,
  estimateTextWidth,
  fitLayerToSafeArea,
  getCanvasSafeArea,
  wrapTextLines,
  type TextLayer,
} from '@/utils/detailTextLayout'

describe('Canvas Editors (Inpaint Mask & Detail Text Layer)', () => {
  it('CanvasInpaintMaskEditor renders brush/eraser/undo/invert tools when open', async () => {
    const wrapper = mount(CanvasInpaintMaskEditor, {
      props: { modelValue: true, imageUrl: '' },
      global: {
        plugins: [ElementPlus],
        stubs: { teleport: true },
      },
    })
    await nextTick()
    const html = wrapper.html()
    expect(html).toContain('画笔涂抹')
    expect(html).toContain('橡皮擦')
    expect(html).toContain('反选区域')
    expect(html).toContain('清空蒙版')
    wrapper.unmount()
  })

  it('DetailTextLayerEditor renders layer presets, safe-area tools and export controls when open', async () => {
    const wrapper = mount(DetailTextLayerEditor, {
      props: { modelValue: true, defaultTitle: '春季新款连衣裙' },
      global: {
        plugins: [ElementPlus],
        stubs: { teleport: true },
      },
    })
    await nextTick()
    const html = wrapper.html()
    expect(html).toContain('+ 主标题')
    expect(html).toContain('+ 价格贴纸')
    expect(html).toContain('套用首屏排版')
    expect(html).toContain('自动适配安全区')
    expect(html).toContain('保存至资产库')
    expect(html).toContain('下载高清 PNG')
    wrapper.unmount()
  })

  it('DetailTextLayerEditor auto-fits long product title and subtitle into safe area on init', async () => {
    const longTitle = '2026春夏新款法式复古高腰显瘦碎花雪纺连衣裙女装透气舒适海边度假气质长裙爆款推荐'
    const longSubtitle = '精选轻盈垂感雪纺面料 · 透气亲肤不闷热 · 立体收腰显瘦剪裁 · 48小时闪电发货无忧售后'
    const wrapper = mount(DetailTextLayerEditor, {
      props: {
        modelValue: true,
        defaultTitle: longTitle,
        defaultSubtitle: longSubtitle,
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
    // 超长无标点主标题在初始化时自动缩小字号（初始 48px）且不低于 24px
    expect(vm.layers[0].fontSize).toBeLessThan(48)
    expect(vm.layers[0].fontSize).toBeGreaterThanOrEqual(24)
    // 初始化后所有图层均落在画布安全区内无越界
    expect(vm.overflowLayers.length).toBe(0)
    wrapper.unmount()
  })

  it('DetailTextLayerEditor detects overflow before export and supports cancel or auto-fit', async () => {
    const confirmSpy = vi.spyOn(ElMessageBox, 'confirm')
    const wrapper = mount(DetailTextLayerEditor, {
      props: {
        modelValue: true,
        defaultTitle: '旗舰款透气防晒冲锋衣',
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
    // 手动将图层拖出右边界，模拟越界
    vm.layers[0].x = 740
    await nextTick()

    expect(vm.overflowLayers.length).toBe(1)
    expect(vm.overflowLayers[0].overflowSides).toContain('right')
    expect(wrapper.html()).toContain('超出画布安全区')

    // 1. 选择「返回调整」：阻止导出且保留越界状态供用户手动调整
    confirmSpy.mockRejectedValueOnce('cancel')
    await vm.downloadPng()
    expect(confirmSpy).toHaveBeenCalledTimes(1)
    expect(vm.overflowLayers.length).toBe(1)

    // 2. 选择「自动适配并继续」：自动修正越界图层使其回到安全区
    confirmSpy.mockResolvedValueOnce('confirm' as any)
    await vm.downloadPng()
    expect(confirmSpy).toHaveBeenCalledTimes(2)
    expect(vm.overflowLayers.length).toBe(0)

    confirmSpy.mockRestore()
    wrapper.unmount()
  })
})

describe('Detail Text Layout Engine (wrap / auto-fit / safe area / overflow)', () => {
  it('computes safe area with minimum 40px or 6% horizontal margin', () => {
    const area750 = getCanvasSafeArea(750, 1000)
    expect(area750.marginX).toBe(45) // 750 * 0.06 = 45
    expect(area750.contentWidth).toBe(750 - 90)
    expect(area750.marginY).toBe(40) // 1000 * 0.04 = 40

    const area500 = getCanvasSafeArea(500, 800)
    expect(area500.marginX).toBe(40) // max(40, 30) = 40
    expect(area500.contentWidth).toBe(420)
  })

  it('wraps mixed Chinese/English text and preserves explicit newlines within maxWidth', () => {
    const maxTextWidth = 300
    const fontSize = 28
    const text = '2026春夏新款 UltraLight 透气速干防晒衣\n第二行超长英文单词Supercalifragilisticexpialidocious测试'
    const lines = wrapTextLines(text, maxTextWidth, fontSize, true, estimateTextWidth)

    expect(lines.length).toBeGreaterThanOrEqual(3)
    for (const line of lines) {
      expect(estimateTextWidth(line, fontSize, true)).toBeLessThanOrEqual(maxTextWidth + 0.5)
    }
  })

  it('clamps maxWidth to canvas safe area and fits oversized title without horizontal clipping', () => {
    const rawTitle: TextLayer = {
      id: 't1',
      kind: 'title',
      text: '全网热销高端真丝桑蚕丝法式连衣裙2026春夏新款气质显瘦修身度假长裙礼服',
      x: 375,
      y: 120,
      fontSize: 56,
      maxWidth: 1200, // 故意超出 750 画布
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

    const safeArea = getCanvasSafeArea(750, 1000)
    const fitted = fitLayerToSafeArea(rawTitle, 750, 1000, estimateTextWidth)
    const metrics = computeLayerLayout(fitted, 750, 1000, estimateTextWidth)

    expect(fitted.maxWidth).toBeLessThanOrEqual(safeArea.contentWidth)
    expect(fitted.fontSize).toBeLessThan(56)
    expect(fitted.fontSize).toBeGreaterThanOrEqual(24)
    expect(metrics.boxX).toBeGreaterThanOrEqual(safeArea.left - 1)
    expect(metrics.boxX + metrics.boxW).toBeLessThanOrEqual(safeArea.right + 1)
    expect(detectTextLayersOverflow([fitted], 750, 1000, estimateTextWidth)).toHaveLength(0)
  })

  it('detects left/right/top/bottom overflow accurately', () => {
    const layer: TextLayer = {
      id: 't_out',
      kind: 'subtitle',
      text: '测试越界卖点副标题',
      x: 20,
      y: 10,
      fontSize: 28,
      maxWidth: 660,
      bold: false,
      color: '#FFFFFF',
      align: 'center',
      showBg: true,
      bgColor: '#20232B',
      paddingX: 20,
      paddingY: 10,
      radius: 20,
      showStroke: false,
      strokeColor: '#000000',
      shadow: false,
    }

    const overflows = detectTextLayersOverflow([layer], 750, 1000, estimateTextWidth)
    expect(overflows).toHaveLength(1)
    expect(overflows[0].outOfSafeArea).toBe(true)
    expect(overflows[0].outOfCanvas).toBe(true)
    expect(overflows[0].overflowSides).toContain('left')
    expect(overflows[0].overflowSides).toContain('top')
  })
})

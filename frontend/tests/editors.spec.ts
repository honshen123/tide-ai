import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import ElementPlus from 'element-plus'
import CanvasInpaintMaskEditor from '@/components/CanvasInpaintMaskEditor.vue'
import DetailTextLayerEditor from '@/components/DetailTextLayerEditor.vue'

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

  it('DetailTextLayerEditor renders layer presets and export controls when open', async () => {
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
    expect(html).toContain('保存至资产库')
    expect(html).toContain('下载高清 PNG')
    wrapper.unmount()
  })
})

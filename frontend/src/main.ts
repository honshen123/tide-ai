import { createApp } from 'vue'
import { createPinia } from 'pinia'
import ElementPlus from 'element-plus'
import zhCn from 'element-plus/es/locale/lang/zh-cn'
import 'element-plus/dist/index.css'
import './assets/main.css'
import App from './App.vue'
import router from './router'

// 避免 Element Plus 表格/弹层自适应尺寸变化时触发浏览器 ResizeObserver 循环告警
if (typeof window !== 'undefined' && typeof window.ResizeObserver !== 'undefined') {
  const NativeResizeObserver = window.ResizeObserver
  window.ResizeObserver = class DebouncedResizeObserver extends NativeResizeObserver {
    constructor(callback: ResizeObserverCallback) {
      let rafId = 0
      super((entries, observer) => {
        if (rafId) window.cancelAnimationFrame(rafId)
        rafId = window.requestAnimationFrame(() => {
          callback(entries, observer)
        })
      })
    }
  }
}

const app = createApp(App)
app.use(createPinia())
app.use(router)
app.use(ElementPlus, { locale: zhCn })
app.mount('#app')

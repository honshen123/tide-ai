import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { authApi } from '@/api'

export const useSiteStore = defineStore('site', () => {
  const siteName = ref('TIDE 潮汐 AI 电商内容工作台')
  const siteSlogan = ref('开启你的 AI 带货模式')
  const siteLogo = ref('/logo-tide.svg')
  const allowRegister = ref(true)
  const loaded = ref(false)
  const logoFailed = ref(false)

  const shortBrandName = computed(() => {
    const raw = siteName.value.trim()
    if (!raw) return 'TIDE 潮汐 AI'
    if (raw.includes('TIDE 潮汐 AI')) return 'TIDE 潮汐 AI'
    return raw.length > 18 ? raw.slice(0, 18) : raw
  })

  const hasCustomLogo = computed(() => {
    const u = siteLogo.value.trim()
    return Boolean(u) && u !== '/logo-tide.svg' && !logoFailed.value
  })

  async function load(force = false) {
    if (loaded.value && !force) return
    try {
      const res = await authApi.siteConfig()
      if (res) {
        if (res.site_name) siteName.value = String(res.site_name)
        if (res.site_slogan) siteSlogan.value = String(res.site_slogan)
        if (res.site_logo) {
          siteLogo.value = String(res.site_logo)
          logoFailed.value = false
        }
        if (typeof res.allow_register === 'boolean') {
          allowRegister.value = res.allow_register
        }
        if (typeof document !== 'undefined' && siteName.value) {
          document.title = siteName.value
        }
      }
      loaded.value = true
    } catch {
      // keep defaults on transient error
    }
  }

  async function refresh() {
    await load(true)
  }

  return {
    siteName,
    siteSlogan,
    siteLogo,
    allowRegister,
    loaded,
    logoFailed,
    shortBrandName,
    hasCustomLogo,
    load,
    refresh,
  }
})

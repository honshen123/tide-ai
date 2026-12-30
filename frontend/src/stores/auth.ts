import { defineStore } from 'pinia'
import { authApi, creditApi, modelApi } from '@/api'

export type EstimateStatus = 'idle' | 'loading' | 'ready' | 'unavailable' | 'error'

function buildPlanEstimateKey(plan: any): string {
  if (!plan) return ''
  const allowed =
    typeof plan.allowed_models_json === 'string'
      ? plan.allowed_models_json
      : JSON.stringify(plan.allowed_models_json ?? '')
  return `${plan.id ?? ''}|${plan.code ?? ''}|${allowed}`
}

export const useAuthStore = defineStore('auth', {
  state: () => ({
    token: localStorage.getItem('tide_access_token') || '',
    profile: null as any,
    loadingProfile: false,
    imgUnitCredits: null as number | null,
    imgEstimateStatus: 'idle' as EstimateStatus,
    vidUnitCredits: null as number | null,
    vidEstimateStatus: 'idle' as EstimateStatus,
    estimatePlanKey: '',
    estimateRequestSeq: 0,
  }),
  getters: {
    isAuthenticated: (state) => Boolean(state.token),
    user: (state) => state.profile?.user || null,
    tenant: (state) => state.profile?.tenant || null,
    plan: (state) => state.profile?.plan || null,
    credits: (state) => state.profile?.credits || { available_credits: 0, frozen_credits: 0 },
    estimated1kImages: (state): number | null => {
      if (state.imgEstimateStatus !== 'ready' || !state.imgUnitCredits || state.imgUnitCredits <= 0) {
        return null
      }
      const available = Number(state.profile?.credits?.available_credits || 0)
      return Math.floor(available / state.imgUnitCredits)
    },
    estimated720pVideos: (state): number | null => {
      if (state.vidEstimateStatus !== 'ready' || !state.vidUnitCredits || state.vidUnitCredits <= 0) {
        return null
      }
      const available = Number(state.profile?.credits?.available_credits || 0)
      return Math.floor(available / state.vidUnitCredits)
    },
    imageEstimateHint: (state): string => {
      if (state.imgEstimateStatus === 'ready') return ''
      if (state.imgEstimateStatus === 'unavailable') return '当前套餐暂未开放'
      if (state.imgEstimateStatus === 'error') return '暂不可估算'
      return '单价加载中'
    },
    videoEstimateHint: (state): string => {
      if (state.vidEstimateStatus === 'ready') return ''
      if (state.vidEstimateStatus === 'unavailable') return '当前套餐暂未开放'
      if (state.vidEstimateStatus === 'error') return '暂不可估算'
      return '单价加载中'
    },
    isAdmin: (state) => {
      if (!state.profile) return false
      if (Number(state.profile.user?.is_super_admin) === 1) return true
      const perms: string[] = state.profile.permissions || []
      return perms.some((p) => p.startsWith('admin:'))
    },
    hasPermission: (state) => (code: string) => {
      if (!state.profile) return false
      if (Number(state.profile.user?.is_super_admin) === 1) return true
      const perms: string[] = state.profile.permissions || []
      return perms.includes(code)
    },
  },
  actions: {
    setAuth(token: string, profile: any) {
      this.token = token
      this.profile = profile
      localStorage.setItem('tide_access_token', token)
      this.resetModelEstimates()
    },
    syncCredits(account: Record<string, any> | null | undefined) {
      if (!account || !this.profile) return
      const current = this.profile.credits || { available_credits: 0, frozen_credits: 0 }
      this.profile.credits = {
        ...current,
        ...account,
        available_credits: Number(account.available_credits ?? current.available_credits ?? 0),
        frozen_credits: Number(account.frozen_credits ?? current.frozen_credits ?? 0),
      }
    },
    resetModelEstimates() {
      this.estimateRequestSeq += 1
      this.imgUnitCredits = null
      this.imgEstimateStatus = 'idle'
      this.vidUnitCredits = null
      this.vidEstimateStatus = 'idle'
      this.estimatePlanKey = ''
    },
    async refreshModelEstimates(force = false) {
      if (!this.token || !this.profile) return
      const planKey = buildPlanEstimateKey(this.profile?.plan)
      if (
        !force &&
        this.estimatePlanKey === planKey &&
        (this.imgEstimateStatus === 'loading' ||
          this.imgEstimateStatus === 'ready' ||
          this.imgEstimateStatus === 'unavailable')
      ) {
        return
      }

      const seq = ++this.estimateRequestSeq
      this.estimatePlanKey = planKey
      this.imgUnitCredits = null
      this.vidUnitCredits = null
      this.imgEstimateStatus = 'loading'
      this.vidEstimateStatus = 'loading'

      try {
        const modelList = await modelApi.available()
        if (seq !== this.estimateRequestSeq) return

        const rawItems: any[] = Array.isArray(modelList) ? modelList : []
        const rawAllowed = this.profile?.plan?.allowed_models_json
        let allowedCodes: string[] = []
        if (Array.isArray(rawAllowed)) {
          allowedCodes = rawAllowed.map(String)
        } else if (typeof rawAllowed === 'string' && rawAllowed.trim()) {
          try {
            const parsed = JSON.parse(rawAllowed)
            if (Array.isArray(parsed)) allowedCodes = parsed.map(String)
          } catch {
            allowedCodes = []
          }
        }
        const items = (allowedCodes.includes('*')
          ? rawItems
          : rawItems.filter((m: any) => allowedCodes.includes(String(m.model_code)))
        ).filter((m: any) => m.is_configured !== false || Boolean(m.is_sandbox))

        const imgModel =
          items.find((m: any) => m.model_type === 'image_gen' && !m.is_sandbox) ||
          items.find((m: any) => m.model_type === 'image_gen')
        const vidModel = items.find((m: any) => m.model_type === 'video_gen' && !m.is_sandbox)

        const [ie, ve] = await Promise.all([
          imgModel
            ? creditApi
                .estimate({ model_id: imgModel.id, task_type: 'image_gen', resolution: '1K', quantity: 1 })
                .catch(() => null)
            : Promise.resolve(undefined),
          vidModel
            ? creditApi
                .estimate({ model_id: vidModel.id, task_type: 'video_gen', resolution: '720p', quantity: 1, duration: 5 })
                .catch(() => null)
            : Promise.resolve(undefined),
        ])
        if (seq !== this.estimateRequestSeq) return

        if (imgModel) {
          if (Number(ie?.total_credits) > 0) {
            this.imgUnitCredits = Number(ie.total_credits)
            this.imgEstimateStatus = 'ready'
          } else {
            this.imgUnitCredits = null
            this.imgEstimateStatus = 'error'
          }
        } else {
          this.imgUnitCredits = null
          this.imgEstimateStatus = 'unavailable'
        }

        if (vidModel) {
          if (Number(ve?.total_credits) > 0) {
            this.vidUnitCredits = Number(ve.total_credits)
            this.vidEstimateStatus = 'ready'
          } else {
            this.vidUnitCredits = null
            this.vidEstimateStatus = 'error'
          }
        } else {
          this.vidUnitCredits = null
          this.vidEstimateStatus = 'unavailable'
        }
      } catch {
        if (seq !== this.estimateRequestSeq) return
        this.imgUnitCredits = null
        this.vidUnitCredits = null
        this.imgEstimateStatus = 'error'
        this.vidEstimateStatus = 'error'
      }
    },
    async fetchProfile() {
      if (!this.token) return
      const prevPlanKey = buildPlanEstimateKey(this.profile?.plan)
      this.loadingProfile = true
      try {
        this.profile = await authApi.profile()
      } finally {
        this.loadingProfile = false
      }
      if (!this.isAdmin && this.profile) {
        const nextPlanKey = buildPlanEstimateKey(this.profile?.plan)
        const shouldForce =
          prevPlanKey !== nextPlanKey ||
          this.imgEstimateStatus === 'idle' ||
          this.imgEstimateStatus === 'error'
        if (shouldForce) {
          void this.refreshModelEstimates(true)
        }
      }
    },
    async logout() {
      try {
        if (this.token) await authApi.logout()
      } catch {
        // ignore
      }
      this.token = ''
      this.profile = null
      localStorage.removeItem('tide_access_token')
      this.resetModelEstimates()
    },
  },
})

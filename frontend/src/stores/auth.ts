import { defineStore } from 'pinia'
import { authApi } from '@/api'

export const useAuthStore = defineStore('auth', {
  state: () => ({
    token: localStorage.getItem('tide_access_token') || '',
    profile: null as any,
    loadingProfile: false,
  }),
  getters: {
    isAuthenticated: (state) => Boolean(state.token),
    user: (state) => state.profile?.user || null,
    tenant: (state) => state.profile?.tenant || null,
    plan: (state) => state.profile?.plan || null,
    credits: (state) => state.profile?.credits || { available_credits: 0, frozen_credits: 0 },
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
    },
    async fetchProfile() {
      if (!this.token) return
      this.loadingProfile = true
      try {
        this.profile = await authApi.profile()
      } finally {
        this.loadingProfile = false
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
    },
  },
})

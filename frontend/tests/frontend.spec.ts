import { describe, expect, it, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ElementPlus from 'element-plus'
import { useAuthStore } from '@/stores/auth'
import LoginView from '@/views/auth/LoginView.vue'

describe('TIDE AI Frontend Core Suites', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
  })

  it('Auth store accurately differentiates admin vs merchant RBAC permissions', () => {
    const store = useAuthStore()
    expect(store.isAuthenticated).toBe(false)
    expect(store.isAdmin).toBe(false)

    store.setAuth('token-merchant', {
      user: { id: 2, username: 'merchant', is_super_admin: 0 },
      permissions: ['workspace:create', 'workspace:assets'],
      credits: { available_credits: 1200, frozen_credits: 0 },
    })
    expect(store.isAuthenticated).toBe(true)
    expect(store.isAdmin).toBe(false)
    expect(store.credits.available_credits).toBe(1200)

    store.setAuth('token-admin', {
      user: { id: 1, username: 'admin', is_super_admin: 1 },
      permissions: ['admin:dashboard', 'admin:models'],
      credits: { available_credits: 100000, frozen_credits: 0 },
    })
    expect(store.isAdmin).toBe(true)
  })

  it('LoginView renders brand header, login/register tabs and quick demo buttons', () => {
    const wrapper = mount(LoginView, {
      global: {
        plugins: [createPinia(), ElementPlus],
        mocks: { $router: { push: () => {} } },
      },
    })
    expect(wrapper.text()).toContain('TIDE 潮汐 AI')
    expect(wrapper.text()).toContain('开启你的 AI 带货模式')
    expect(wrapper.text()).toContain('账号登录')
    expect(wrapper.text()).toContain('商家注册')
  })
})

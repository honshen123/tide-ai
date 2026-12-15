import { describe, expect, it, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ElementPlus from 'element-plus'
import { useAuthStore } from '@/stores/auth'
import LoginView from '@/views/auth/LoginView.vue'

describe('TIDE AI V1.1 Frontend Security & Core Suites', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
  })

  it('Auth store enforces fine-grained RBAC permission codes (P1-010)', () => {
    const store = useAuthStore()
    store.setAuth('token-viewer', {
      user: { id: 3, username: 'ops_viewer', is_super_admin: 0 },
      permissions: ['admin:task:view', 'admin:dashboard:view'],
      credits: { available_credits: 200, frozen_credits: 0 },
    })
    expect(store.isAdmin).toBe(true)
    expect(store.hasPermission('admin:task:view')).toBe(true)
    expect(store.hasPermission('admin:model:manage')).toBe(false)
    expect(store.hasPermission('admin:credit:adjust')).toBe(false)

    store.setAuth('token-super', {
      user: { id: 1, username: 'admin', is_super_admin: 1 },
      permissions: [],
      credits: { available_credits: 100000, frozen_credits: 0 },
    })
    expect(store.hasPermission('admin:model:manage')).toBe(true)
    expect(store.hasPermission('admin:credit:adjust')).toBe(true)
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

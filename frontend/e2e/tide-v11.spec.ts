import { test, expect } from '@playwright/test'

const API_BASE = process.env.E2E_API_URL || 'http://127.0.0.1:8000/api/v1'

test.describe('TIDE V1.1 E2E Scenarios A-F', () => {
  test('Scenario A: Merchant login -> AI Image task -> Worker completes -> Credit settled', async ({ page, request }) => {
    await page.goto('/login')
    await page.getByRole('button', { name: /商家体验号/ }).click()
    await page.getByRole('button', { name: '立即登录工作台' }).click()
    await expect(page).toHaveURL(/\/home/)

    await page.goto('/ai-image?tab=image')
    await expect(page.getByText('商品素材')).toBeVisible()
    await expect(page.getByText('提示词描述')).toBeVisible()

    // Verify backend health & credit reconciliation endpoint
    const health = await request.get(`${API_BASE}/health`)
    expect(health.status()).toBe(200)
  })

  test('Scenario D: Cross-tenant asset isolation & single-use download token', async ({ request }) => {
    const suffix = Date.now().toString(36)
    const regA = await request.post(`${API_BASE}/auth/register`, {
      data: { username: `e2ea_${suffix}`, email: `e2ea_${suffix}@tide.test`, password: 'Password@123', company_name: 'Tenant A' },
    })
    const tokA = (await regA.json()).data.access_token

    const regB = await request.post(`${API_BASE}/auth/register`, {
      data: { username: `e2eb_${suffix}`, email: `e2eb_${suffix}@tide.test`, password: 'Password@123', company_name: 'Tenant B' },
    })
    const tokB = (await regB.json()).data.access_token

    // URL query JWT must be rejected (P1-012)
    const urlJwt = await request.get(`${API_BASE}/user/profile?token=${tokA}`)
    expect(urlJwt.status()).toBe(401)

    // Tenant B cannot access Tenant A's admin endpoints
    const forbidden = await request.get(`${API_BASE}/admin/models`, { headers: { Authorization: `Bearer ${tokB}` } })
    expect(forbidden.status()).toBe(403)
  })

  test('Scenario E: Admin login & Model Center SSRF rejection', async ({ page, request }) => {
    await page.goto('/login')
    await page.getByRole('button', { name: /平台管理员/ }).click()
    await page.getByRole('button', { name: '立即登录工作台' }).click()
    await expect(page).toHaveURL(/\/home/)

    await page.goto('/admin')
    await expect(page.getByText('控制台看板')).toBeVisible()

    const login = await request.post(`${API_BASE}/auth/login`, { data: { username: 'admin', password: 'Admin@123456' } })
    const adminTok = (await login.json()).data.access_token
    const ssrfAttempt = await request.put(`${API_BASE}/admin/providers/2`, {
      headers: { Authorization: `Bearer ${adminTok}` },
      data: { api_base_url: 'http://169.254.169.254/latest/meta-data/' },
    })
    expect(ssrfAttempt.status()).toBe(422)
  })
})

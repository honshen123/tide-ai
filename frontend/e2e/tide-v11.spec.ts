import { test, expect, APIRequestContext } from '@playwright/test'

const API_BASE = process.env.E2E_API_URL || 'http://127.0.0.1:8000/api/v1'

// Minimal valid 1x1 PNG buffer for real upload E2E verification
const TINY_PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
  'base64'
)

async function waitForTaskTerminal(request: APIRequestContext, token: string, taskNo: string, maxAttempts = 40) {
  for (let i = 0; i < maxAttempts; i++) {
    const resp = await request.get(`${API_BASE}/tasks/${taskNo}`, {
      headers: { Authorization: `Bearer ${token}` },
    })
    expect(resp.status()).toBe(200)
    const task = (await resp.json()).data
    if (['succeeded', 'partial_success', 'failed', 'cancelled'].includes(task.status)) {
      return task
    }
    await new Promise((r) => setTimeout(r, 400))
  }
  throw new Error(`Task ${taskNo} did not reach terminal state in time`)
}

test.describe('TIDE V1.1.2 Real-Service Playwright E2E (PHP + MySQL + Redis + FastAPI + Worker + Vue)', () => {
  test('1-14: Full merchant workflow — Register/Login, Upload Asset, Main Image, Product Set, Detail Page, SKU Excel + Batch, Retry/Refund, Asset Save & Signed Download, Credit Ledger', async ({
    page,
    request,
  }) => {
    const sfx = `${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 6)}`
    const username = `e2e_mch_${sfx}`
    const email = `${username}@tide.test`
    const password = 'E2ePassword@123'

    // 1. Register new merchant via real API + verify UI login & workspace rendering
    const regResp = await request.post(`${API_BASE}/auth/register`, {
      data: { username, email, password, company_name: `E2E Brand ${sfx}` },
    })
    expect(regResp.status()).toBe(201)
    const regData = (await regResp.json()).data
    const token: string = regData.access_token
    const tenantId: number = regData.profile.tenant.id

    // Real Browser UI Login -> Home -> AI Image Studio -> Asset Library -> Task Center
    await page.goto('/login')
    await page.getByPlaceholder(/用户名|邮箱/).fill(username)
    await page.getByPlaceholder(/密码/).fill(password)
    await page.getByRole('button', { name: '立即登录工作台' }).click()
    await expect(page).toHaveURL(/\/home/)
    await expect(page.getByText('开启你的 AI 带货模式')).toBeVisible()

    // 2. Upload real PNG product image to Asset Library
    const uploadResp = await request.post(`${API_BASE}/assets/upload`, {
      headers: { Authorization: `Bearer ${token}` },
      multipart: {
        file: { name: 'product-main.png', mimeType: 'image/png', buffer: TINY_PNG },
        category: 'product',
      },
    })
    expect(uploadResp.status()).toBe(201)
    const uploadedAsset = (await uploadResp.json()).data
    expect(uploadedAsset.id).toBeGreaterThan(0)

    const acctStart = (
      await (await request.get(`${API_BASE}/credits/account`, { headers: { Authorization: `Bearer ${token}` } })).json()
    ).data
    const creditsStart: number = acctStart.available_credits

    // 3. Generate Product Main Image (uses independent verification-sandbox-image pipeline test adapter, NOT real commercial AI)
    const imgResp = await request.post(`${API_BASE}/generation/image`, {
      headers: { Authorization: `Bearer ${token}` },
      data: {
        model_code: 'verification-sandbox-image',
        prompt: 'High-end studio ecommerce hero shot of linen jacket',
        resolution: '1K',
        aspect_ratio: '1:1',
        count: 1,
        input_asset_ids: [uploadedAsset.id],
      },
    })
    expect(imgResp.status()).toBe(201)
    const imgTaskNo: string = (await imgResp.json()).data.task.task_no
    const imgDone = await waitForTaskTerminal(request, token, imgTaskNo)
    expect(imgDone.status).toBe('succeeded')
    expect(imgDone.actual_credits).toBeGreaterThan(0)
    expect(imgDone.results.length).toBeGreaterThanOrEqual(1)

    // Verify generated result saved to Asset Library & single-use signed download works once then rejects reuse
    const genAssetId = imgDone.results[0].asset_file_id
    expect(genAssetId).toBeGreaterThan(0)
    const dlTokResp = await request.post(`${API_BASE}/assets/${genAssetId}/download-token`, {
      headers: { Authorization: `Bearer ${token}` },
    })
    expect(dlTokResp.status()).toBe(200)
    const dlUrl: string = (await dlTokResp.json()).data.download_url
    const fullDlUrl = new URL(dlUrl, API_BASE).toString()
    const dl1 = await request.get(fullDlUrl)
    expect(dl1.status()).toBe(200)
    const dl2 = await request.get(fullDlUrl)
    expect(dl2.status()).toBe(401)

    // 4. Generate Product Set (2 slots)
    const setResp = await request.post(`${API_BASE}/generation/product-set`, {
      headers: { Authorization: `Bearer ${token}` },
      data: {
        model_code: 'verification-sandbox-image',
        prompt: '亚麻西装外套 TikTok Shop 印尼市场高级轻奢商品套图',
        resolution: '1K',
        aspect_ratio: '3:4',
        platform: 'TikTok Shop',
        market: '印尼',
        language: '中文',
        product_name: '亚麻西装外套',
        selling_points: '透气轻盈、立体剪裁',
        config_mode: 'custom',
        slots: [
          { slot_type: 'main', slot_label: '主图', prompt: 'Clean studio main shot' },
          { slot_type: 'scene', slot_label: '场景图', prompt: 'Outdoor cafe lifestyle shot' },
        ],
      },
    })
    expect(setResp.status()).toBe(201)
    const setDone = await waitForTaskTerminal(request, token, (await setResp.json()).data.task.task_no)
    expect(setDone.status).toBe('succeeded')
    expect(setDone.results.length).toBe(2)

    // 5. Generate Detail Long Page (2 sections)
    const detailResp = await request.post(`${API_BASE}/generation/detail-page`, {
      headers: { Authorization: `Bearer ${token}` },
      data: {
        model_code: 'verification-sandbox-image',
        prompt: '亚麻西装外套电商详情长图：天然亚麻面料、多场景通勤',
        resolution: '1K',
        aspect_ratio: '3:4',
        product_name: '亚麻西装外套',
        selling_points: '天然亚麻面料、多场景通勤',
        sections: [
          { type: 'brand', label: '品牌故事', prompt: 'Minimalist brand banner' },
          { type: 'fabric', label: '材质细节', prompt: 'Macro linen texture close-up' },
        ],
      },
    })
    expect(detailResp.status()).toBe(201)
    const detailDone = await waitForTaskTerminal(request, token, (await detailResp.json()).data.task.task_no)
    expect(detailDone.status).toBe('succeeded')
    expect(detailDone.results.length).toBe(2)

    // 6. Download real SKU .xlsx template -> Import & parse -> Submit SKU Batch
    const tplResp = await request.get(`${API_BASE}/generation/sku-template-xlsx`, {
      headers: { Authorization: `Bearer ${token}` },
    })
    expect(tplResp.status()).toBe(200)
    const tplBuf = await tplResp.body()
    const parseResp = await request.post(`${API_BASE}/generation/sku-parse-excel`, {
      headers: { Authorization: `Bearer ${token}` },
      multipart: {
        file: {
          name: 'tide_sku_template.xlsx',
          mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          buffer: tplBuf,
        },
      },
    })
    expect(parseResp.status()).toBe(200)
    const parsed = (await parseResp.json()).data
    expect(parsed.valid_rows).toBe(3)

    const skuResp = await request.post(`${API_BASE}/generation/sku-batch`, {
      headers: { Authorization: `Bearer ${token}` },
      data: {
        model_code: 'verification-sandbox-image',
        resolution: '1K',
        ratio: '1:1',
        prompt: 'Consistent ecommerce SKU product photo',
        skus: parsed.rows.slice(0, 2),
      },
    })
    expect(skuResp.status()).toBe(201)
    const skuDone = await waitForTaskTerminal(request, token, (await skuResp.json()).data.task.task_no)
    expect(skuDone.status).toBe('succeeded')
    expect(skuDone.results.length).toBe(2)

    // 7. Failed task automatic credit refund + failed task retry verification (unconfigured seedream-5.0-pro)
    const acctBeforeFail = (
      await (await request.get(`${API_BASE}/credits/account`, { headers: { Authorization: `Bearer ${token}` } })).json()
    ).data.available_credits

    const failResp = await request.post(`${API_BASE}/generation/image`, {
      headers: { Authorization: `Bearer ${token}` },
      data: {
        model_code: 'seedream-5.0-pro',
        prompt: 'Verify explicit failure and refund when real provider key is unconfigured',
        resolution: '1K',
        ratio: '1:1',
        quantity: 1,
      },
    })
    expect(failResp.status()).toBe(201)
    const failTaskNo: string = (await failResp.json()).data.task.task_no
    const failDone = await waitForTaskTerminal(request, token, failTaskNo)
    expect(failDone.status).toBe('failed')
    expect(failDone.refunded_credits).toBeGreaterThan(0)

    const acctAfterFail = (
      await (await request.get(`${API_BASE}/credits/account`, { headers: { Authorization: `Bearer ${token}` } })).json()
    ).data
    expect(acctAfterFail.available_credits).toBe(acctBeforeFail)
    expect(acctAfterFail.frozen_credits).toBe(0)

    // Trigger retry on failed task -> re-executes and refunds again cleanly
    const retryResp = await request.post(`${API_BASE}/tasks/${failTaskNo}/retry`, {
      headers: { Authorization: `Bearer ${token}` },
    })
    expect(retryResp.status()).toBe(200)
    const retryDone = await waitForTaskTerminal(request, token, failTaskNo)
    expect(retryDone.status).toBe('failed')

    // Final credit accounting check: exact consumed == initial - current available
    const acctFinal = (
      await (await request.get(`${API_BASE}/credits/account`, { headers: { Authorization: `Bearer ${token}` } })).json()
    ).data
    const expectedConsumed =
      imgDone.actual_credits + setDone.actual_credits + detailDone.actual_credits + skuDone.actual_credits
    expect(creditsStart - acctFinal.available_credits).toBe(expectedConsumed)
    expect(acctFinal.frozen_credits).toBe(0)

    // Verify UI views render real tasks & assets cleanly
    await page.goto('/tasks')
    await expect(page.getByText(imgTaskNo)).toBeVisible({ timeout: 10_000 })
    await page.goto('/assets')
    await expect(page.getByText('product-main.png')).toBeVisible({ timeout: 10_000 })

    // 15-17. Team invitation, ordinary member privilege enforcement (403) & device force logout (401)
    // P1-026: Strictly read dedicated CI admin credentials from environment variables (zero hardcoded prod password)
    const ciAdminUser = process.env.E2E_ADMIN_USERNAME
    const ciAdminPass = process.env.E2E_ADMIN_PASSWORD
    expect(ciAdminUser, 'E2E_ADMIN_USERNAME env var must be provided').toBeTruthy()
    expect(ciAdminPass, 'E2E_ADMIN_PASSWORD env var must be provided').toBeTruthy()

    const adminLogin = await request.post(`${API_BASE}/auth/login`, {
      data: { username: ciAdminUser, password: ciAdminPass },
    })
    expect(adminLogin.status()).toBe(200)
    const adminTok: string = (await adminLogin.json()).data.access_token
    expect(adminTok).toBeTruthy()
    await request.put(`${API_BASE}/admin/tenants/${tenantId}`, {
      headers: { Authorization: `Bearer ${adminTok}` },
      data: { max_members: 5 },
    })

    const opEmail = `op_${sfx}@tide.test`
    const invResp = await request.post(`${API_BASE}/user/team/invitations`, {
      headers: { Authorization: `Bearer ${token}` },
      data: { email: opEmail, member_role: 'operator' },
    })
    expect(invResp.status()).toBe(201)
    const inviteCode: string = (await invResp.json()).data.invite_code

    const opReg = await request.post(`${API_BASE}/auth/register`, {
      data: { username: `op_${sfx}`, email: opEmail, password: 'OpPassword@123', invite_code: inviteCode },
    })
    expect(opReg.status()).toBe(201)
    const opTok: string = (await opReg.json()).data.access_token

    // Ordinary operator cannot invite admin (403)
    const esc = await request.post(`${API_BASE}/user/team/invitations`, {
      headers: { Authorization: `Bearer ${opTok}` },
      data: { email: `hack_${sfx}@tide.test`, member_role: 'admin' },
    })
    expect(esc.status()).toBe(403)

    // Device force logout: revoke operator's active session -> old JWT immediately returns 401
    const sessResp = await request.get(`${API_BASE}/user/sessions`, {
      headers: { Authorization: `Bearer ${opTok}` },
    })
    expect(sessResp.status()).toBe(200)
    const sessBody = await sessResp.json()
    const sessions = Array.isArray(sessBody.data) ? sessBody.data : sessBody.data.items
    const opJti: string = sessions[0].jti
    const revokeResp = await request.delete(`${API_BASE}/user/sessions/${opJti}`, {
      headers: { Authorization: `Bearer ${opTok}` },
    })
    expect(revokeResp.status()).toBe(200)

    const afterRevoke = await request.get(`${API_BASE}/user/profile`, {
      headers: { Authorization: `Bearer ${opTok}` },
    })
    expect(afterRevoke.status()).toBe(401)

    // Cleanup: logout temporary E2E merchant and CI admin sessions
    await request.post(`${API_BASE}/auth/logout`, { headers: { Authorization: `Bearer ${token}` } })
    await request.post(`${API_BASE}/auth/logout`, { headers: { Authorization: `Bearer ${adminTok}` } })
  })
})

test('V1.3.1 catalog to real-service batch production and individual review navigation', async ({page, request})=>{
  test.setTimeout(60_000)
  const suffix=`${Date.now().toString(36)}_${Math.random().toString(36).slice(2,6)}`
  const username='e2e_catalog_'+suffix,password='E2ePassword@123'
  const reg=await request.post(`${API_BASE}/auth/register`,{data:{username,email:username+'@tide.test',password,company_name:'Catalog '+suffix}})
  expect(reg.status()).toBe(201)
  const token=(await reg.json()).data.access_token
  const headers={Authorization:`Bearer ${token}`}
  const upload=await request.post(`${API_BASE}/assets/upload`,{headers,multipart:{file:{name:'catalog.png',mimeType:'image/png',buffer:TINY_PNG},category:'product'}})
  expect(upload.status()).toBe(201)
  const assetId=(await upload.json()).data.id
  const brand=await request.post(`${API_BASE}/visual-catalog/brands`,{headers,data:{name:'Studio brand',palette:'#315CFF',style:'商业棚拍',platform:'china_market',market:'中国',language:'中文'}})
  expect(brand.status()).toBe(201)
  const brandId=(await brand.json()).data.id
  const product=await request.post(`${API_BASE}/visual-catalog/products`,{headers,data:{sku_code:'TEST-CUP',product_name:'真实测试水杯',product_facts:'500ml 水杯',category:'home',brand_id:brandId,asset_ids:[assetId],approved_copy:'500ml'}})
  expect(product.status()).toBe(201)
  const productId=(await product.json()).data.id
  await page.goto('/login')
  await page.getByPlaceholder(/用户名|邮箱/).fill(username)
  await page.getByPlaceholder(/密码/).fill(password)
  await page.getByRole('button',{name:'立即登录工作台'}).click()
  await expect(page).toHaveURL(/\/home/)
  await page.goto('/visual-catalog')
  await expect(page.getByText('真实测试水杯',{exact:true})).toBeVisible()
  await page.goto('/visual-batches?product='+productId)
  await expect(page.getByRole('heading',{name:'批次视觉生产'})).toBeVisible()
  await expect(page.getByPlaceholder('例如：冬季新品上架')).toHaveValue('真实测试水杯 视觉生产')
  for(const name of ['卖点图','材质细节','使用场景','多角度展示']){
    await page.getByRole('button',{name:new RegExp(name)}).click()
  }
  const preview=page.waitForResponse(r=>r.url().includes('/visual-batches/preview')&&r.request().method()==='POST')
  await page.getByRole('button',{name:'规划并报价'}).click()
  expect((await preview).status()).toBe(200)
  await expect(page.getByRole('heading',{name:'批次报价确认'})).toBeVisible()
  await page.getByRole('button',{name:'确认整批生产'}).click()
  const submit=page.waitForResponse(r=>r.url().includes('/visual-batches/submit')&&r.request().method()==='POST')
  await page.locator('.el-message-box__btns .el-button--primary').click()
  const submitted=await submit
  expect(submitted.status()).toBe(201)
  const batch=(await submitted.json()).data.batch
  const done=await waitForTaskTerminal(request,token,batch.items[0].task_no)
  expect(done.status).toBe('succeeded')
  expect(done.params.visual_pro.source.product_id).toBe(productId)
  await page.getByRole('button',{name:'打开独立任务'}).click()
  await expect(page).toHaveURL(/\/visual-pro\?task=/)
  await expect(page.getByText('生产结果与验收',{exact:true})).toBeVisible()
  await expect(page.getByText('测试沙箱结果 · 不可通过正式交付审核')).toBeVisible()
})

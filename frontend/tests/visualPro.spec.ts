import { describe, it, expect, vi } from 'vitest'
import { visualProApi, emptyReviewChecklist, type Plan } from '@/api/visualPro'
import { http } from '@/api/http'

vi.mock('@/api/http', () => ({ http: { get: vi.fn(), post: vi.fn() } }))
const post = vi.mocked(http.post)
describe('visual professional production API', () => {
  it('submits the original normalized brief, fingerprint and price confirmation with stable idempotency', async () => {
    const plan = {
      brief: { product_name:'Cup', asset_ids:[19], slots:['hero','detail'] },
      fingerprint:'server-fingerprint', slots:[{prompt:'server-generated prompt'}],
      quote:{price_version:'pv_123',total_credits:20},
    } as unknown as Plan
    post.mockResolvedValue({ task: { task_no:'TSK1' } })
    await visualProApi.submit(plan,'vpro_request123')
    expect(post).toHaveBeenCalledWith('/visual-pro/submit', {
      product_name:'Cup',asset_ids:[19],slots:['hero','detail'],
      fingerprint:'server-fingerprint',price_version:'pv_123',expected_credits:20,
    },{headers:{'X-Idempotency-Key':'vpro_request123'}})
  })
  it('requires explicit manual checklist on approval but not rejection', async()=>{
    post.mockClear()
    await expect(visualProApi.review('TSK1',12,'approved')).rejects.toThrow('必须逐项完成审核')
    await expect(visualProApi.review('TSK1',12,'approved','',{...emptyReviewChecklist(),identity:true})).rejects.toThrow()
    expect(post).not.toHaveBeenCalled()
    await visualProApi.review('TSK1',12,'approved','',{identity:true,color_packaging:true,claim_accuracy:true,rights:true})
    expect(post).toHaveBeenLastCalledWith('/visual-pro/TSK1/results/12/review',{
      decision:'approved',note:'',checklist:{identity:true,color_packaging:true,claim_accuracy:true,rights:true},
    })
    await visualProApi.review('TSK1',12,'rejected','wrong color')
    expect(post).toHaveBeenLastCalledWith('/visual-pro/TSK1/results/12/review',{decision:'rejected',note:'wrong color',checklist:{}})
  })
})

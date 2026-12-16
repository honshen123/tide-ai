import {describe,it,expect,vi} from 'vitest'
import {visualCatalogApi,visualBatchApi,type BatchPlan,type ProductInput,type ProductProfile} from '@/api/visualCatalog'
import {http} from '@/api/http'
vi.mock('@/api/http',()=>({http:{get:vi.fn(),post:vi.fn(),put:vi.fn()}}))
const post=vi.mocked(http.post),put=vi.mocked(http.put)
describe('commercial catalog and production batch API binding',()=>{
  it('sends catalog revisions on edit and archive and preserves tenant-scoped API paths',async()=>{
    const input:ProductInput={sku_code:'A-001',product_name:'Cup',product_facts:'500 ml',approved_copy:'',category:'home',brand_id:null,asset_ids:[2]}
    const row={...input,id:9,revision:3,status:1} as ProductProfile
    await visualCatalogApi.save('products',input,row)
    expect(put).toHaveBeenCalledWith('/visual-catalog/products/9',{...input,revision:3})
    await visualCatalogApi.status('products',row,0)
    expect(post).toHaveBeenCalledWith('/visual-catalog/products/9/status',{revision:3,status:0})
  })
  it('submits only server-confirmed request fields, exact amount and stable idempotency key',async()=>{
    const plan={request:{title:'Batch',product_ids:[7,3],settings:{model_id:7,resolution:'1K',aspect_ratio:'1:1',slots:['hero']}},fingerprint:'confirmed',total_credits:20,items:[]} as BatchPlan
    await visualBatchApi.submit(plan,'vbatch_repeat')
    expect(post).toHaveBeenCalledWith('/visual-batches/submit',{...plan.request,fingerprint:'confirmed',expected_credits:20},{headers:{'X-Idempotency-Key':'vbatch_repeat'}})
  })
})

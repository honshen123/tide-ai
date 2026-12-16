import { http } from './http'
import type { Plan } from './visualPro'

export type CatalogType = 'products' | 'brands'
export interface CatalogRow {
  id: number; revision: number; status: number; updated_at: string
}
export interface BrandProfile extends CatalogRow {
  name: string; palette: string; style: string; platform: string; market: string; language: string
}
export interface ProductProfile extends CatalogRow {
  sku_code: string; product_name: string; product_facts: string; approved_copy: string
  category: string; brand_id: number | null; asset_ids: number[]
}
export type BrandInput = Pick<BrandProfile, 'name'|'palette'|'style'|'platform'|'market'|'language'>
export type ProductInput = Pick<ProductProfile, 'sku_code'|'product_name'|'product_facts'|'approved_copy'|'category'|'brand_id'|'asset_ids'>
export interface Page<T> { items:T[]; total:number; page:number; page_size:number }

export const visualCatalogApi = {
  list<T extends CatalogRow>(type: CatalogType, page=1, q='', status='active') {
    return http.get(`/visual-catalog/${type}`,{params:{page,q,status}}) as unknown as Promise<Page<T>>
  },
  get<T extends CatalogRow>(type: CatalogType, id:number) {
    return http.get(`/visual-catalog/${type}/${id}`) as unknown as Promise<T>
  },
  save<T extends CatalogRow>(type: CatalogType, input:BrandInput|ProductInput, existing?:CatalogRow|null) {
    return (existing ? http.put(`/visual-catalog/${type}/${existing.id}`,{...input,revision:existing.revision})
      : http.post(`/visual-catalog/${type}`,input)) as unknown as Promise<T>
  },
  status(type:CatalogType,row:CatalogRow,status:0|1) {
    return http.post(`/visual-catalog/${type}/${row.id}/status`,{revision:row.revision,status}) as unknown as Promise<CatalogRow>
  },
}

export interface BatchSettings {
  model_id:number; resolution:string; aspect_ratio:string; slots:string[]
  platform?:string; market?:string; language?:string
}
export interface BatchRequest { title:string; product_ids:number[]; settings:BatchSettings }
export interface BatchSource { product_id:number; product_revision:number; sku_code:string; product_name:string; brand_id:number|null; brand_revision:number|null }
export interface BatchPlan {
  request:BatchRequest; fingerprint:string; items:{source:BatchSource;plan:Plan}[]
  total_credits:number; available_credits:number; sufficient:boolean; planned_count:number
}
export interface BatchHistory { batch_no:string; title:string; created_at:string; product_count:number; planned_count:number; estimated_credits:number }
export interface BatchItem extends BatchSource { task_no:string; status:string; planned_count:number; completed_count:number; failed_count:number; estimated_credits:number; actual_credits:number; refunded_credits:number; is_sandbox_output:boolean }
export interface BatchDetail extends BatchHistory {
  all_terminal:boolean; completed_count:number; failed_count:number; actual_credits:number; refunded_credits:number; items:BatchItem[]
}
export const visualBatchApi = {
  preview: (request:BatchRequest) => http.post('/visual-batches/preview',request) as unknown as Promise<BatchPlan>,
  submit: (plan:BatchPlan,key:string) => http.post('/visual-batches/submit',{...plan.request,fingerprint:plan.fingerprint,expected_credits:plan.total_credits},{headers:{'X-Idempotency-Key':key}}) as unknown as Promise<{duplicated:boolean;batch:BatchDetail}>,
  history: (page=1) => http.get('/visual-batches',{params:{page}}) as unknown as Promise<Page<BatchHistory>>,
  detail: (no:string) => http.get(`/visual-batches/${encodeURIComponent(no)}`) as unknown as Promise<BatchDetail>,
}

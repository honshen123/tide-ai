import { http } from './http'

export interface VisualBrief {
  product_name: string
  product_facts: string
  category: string
  platform: string
  market: string
  language: string
  brand: string
  palette: string
  style: string
  approved_copy: string
  asset_ids: number[]
  model_id: number
  resolution: string
  aspect_ratio: string
  slots: string[]
}

export interface Option { code: string; label: string }
export interface Shot extends Option { direction: string }
export interface Catalog {
  version: string
  categories: Option[]
  platforms: (Option & { suggested_ratio: string })[]
  slots: Shot[]
  default_slots: string[]
  resolutions: string[]
  ratios: string[]
}
export interface Plan {
  fingerprint: string
  brief: VisualBrief
  slots: { code: string; slot_label: string; direction: string; prompt: string; aspect_ratio: string }[]
  quote: { total_credits: number; unit_credits: number; price_version: string; available_credits: number; sufficient: boolean; is_sandbox: boolean }
}

export interface ReviewChecklist {
  identity: boolean
  color_packaging: boolean
  claim_accuracy: boolean
  rights: boolean
}
export const emptyReviewChecklist = (): ReviewChecklist => ({
  identity: false, color_packaging: false, claim_accuracy: false, rights: false,
})
export const isReviewComplete = (checks: ReviewChecklist): boolean =>
  checks.identity === true && checks.color_packaging === true && checks.claim_accuracy === true && checks.rights === true

export const visualProApi = {
  catalog: () => http.get('/visual-pro/catalog') as unknown as Promise<Catalog>,
  preview: (brief: VisualBrief) => http.post('/visual-pro/preview', brief) as unknown as Promise<Plan>,
  submit: (plan: Plan, key: string) => http.post('/visual-pro/submit', {
    ...plan.brief, fingerprint: plan.fingerprint, price_version: plan.quote.price_version, expected_credits: plan.quote.total_credits,
  }, { headers: { 'X-Idempotency-Key': key } }) as Promise<any>,
  history: (page = 1) => http.get('/visual-pro/history', { params: { page } }) as Promise<any>,
  review: (taskNo: string, resultId: number, decision: string, note = '', checklist = emptyReviewChecklist()) => {
    if (decision === 'approved' && !isReviewComplete(checklist)) {
      return Promise.reject(new Error('必须逐项完成审核'))
    }
    return http.post(`/visual-pro/${taskNo}/results/${resultId}/review`, { decision, note, checklist: decision === 'approved' ? checklist : {} }) as Promise<any>
  },
  delivery: (taskNo: string) => http.post(`/visual-pro/${taskNo}/delivery-token`) as Promise<any>,
}

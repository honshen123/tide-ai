import axios from 'axios'
import { ElMessage } from 'element-plus'

export const API_BASE = '/api/v1'

export const http = axios.create({
  baseURL: API_BASE,
  timeout: 60000,
})

http.interceptors.request.use((config) => {
  const token = localStorage.getItem('tide_access_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

http.interceptors.response.use(
  (resp) => {
    const payload = resp.data
    if (payload && typeof payload === 'object' && 'code' in payload && payload.code !== 0) {
      ElMessage.error(payload.message || '请求失败')
      return Promise.reject(new Error(payload.message || '请求失败'))
    }
    return payload?.data !== undefined ? payload.data : payload
  },
  (err) => {
    const status = err?.response?.status
    const msg = err?.response?.data?.message || err.message || '网络请求异常'
    if (status === 401) {
      localStorage.removeItem('tide_access_token')
      if (!window.location.pathname.startsWith('/login')) {
        ElMessage.warning('登录状态已过期，请重新登录')
        const current = `${window.location.pathname}${window.location.search}`
        const redirect = current && current !== '/' ? `?redirect=${encodeURIComponent(current)}` : ''
        window.location.href = `/login${redirect}`
      }
    } else {
      ElMessage.error(msg)
    }
    return Promise.reject(new Error(msg))
  }
)

export function makeIdempotencyKey(prefix = 'req'): string {
  return `${prefix}_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`
}

/**
 * P1-012: 通过后端签发短时一次性下载凭证执行安全下载（彻底杜绝 URL 泄露长期 JWT）
 */
export async function openSignedTaskZip(taskNo: string): Promise<void> {
  const res: any = await http.post(`/tasks/${taskNo}/download-token`)
  if (res?.download_url) {
    window.open(res.download_url, '_blank')
  }
}

export async function openSignedAssetDownload(assetId: number): Promise<void> {
  const res: any = await http.post(`/assets/${assetId}/download-token`)
  if (res?.download_url) {
    window.open(res.download_url, '_blank')
  }
}

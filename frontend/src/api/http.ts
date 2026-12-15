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
        window.location.href = '/login'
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

export function getAuthDownloadUrl(path: string): string {
  const token = localStorage.getItem('tide_access_token') || ''
  const sep = path.includes('?') ? '&' : '?'
  return `${API_BASE}${path}${sep}token=${encodeURIComponent(token)}`
}
